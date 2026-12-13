<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C6.2b: a room with an open out-of-service ticket stays on sale (its type keeps its count) but is
 * not handed to a guest: it is not offered at check-in or as a move target, and a guest already
 * placed in it cannot check in until moved or the ticket is resolved.
 */
class OutOfServiceRoomTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $desk;

    private User $housekeeper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala OOS', 'slug' => 'kala-oos-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'OS' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        foreach (['S1', 'S2', 'S3'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->desk = $this->staff('front_desk');
        $this->housekeeper = $this->staff('housekeeping');
    }

    private function staff(string $role): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** Arrival today for two nights, on the given room or unassigned. */
    private function arrival(?Room $room = null): Reservation
    {
        return $this->asTenant(function () use ($room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Made', 'last_name' => 'Wirawan']);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-12'),
                [$room ? ['room_type_id' => $this->deluxe->id, 'room_id' => $room->id] : ['room_type_id' => $this->deluxe->id]],
            );
        });
    }

    private function stayOf(Reservation $reservation): ReservationRoom
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    private function markOutOfService(Room $room, ?User $as = null)
    {
        return $this->as($as ?? $this->housekeeper)->post('/maintenance', [
            'room_id' => $room->id, 'title' => 'Shower rusak', 'priority' => 'high', 'out_of_service' => true,
        ]);
    }

    private function openTicketFor(Room $room): MaintenanceTicket
    {
        return MaintenanceTicket::query()->where('room_id', $room->id)->where('status', 'open')->latest('id')->firstOrFail();
    }

    public function test_out_of_service_stays_on_sale_and_is_kept_apart_from_out_of_order(): void
    {
        $this->markOutOfService($this->rooms['S1'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $ticket = $this->openTicketFor($this->rooms['S1']);
        $this->assertTrue((bool) $ticket->out_of_service);
        $this->assertFalse((bool) $ticket->blocks_room);

        // Nothing is taken off sale.
        $this->assertSame(0, (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->deluxe->id)->where('stay_date', '2026-12-10')->value('ooo_rooms'));

        // A ticket is either out of order or out of service, not both.
        $this->as($this->desk)->post('/maintenance', [
            'room_id' => $this->rooms['S2']->id, 'title' => 'X', 'priority' => 'low', 'out_of_service' => true,
            'blocks_room' => true, 'ooo_start_date' => '2026-12-12', 'ooo_end_date' => '2026-12-13',
        ])->assertSessionHasErrors('out_of_service');

        // The board and the ticket list say so.
        $this->as($this->housekeeper)->get('/housekeeping')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rooms', fn ($rooms) => collect($rooms)->firstWhere('room_number', 'S1')['out_of_service'] === true
                    && collect($rooms)->firstWhere('room_number', 'S2')['out_of_service'] === false));
        $this->as($this->desk)->get('/maintenance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tickets.0.out_of_service', true));
    }

    public function test_an_out_of_service_room_is_not_offered_or_accepted_at_check_in(): void
    {
        $this->markOutOfService($this->rooms['S1'])->assertSessionHasNoErrors();
        $reservation = $this->arrival();
        $stay = $this->stayOf($reservation);

        $this->as($this->desk)->get("/reservations/{$reservation->id}/check-in")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rooms.0.candidates', fn ($candidates) => collect($candidates)->pluck('room_number')->values()->all() === ['S2', 'S3']));

        $this->as($this->desk)->post("/reservations/{$reservation->id}/check-in", ['room_assignments' => [$stay->id => $this->rooms['S1']->id]])
            ->assertSessionHasErrors('rooms');
        $this->assertNull($this->stayOf($reservation)->room_id);
        $this->assertSame('confirmed', $reservation->fresh()->status);
    }

    public function test_a_guest_placed_in_a_room_that_goes_out_of_service_is_held_until_moved(): void
    {
        $reservation = $this->arrival($this->rooms['S2']);
        $this->markOutOfService($this->rooms['S2'])->assertSessionHasNoErrors();

        // The worklist says why the guest is not ready.
        $this->as($this->desk)->get('/front-desk')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('arrivals.0.ready', false)
                ->where('arrivals.0.blocker', 'room_out_of_service'));

        // Check-in is refused and nothing changes.
        $this->as($this->desk)->post("/reservations/{$reservation->id}/check-in")->assertSessionHasErrors('rooms');
        $this->assertSame('confirmed', $reservation->fresh()->status);

        // A free room that is out of service is not offered as a move target either, and cannot be forced.
        $this->markOutOfService($this->rooms['S1'])->assertSessionHasNoErrors();
        $other = $this->arrival($this->rooms['S3']);
        $this->as($this->desk)->get("/reservations/{$other->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rooms.0.move_candidates', fn ($candidates) => collect($candidates)->pluck('room_number')->values()->all() === []));
        $this->as($this->desk)->post("/reservations/{$other->id}/rooms/{$this->stayOf($other)->id}/move", [
            'target_room_id' => $this->rooms['S1']->id, 'rate_policy' => 'keep',
        ])->assertSessionHasErrors('room');
        $this->assertSame($this->rooms['S3']->id, (int) $this->stayOf($other)->room_id);

        // Once the room is fixed, the guest checks in.
        $ticket = $this->openTicketFor($this->rooms['S2']);
        $this->as($this->housekeeper)->post("/maintenance/{$ticket->id}/resolve", ['resolution_note' => 'Shower diganti'])->assertSessionHasNoErrors();
        $this->as($this->desk)->get('/front-desk')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('arrivals.0.ready', true));
        $this->as($this->desk)->post("/reservations/{$reservation->id}/check-in")->assertSessionHasNoErrors();
        $this->assertSame('checked_in', $reservation->fresh()->status);
    }
}
