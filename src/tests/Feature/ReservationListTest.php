<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The reservations list is read on every shift. It must not write (it used to create a folio for
 * every reservation it showed), must show what the guest owes across all folios of the stay, and
 * must stay fast as bookings pile up: the server pages, filters and searches.
 */
class ReservationListTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private User $frontDesk;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala List Co', 'slug' => 'kala-list-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'LS' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 800_000,
        ]);

        $this->frontDesk = new User;
        $this->frontDesk->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->frontDesk, 'front_desk');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function reservation(string $lastName, string $status = 'confirmed', ?string $roomNumber = null, ?string $code = null): Reservation
    {
        $this->sequence++;
        $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Guest', 'last_name' => $lastName]);
        $reservation = Reservation::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'confirmation_code' => $code ?? sprintf('LS-%05d', $this->sequence),
            'primary_guest_id' => $guest->id,
            'status' => $status,
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 1_600_000,
            'source' => 'direct',
        ]);

        if ($roomNumber !== null) {
            $room = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $roomNumber,
            ]);
            ReservationRoom::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'reservation_id' => $reservation->id,
                'room_type_id' => $this->deluxe->id,
                'room_id' => $room->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'status' => 'active',
            ]);
        }

        return $reservation;
    }

    private function list(array $query = [])
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations' . ($query === [] ? '' : '?' . http_build_query($query)))
            ->assertOk();
    }

    public function test_viewing_the_list_creates_no_folio(): void
    {
        $this->reservation('Putra');

        $this->list()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Reservations/Index')
            ->where('reservations.0.folio_id', null)
            ->where('reservations.0.balance_minor', 0));

        $this->assertSame(0, Folio::withoutGlobalScopes()->count());
    }

    public function test_balance_covers_every_folio_of_the_stay(): void
    {
        $reservation = $this->reservation('Group', 'checked_in', '101');
        $folios = $this->asTenant(function () use ($reservation): array {
            $service = app(FolioService::class);
            $master = $service->getOrCreatePrimaryFolio($reservation);
            $roomFolio = Folio::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'reservation_id' => $reservation->id,
                'reservation_room_id' => ReservationRoom::query()->where('reservation_id', $reservation->id)->value('id'),
                'folio_number' => 'FOL-ROOM-101',
                'currency_code' => 'IDR',
                'status' => 'open',
            ]);
            $service->postAddonCharge($master, 'Dinner', 300_000, '2026-12-10', false);
            $service->postAddonCharge($roomFolio, 'Room night', 800_000, '2026-12-10', false);

            return [$master, $roomFolio];
        });

        $this->list()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reservations.0.balance_minor', 1_100_000)
            ->where('reservations.0.folio_id', $folios[0]->id));
    }

    public function test_the_list_is_paged_newest_first(): void
    {
        for ($i = 1; $i <= 55; $i++) {
            $this->reservation("Guest{$i}");
        }

        $this->list()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 50)
            ->where('reservations.0.confirmation_code', 'LS-00055')
            ->where('pagination.current_page', 1)
            ->where('pagination.last_page', 2)
            ->where('pagination.total', 55));

        $this->list(['page' => 2])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 5)
            ->where('reservations.4.confirmation_code', 'LS-00001'));
    }

    public function test_status_and_search_are_applied_on_the_server(): void
    {
        $this->reservation('Wirawan', 'checked_in', '205');
        $this->reservation('Suardana', 'confirmed', '301', 'LS-ABC12');
        $this->reservation('Mahendra', 'cancelled');

        $this->list(['status' => 'checked_in'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 1)
            ->where('reservations.0.guest_name', 'Guest Wirawan')
            ->where('filters.status', 'checked_in'));

        $this->list(['q' => 'suar'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 1)
            ->where('reservations.0.confirmation_code', 'LS-ABC12')
            ->where('filters.q', 'suar'));

        $this->list(['q' => 'abc12'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 1)
            ->where('reservations.0.guest_name', 'Guest Suardana'));

        $this->list(['q' => '205'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 1)
            ->where('reservations.0.room_number', '205'));

        $this->list(['status' => 'bogus'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 3)
            ->where('filters.status', 'all'));
    }

    public function test_tabs_count_each_status_under_the_other_filters(): void
    {
        $this->reservation('Wirawan', 'checked_in', '205');
        $this->reservation('Suardana', 'confirmed', '301');
        $this->reservation('Sudana', 'confirmed');
        $this->reservation('Mahendra', 'cancelled');

        // The open tab does not narrow the counts, so every tab shows what it would list.
        $this->list(['status' => 'confirmed'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 2)
            ->where('statusCounts.all', 4)
            ->where('statusCounts.confirmed', 2)
            ->where('statusCounts.checked_in', 1)
            ->where('statusCounts.cancelled', 1)
            ->where('statusCounts.checked_out', 0)
            ->where('statusCounts.no_show', 0));

        // Search and the other filters do narrow them.
        $this->list(['q' => 'suda', 'status' => 'cancelled'])->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reservations', 0)
            ->where('statusCounts.all', 1)
            ->where('statusCounts.confirmed', 1)
            ->where('statusCounts.cancelled', 0));
    }

    public function test_rows_carry_every_room_the_nights_and_guest_flags(): void
    {
        $reservation = $this->reservation('Dewi', 'confirmed', '101');
        $second = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => '102',
        ]);
        foreach ([[$second->id, 'active'], [null, 'active'], [null, 'cancelled']] as [$roomId, $status]) {
            ReservationRoom::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'reservation_id' => $reservation->id,
                'room_type_id' => $this->deluxe->id,
                'room_id' => $roomId,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'status' => $status,
            ]);
        }
        Guest::withoutGlobalScopes()->whereKey($reservation->primary_guest_id)->update(['is_vip' => true]);

        // Active lines only; a line still waiting for a room shows as null.
        $this->list()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reservations.0.rooms', ['101', '102', null])
            ->where('reservations.0.rooms_count', 3)
            ->where('reservations.0.nights', 2)
            ->where('reservations.0.is_vip', true)
            ->where('reservations.0.is_blacklisted', false));
    }
}
