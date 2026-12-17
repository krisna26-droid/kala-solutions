<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\FrontDeskService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C7.3b: where the business comes from. For the nights of a date range, per booking source: stays,
 * room nights inside the range, room revenue at the locked nightly prices, ADR, share of room nights,
 * average lead time and length of stay, and the cancellations and no-shows of arrivals in the range.
 */
class BookingSourceReportTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Source', 'slug' => 'kala-src-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala SRC',
            'code' => 'SRC-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-11',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['S1', 'S2', 'S3', 'S4'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-11-01'), 3));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param array<string, int> $rates */
    private function bookOn(string $bookedAt, ?string $room, string $in, string $out, string $source, array $rates): Reservation
    {
        $this->travelTo(CarbonImmutable::parse($bookedAt));

        try {
            return $this->asTenant(function () use ($room, $in, $out, $source, $rates): Reservation {
                $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]);
                $request = ['room_type_id' => $this->type->id, 'nightly_rates' => $rates];
                if ($room !== null) {
                    $request['room_id'] = $this->rooms[$room]->id;
                }

                return app(ReservationBookingService::class)->createReservation(
                    $this->property, $guest, CarbonImmutable::parse($in), CarbonImmutable::parse($out), [$request], $source, null, false,
                );
            });
        } finally {
            $this->travelBack();
        }
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function seedStays(): void
    {
        // Direct: two nights inside December, booked nine days ahead.
        $this->bookOn('2026-12-01 02:00:00', 'S1', '2026-12-10', '2026-12-12', 'direct', ['2026-12-10' => 1_000_000, '2026-12-11' => 1_000_000]);
        // Direct: arrived in November, only its last night falls in December.
        $this->bookOn('2026-11-20 02:00:00', 'S4', '2026-11-29', '2026-12-02', 'direct', ['2026-11-29' => 900_000, '2026-11-30' => 900_000, '2026-12-01' => 900_000]);
        // OTA without a room yet, three nights.
        $this->bookOn('2026-12-01 02:00:00', null, '2026-12-20', '2026-12-23', 'ota', ['2026-12-20' => 1_500_000, '2026-12-21' => 1_500_000, '2026-12-22' => 1_500_000]);
        // OTA running into January: two of its three nights are in December.
        $this->bookOn('2026-12-01 02:00:00', 'S2', '2026-12-30', '2027-01-02', 'ota', ['2026-12-30' => 2_000_000, '2026-12-31' => 2_000_000, '2027-01-01' => 2_000_000]);
        // Phone booking that was cancelled: no nights, one cancellation.
        $phone = $this->bookOn('2026-12-05 02:00:00', 'S3', '2026-12-15', '2026-12-16', 'phone', ['2026-12-15' => 800_000]);
        $this->asTenant(fn () => app(FrontDeskService::class)->cancel($phone, null, 'Guest cancelled', true, 'test'));
    }

    public function test_business_is_split_by_source_with_nights_revenue_and_booking_habits(): void
    {
        $this->seedStays();

        $this->signedIn('manager')->get('/reports/sources?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Sources')
                ->where('report.from', '2026-12-01')
                ->where('report.to', '2026-12-31')
                ->has('report.sources', 3)
                ->where('report.sources.0.source', 'ota')
                ->where('report.sources.0.reservations', 2)
                ->where('report.sources.0.room_nights', 5)
                ->where('report.sources.0.room_revenue_minor', 8_500_000)
                ->where('report.sources.0.adr_minor', 1_700_000)
                ->where('report.sources.0.share_pct', 62.5)
                ->where('report.sources.0.avg_lead_days', 24)
                ->where('report.sources.0.avg_length_of_stay', 3)
                ->where('report.sources.0.cancelled', 0)
                ->where('report.sources.1.source', 'direct')
                ->where('report.sources.1.reservations', 2)
                ->where('report.sources.1.room_nights', 3)
                ->where('report.sources.1.room_revenue_minor', 2_900_000)
                ->where('report.sources.1.adr_minor', 966_667)
                ->where('report.sources.1.share_pct', 37.5)
                ->where('report.sources.1.avg_lead_days', 9)
                ->where('report.sources.1.avg_length_of_stay', 2.5)
                ->where('report.sources.2.source', 'phone')
                ->where('report.sources.2.reservations', 0)
                ->where('report.sources.2.room_nights', 0)
                ->where('report.sources.2.cancelled', 1)
                ->where('report.totals.reservations', 4)
                ->where('report.totals.room_nights', 8)
                ->where('report.totals.room_revenue_minor', 11_400_000)
                ->where('report.totals.adr_minor', 1_425_000)
                ->where('report.totals.cancelled', 1)
                ->where('report.totals.no_show', 0));
    }

    public function test_default_is_the_month_of_the_business_date(): void
    {
        $this->signedIn('finance')->get('/reports/sources')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.from', '2026-12-01')
                ->where('report.to', '2026-12-31')
                ->has('report.sources', 0)
                ->where('report.totals.room_nights', 0));
    }

    public function test_range_is_validated_and_access_is_limited(): void
    {
        $this->signedIn('owner')->get('/reports/sources?from=2026-12-20&to=2026-12-01')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/sources?from=2025-01-01&to=2026-12-31')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/sources?from=abc')->assertSessionHasErrors('from');
        $this->signedIn('front_desk')->get('/reports/sources')->assertForbidden();
        $this->signedIn('housekeeping')->get('/reports/sources/export')->assertForbidden();
    }

    public function test_csv_export_has_a_row_per_source_and_a_total(): void
    {
        $this->seedStays();

        $response = $this->signedIn('finance')->get('/reports/sources/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('sources-', (string) $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));
        $this->assertCount(5, $rows); // header, three sources, total
        $this->assertSame('Source', $rows[0][0]);
        $this->assertSame(['ota', '2', '5', '8500000', '1700000', '62.5'], array_slice($rows[1], 0, 6));
        $this->assertSame(['TOTAL', '4', '8', '11400000', '1425000', '100'], array_slice($rows[4], 0, 6));
    }
}
