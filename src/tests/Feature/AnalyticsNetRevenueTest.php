<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\MaintenanceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C7.1b: the analytics page counted raw room charges, so a reversed or discounted night still showed
 * as revenue and the page disagreed with the manager's report. Both now share the same net rules.
 */
class AnalyticsNetRevenueTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Report', 'slug' => 'kala-an-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('ANA');
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['M1', 'M2', 'M3', 'M4'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 1));
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ' . $prefix,
            'code' => $prefix . '-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-11',
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function guest(): Guest
    {
        return Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]);
    }

    /** A booked stay with its room nights, then set to the given status. */
    private function booked(string $room, string $in, string $out, string $status): Reservation
    {
        return $this->asTenant(function () use ($room, $in, $out, $status): Reservation {
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property, $this->guest(), CarbonImmutable::parse($in), CarbonImmutable::parse($out),
                [['room_type_id' => $this->type->id, 'room_id' => $this->rooms[$room]->id]],
            );
            $reservation->forceFill(['status' => $status])->save();

            return $reservation;
        });
    }

    /** A reservation record only (no room nights), for cancelled, no-show and past stays. */
    private function record(string $code, string $in, string $out, string $status, ?Property $property = null): Reservation
    {
        $property ??= $this->property;

        return $this->asTenant(fn (): Reservation => Reservation::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'confirmation_code' => $code,
            'primary_guest_id' => $this->guest()->id, 'status' => $status,
            'check_in_date' => $in, 'check_out_date' => $out, 'currency_code' => 'IDR',
            'estimated_total_minor' => 0, 'source' => 'direct',
        ]));
    }

    private function folio(Reservation $reservation, ?Property $property = null): Folio
    {
        $property ??= $this->property;

        return $this->asTenant(fn (): Folio => Folio::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'reservation_id' => $reservation->id,
            'folio_number' => 'F-' . Str::upper(Str::random(8)), 'currency_code' => 'IDR', 'status' => 'open',
        ]));
    }

    private function postEntry(Folio $folio, string $date, string $type, int $amount, ?FolioEntry $reverses = null, ?FolioEntry $parent = null): FolioEntry
    {
        return $this->asTenant(fn (): FolioEntry => FolioEntry::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $folio->property_id, 'folio_id' => $folio->id,
            'business_date' => $date, 'entry_type' => $type, 'description' => $type, 'amount_minor' => $amount,
            'currency_code' => 'IDR', 'reversed_entry_id' => $reverses?->id, 'parent_entry_id' => $parent?->id,
        ]));
    }

    private function viewer(string $role): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);
    }

    private function seedNight(): void
    {
        $stay = $this->booked('M1', '2026-12-10', '2026-12-11', 'checked_out');
        $folio = $this->folio($stay);

        $night = $this->postEntry($folio, '2026-12-10', 'room_charge', 1_000_000);
        $this->postEntry($folio, '2026-12-10', 'discount', -100_000, parent: $night);
        $this->postEntry($folio, '2026-12-10', 'tax', 110_000, parent: $night);
        $wrong = $this->postEntry($folio, '2026-12-10', 'room_charge', 300_000);
        $this->postEntry($folio, '2026-12-10', 'reversal', -300_000, reverses: $wrong);
        $pickup = $this->postEntry($folio, '2026-12-10', 'addon', 200_000);
        $this->postEntry($folio, '2026-12-10', 'discount', -50_000, parent: $pickup);
        $this->postEntry($folio, '2026-12-10', 'transfer_out', -40_000);
        $this->postEntry($folio, '2026-12-10', 'payment_edc', -1_160_000);
    }

    public function test_analytics_counts_net_revenue_like_the_managers_report(): void
    {
        $this->seedNight();
        $as = fn () => $this->actingAs($this->viewer('finance'))->withSession(['active_property_id' => $this->property->id]);

        $as()->get('/reports/analytics?start_date=2026-12-10&end_date=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Analytics')
                ->where('report.daily.0.room_revenue_minor', 900_000)
                ->where('report.daily.0.addon_revenue_minor', 150_000)
                ->where('report.daily.0.tax_revenue_minor', 110_000)
                ->where('report.daily.0.total_revenue_minor', 1_160_000)
                ->where('report.summary.room_revenue_minor', 900_000)
                ->where('report.summary.total_revenue_minor', 1_160_000)
                ->where('report.summary.occupied_room_nights', 1)
                ->where('report.summary.adr_minor', 900_000));

        // The manager's report reads the same day the same way.
        $as()->get('/reports/manager?date=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.today.revenue.total', 1_160_000)
                ->where('report.today.adr_minor', 900_000));

        $csv = $as()->get('/reports/analytics/export?start_date=2026-12-10&end_date=2026-12-10')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-12-10', $csv);
        $this->assertStringContainsString('900000', $csv);
        $this->assertStringNotContainsString('1300000', $csv);
    }
}
