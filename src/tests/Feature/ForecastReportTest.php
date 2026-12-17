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
use App\Services\Operations\MaintenanceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C7.3a: occupancy forecast from the business date forward. Per night: rooms available (out of order
 * taken off), rooms sold including bookings without a room yet, rooms left to sell, occupancy,
 * arrivals and departures, and the room revenue already on the books at the prices locked when each
 * night was sold. Totals per room type and a CSV export.
 */
class ForecastReportTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Forecast', 'slug' => 'kala-fc-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala FC',
            'code' => 'FC-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-11',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['F1', 'F2', 'F3', 'F4'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param array<string, int> $rates */
    private function book(?string $room, string $in, string $out, array $rates): Reservation
    {
        return $this->asTenant(function () use ($room, $in, $out, $rates): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]);
            $request = ['room_type_id' => $this->type->id, 'nightly_rates' => $rates];
            if ($room !== null) {
                $request['room_id'] = $this->rooms[$room]->id;
            }

            return app(ReservationBookingService::class)->createReservation(
                $this->property, $guest, CarbonImmutable::parse($in), CarbonImmutable::parse($out), [$request], 'direct', null, false,
            );
        });
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function seedBookings(): void
    {
        $this->book('F1', '2026-12-11', '2026-12-13', ['2026-12-11' => 900_000, '2026-12-12' => 1_000_000]);
        // Booked by room type only: no room yet, still sold.
        $this->book(null, '2026-12-12', '2026-12-14', ['2026-12-12' => 1_200_000, '2026-12-13' => 1_200_000]);
        // Cancelled: frees its night and its revenue.
        $cancelled = $this->book('F2', '2026-12-12', '2026-12-13', ['2026-12-12' => 800_000]);
        $this->asTenant(fn () => app(FrontDeskService::class)->cancel($cancelled, null, 'Guest changed plans', true, 'test'));
        // F4 out of order for the night of 13 Dec.
        $this->asTenant(fn () => app(MaintenanceService::class)->createTicket($this->rooms['F4'], [
            'title' => 'AC rusak', 'priority' => 'high', 'blocks_room' => true,
            'ooo_start_date' => '2026-12-13', 'ooo_end_date' => '2026-12-14',
        ]));
    }

    public function test_forecast_counts_sold_rooms_movements_and_revenue_on_the_books(): void
    {
        $this->seedBookings();

        $this->signedIn('manager')->get('/reports/forecast?from=2026-12-11&to=2026-12-14')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Forecast')
                ->where('report.from', '2026-12-11')
                ->where('report.to', '2026-12-14')
                ->has('report.days', 4)
                ->where('report.days.0.date', '2026-12-11')
                ->where('report.days.0.available_rooms', 4)
                ->where('report.days.0.sold_rooms', 1)
                ->where('report.days.0.left_to_sell', 3)
                ->where('report.days.0.occupancy_pct', 25)
                ->where('report.days.0.arrivals', 1)
                ->where('report.days.0.room_revenue_minor', 900_000)
                ->where('report.days.1.sold_rooms', 2)
                ->where('report.days.1.arrivals', 1)
                ->where('report.days.1.room_revenue_minor', 2_200_000)
                ->where('report.days.1.adr_minor', 1_100_000)
                ->where('report.days.2.ooo_rooms', 1)
                ->where('report.days.2.available_rooms', 3)
                ->where('report.days.2.sold_rooms', 1)
                ->where('report.days.2.left_to_sell', 2)
                ->where('report.days.2.occupancy_pct', 33.33)
                ->where('report.days.2.departures', 1)
                ->where('report.days.3.sold_rooms', 0)
                ->where('report.days.3.departures', 1)
                ->where('report.days.3.room_revenue_minor', 0)
                ->where('report.totals.available_room_nights', 15)
                ->where('report.totals.sold_room_nights', 4)
                ->where('report.totals.occupancy_pct', 26.67)
                ->where('report.totals.room_revenue_minor', 4_300_000)
                ->where('report.totals.adr_minor', 1_075_000)
                ->where('report.totals.unpriced_nights', 0)
                ->has('report.by_room_type', 1)
                ->where('report.by_room_type.0.name', 'Deluxe')
                ->where('report.by_room_type.0.available_room_nights', 15)
                ->where('report.by_room_type.0.sold_room_nights', 4)
                ->where('report.by_room_type.0.room_revenue_minor', 4_300_000));
    }

    public function test_default_is_the_next_thirty_nights_from_the_business_date(): void
    {
        $this->signedIn('finance')->get('/reports/forecast')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.from', '2026-12-11')
                ->where('report.to', '2027-01-09')
                ->has('report.days', 30)
                ->where('business_date', '2026-12-11'));
    }

    public function test_range_is_validated(): void
    {
        $this->signedIn('owner')->get('/reports/forecast?from=2026-12-10&to=2026-12-20')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/forecast?from=2026-12-20&to=2026-12-12')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/forecast?from=2026-12-11&to=2027-06-01')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/forecast?from=abc')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/forecast/export?to=2026-13-01')->assertSessionHasErrors('to');
    }

    public function test_only_report_roles_can_open_it(): void
    {
        $this->signedIn('front_desk')->get('/reports/forecast')->assertForbidden();
        $this->signedIn('housekeeping')->get('/reports/forecast/export')->assertForbidden();
    }

    public function test_csv_export_has_a_row_per_night_and_a_total(): void
    {
        $this->seedBookings();

        $response = $this->signedIn('finance')->get('/reports/forecast/export?from=2026-12-11&to=2026-12-14')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('forecast-', (string) $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));
        $this->assertCount(6, $rows); // header, four nights, total
        $this->assertSame('Date', $rows[0][0]);
        $this->assertSame(['2026-12-13', '3', '1', '1', '2', '33.33', '0', '1', '1200000'], array_slice($rows[3], 0, 9));
        $this->assertSame(['TOTAL', '15', '1', '4', '11', '26.67', '2', '2', '4300000'], array_slice($rows[5], 0, 9));
    }
}
