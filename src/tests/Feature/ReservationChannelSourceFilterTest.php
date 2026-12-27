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
 * Bookings from the channel manager and the booking engine carry their own source (booking_com,
 * expedia, booking_engine...). The source filter offers every source this hotel's bookings have,
 * next to the ones staff pick by hand, and narrows the list to it.
 */
class ReservationChannelSourceFilterTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Channel', 'slug' => 'kala-chan-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Channel',
            'code' => 'KCH' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->garden = $this->type('GDN', 'Garden');
        $this->villa = $this->type('VIL', 'Villa');
        $this->desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->booking('Booking', 'booking_com', $this->garden, '2026-12-10', '2026-12-12');
        $this->booking('Expedia', 'expedia', $this->villa, '2026-12-11', '2026-12-14');
        $this->booking('Online', 'booking_engine', $this->garden, '2026-12-05', '2026-12-10');
        $this->booking('Desk', 'direct', $this->garden, '2027-01-05', '2027-01-07');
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

    public function test_the_filter_offers_and_applies_the_sources_bookings_actually_have(): void
    {
        $this->assertSame(['Guest Booking'], $this->names(['source' => 'booking_com']));
        $this->assertSame(['Guest Online'], $this->names(['source' => 'booking_engine']));
        $this->assertCount(4, $this->names(['source' => 'nonexistent_channel']));

        $this->actingAs($this->desk)->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations')->assertOk()
            ->assertInertia(function (AssertableInertia $page): void {
                $sources = $page->toArray()['props']['filterSources'];
                foreach (['booking_com', 'expedia', 'booking_engine', 'direct', 'walk_in', 'ota'] as $source) {
                    $this->assertContains($source, $sources);
                }
                $this->assertSame(count($sources), count(array_unique($sources)));
            });
    }
}
