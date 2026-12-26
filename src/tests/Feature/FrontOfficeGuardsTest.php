<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * What the desk is offered has to match what it may do: the drawer shows the cash taken so far,
 * arrival actions wait for the arrival date, a guest is not filed with an ID country nobody typed,
 * and staff without folio access are not sent to a folio they cannot open.
 */
class FrontOfficeGuardsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Guards', 'slug' => 'kala-guards-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Guards',
            'code' => 'KGD' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'GDN', 'name' => 'Garden', 'max_occupancy' => 2, 'base_rate_minor' => 900_000,
        ]);
        $this->room = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'room_number' => '101']);
        Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'room_number' => '102']);
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function user(string $role): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function booking(string $checkIn, string $checkOut, ?Room $room = null): Reservation
    {
        return $this->asTenant(fn (): Reservation => app(ReservationBookingService::class)->createReservation(
            $this->property,
            Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Made', 'last_name' => 'Wirawan']),
            CarbonImmutable::parse($checkIn),
            CarbonImmutable::parse($checkOut),
            [array_filter(['room_type_id' => $this->type->id, 'room_id' => $room?->id])],
        ));
    }

    public function test_the_open_drawer_shows_the_cash_taken_so_far_and_the_count_starts_empty(): void
    {
        $this->withoutVite();
        $desk = $this->user('front_desk');
        $reservation = $this->booking('2026-12-10', '2026-12-12');
        $this->asTenant(function () use ($desk, $reservation): void {
            $shift = app(CashShiftService::class)->openShift($this->property, (int) $desk->id, 500_000);
            $folios = app(FolioService::class);
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            $folios->recordPayment($folio, 'cash', 300_000, '2026-12-10', $shift, (int) $desk->id);
            $folios->recordPayment($folio, 'edc', 200_000, '2026-12-10', null, (int) $desk->id);
        });

        $this->as($desk)->get('/cash-audit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Operations/CashAndAudit')
                ->where('openShift.opening_cash_minor', 500_000)
                // Only cash goes in the drawer: 500,000 to start plus 300,000 taken.
                ->where('openShift.expected_cash_minor', 800_000)
                ->where('openShift.cash_collected_minor', 300_000));

        // Closing still works out the variance from what was counted.
        $shift = CashShift::withoutGlobalScopes()->where('user_id', $desk->id)->sole();
        $this->as($desk)->post("/cash-shifts/{$shift->id}/close", ['actual_cash_minor' => 790_000])->assertRedirect();
        $shift->refresh();
        $this->assertSame(['closed', 800_000, -10_000], [$shift->status, (int) $shift->expected_cash_minor, (int) $shift->variance_minor]);
    }

    public function test_a_booking_is_not_marked_no_show_before_its_arrival_date(): void
    {
        $this->withoutVite();
        $manager = $this->user('manager');
        $later = $this->booking('2026-12-12', '2026-12-14');

        $this->as($manager)->get("/reservations/{$later->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_no_show', false)->where('actions.can_cancel', true));
        $this->as($manager)->post("/reservations/{$later->id}/no-show", ['reason' => 'Did not come'])
            ->assertSessionHasErrors(['status' => 'A booking can be marked no-show from its arrival date (2026-12-12).']);
        $this->assertSame('confirmed', Reservation::withoutGlobalScopes()->find($later->id)->status);

        // On the arrival date it can.
        $this->property->forceFill(['current_business_date' => '2026-12-12'])->save();
        $this->as($manager)->get("/reservations/{$later->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_no_show', true));
        $this->as($manager)->post("/reservations/{$later->id}/no-show", ['reason' => 'Did not come'])->assertSessionHasNoErrors();
        $this->assertSame('no_show', Reservation::withoutGlobalScopes()->find($later->id)->status);
    }

    public function test_check_in_is_offered_from_the_arrival_date_only(): void
    {
        $this->withoutVite();
        $desk = $this->user('front_desk');
        $today = $this->booking('2026-12-10', '2026-12-12', $this->room);
        $later = $this->booking('2026-12-15', '2026-12-17');

        $this->as($desk)->get('/reservations')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservations', fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['id'] => $row['can_check_in']])->all() === [$later->id => false, $today->id => true]));

        $this->as($desk)->get("/reservations/{$later->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_check_in', false));
        $this->as($desk)->get("/reservations/{$today->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_check_in', true));

        // The wizard says when check-in opens instead of letting staff find out on confirm.
        $this->as($desk)->get("/reservations/{$later->id}/check-in")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('opens_on', '2026-12-15'));
        $this->as($desk)->get("/reservations/{$today->id}/check-in")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('opens_on', null));
    }

    public function test_a_new_guest_is_not_filed_with_document_details_nobody_typed(): void
    {
        $desk = $this->user('front_desk');
        $book = fn (array $payload, string $last) => $this->as($desk)->post('/reservations', $payload + [
            'first_name' => 'Liam', 'last_name' => $last,
            'room_id' => $this->room->id, 'check_in_date' => '2026-12-20', 'check_out_date' => '2026-12-21',
        ]);

        // The form's defaults (passport, Indonesia) come along even when no number was typed.
        $book(['doc_type' => 'PASSPORT', 'issuing_country' => 'ID', 'id_number' => ''], 'Empty')->assertRedirect();
        $empty = Guest::withoutGlobalScopes()->where('last_name', 'Empty')->sole();
        $this->assertSame([null, null], [$empty->doc_type, $empty->issuing_country]);

        $this->room = Room::withoutGlobalScopes()->where('room_number', '102')->sole();
        $book(['doc_type' => 'PASSPORT', 'issuing_country' => 'au', 'id_number' => 'PA1234567'], 'Given')->assertRedirect();
        $given = Guest::withoutGlobalScopes()->where('last_name', 'Given')->sole();
        $this->assertSame(['PASSPORT', 'AU'], [$given->doc_type, $given->issuing_country]);
    }

    public function test_folio_links_are_offered_only_to_staff_who_can_open_folios(): void
    {
        $this->withoutVite();
        $reservation = $this->booking('2026-12-10', '2026-12-12', $this->room);
        $this->asTenant(fn () => app(FolioService::class)->getOrCreatePrimaryFolio($reservation));

        foreach (['front_desk' => false, 'manager' => true, 'owner' => true] as $role => $canOpen) {
            $user = $this->user($role);
            $this->as($user)->get('/reservations')
                ->assertInertia(fn (AssertableInertia $page) => $page->where('canOpenFolios', $canOpen));
            $this->as($user)->get("/reservations/{$reservation->id}")
                ->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_open_folios', $canOpen));
            $this->as($user)->get("/reservations/{$reservation->id}/check-in")
                ->assertInertia(fn (AssertableInertia $page) => $page->where('payment.can_open_folios', $canOpen));
        }
    }
}
