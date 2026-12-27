<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The front desk narrows the reservations list by where the booking came from, the room type and
 * the dates (arriving, leaving, or staying in a range), on top of status and search. Each row says
 * its source, and an unassigned room is sent as such for the page to word in the staff language.
 */
class ReservationListFiltersTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $garden;

    private RoomType $villa;

    private User $desk;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Filter', 'slug' => 'kala-filter-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Filter',
            'code' => 'KFL' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->garden = $this->type('GDN', 'Garden');
        $this->villa = $this->type('VIL', 'Villa');
        $this->desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->booking('Arrives', 'direct', $this->garden, '2026-12-10', '2026-12-12');
        $this->booking('Agoda', 'ota', $this->villa, '2026-12-11', '2026-12-14');
        $this->booking('Leaves', 'walk_in', $this->garden, '2026-12-05', '2026-12-10');
        $this->booking('Later', 'ota', $this->garden, '2027-01-05', '2027-01-07');
    }

    private function type(string $code, string $name): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => $code, 'name' => $name, 'max_occupancy' => 2, 'base_rate_minor' => 800_000,
        ]);
    }

    private function booking(string $lastName, string $source, RoomType $type, string $in, string $out): void
    {
        $this->sequence++;
        $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Guest', 'last_name' => $lastName]);
        $reservation = Reservation::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'confirmation_code' => sprintf('KF-%05d', $this->sequence),
            'primary_guest_id' => $guest->id,
            'status' => 'confirmed',
            'check_in_date' => $in,
            'check_out_date' => $out,
            'currency_code' => 'IDR',
            'estimated_total_minor' => 1_600_000,
            'source' => $source,
        ]);
        ReservationRoom::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'reservation_id' => $reservation->id, 'room_type_id' => $type->id, 'room_id' => null,
            'check_in_date' => $in, 'check_out_date' => $out, 'status' => 'active',
        ]);
    }

    /** @return list<string> */
    private function names(array $query): array
    {
        $names = [];
        $this->actingAs($this->desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations?' . http_build_query($query))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$names): void {
                $names = array_map(fn (array $row): string => $row['guest_name'], $page->toArray()['props']['reservations']);
            });
        sort($names);

        return $names;
    }

    public function test_the_list_narrows_by_source_and_room_type(): void
    {
        $this->assertSame(['Guest Agoda', 'Guest Later'], $this->names(['source' => 'ota']));
        $this->assertSame(['Guest Agoda'], $this->names(['source' => 'ota', 'room_type_id' => $this->villa->id]));
        $this->assertSame(['Guest Arrives', 'Guest Later', 'Guest Leaves'], $this->names(['room_type_id' => $this->garden->id]));
    }

    public function test_the_list_narrows_by_arrival_departure_or_stay_dates(): void
    {
        $this->assertSame(['Guest Arrives'], $this->names(['date_type' => 'arrival', 'from' => '2026-12-10', 'to' => '2026-12-10']));
        $this->assertSame(['Guest Leaves'], $this->names(['date_type' => 'departure', 'from' => '2026-12-10', 'to' => '2026-12-10']));
        // Staying any night from the 11th to the 12th: arrived before and not gone yet.
        $this->assertSame(['Guest Agoda', 'Guest Arrives'], $this->names(['date_type' => 'stay', 'from' => '2026-12-11', 'to' => '2026-12-12']));
        $this->assertSame(['Guest Later'], $this->names(['date_type' => 'arrival', 'from' => '2027-01-01']));
    }

    public function test_odd_filter_values_are_ignored_and_the_page_says_what_is_applied(): void
    {
        $this->assertCount(4, $this->names(['source' => 'casino', 'room_type_id' => 'x', 'date_type' => 'moon', 'from' => '10/12/2026']));

        $this->actingAs($this->desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations?source=ota&room_type_id=' . $this->villa->id . '&date_type=stay&from=2026-12-11&to=2026-12-12')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.source', 'ota')
                ->where('filters.room_type_id', $this->villa->id)
                ->where('filters.date_type', 'stay')
                ->where('filters.from', '2026-12-11')
                ->where('filters.to', '2026-12-12')
                ->where('reservations.0.source', 'ota')
                ->where('reservations.0.room_number', null));
    }

    public function test_the_dashboard_also_leaves_an_unassigned_room_to_the_page(): void
    {
        $this->withoutVite();
        $this->actingAs($this->desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('arrivals.0.guest_name', 'Guest Arrives')
                ->where('arrivals.0.room_number', null));
    }
}
