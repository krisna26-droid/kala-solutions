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
 * C7.1: one page with what a manager reads every morning for a business date: occupancy, ADR and
 * RevPAR, revenue by kind net of reversals and with discounts apart, money received per method,
 * and the day's arrivals, departures, in-house, no-shows and cancelled arrivals; month to date and
 * the same day last week beside it.
 */
class ManagerReportTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Report', 'slug' => 'kala-mr-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('MRA');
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

    private function seedDay(): void
    {
        // In house on the 10th: one guest staying on from the 9th, one arriving on the 10th.
        $stayOn = $this->booked('M1', '2026-12-09', '2026-12-11', 'checked_out');
        $arrival = $this->booked('M2', '2026-12-10', '2026-12-12', 'checked_in');
        // M4 is out of order on the 10th; M3 stays empty.
        $this->asTenant(fn () => app(MaintenanceService::class)->createTicket($this->rooms['M4'], [
            'title' => 'Renovasi', 'priority' => 'low', 'blocks_room' => true,
            'ooo_start_date' => '2026-12-10', 'ooo_end_date' => '2026-12-11',
        ]));
        // The day's other movements.
        $this->record('MR-DEP', '2026-12-08', '2026-12-10', 'checked_out');
        $this->record('MR-CXL', '2026-12-10', '2026-12-12', 'cancelled');
        $this->record('MR-NOS', '2026-12-10', '2026-12-11', 'no_show');

        $a = $this->folio($stayOn);
        $room = $this->postEntry($a, '2026-12-10', 'room_charge', 1_000_000);
        $this->postEntry($a, '2026-12-10', 'service_charge', 100_000, parent: $room);
        $this->postEntry($a, '2026-12-10', 'tax', 110_000, parent: $room);
        $this->postEntry($a, '2026-12-10', 'discount', -100_000, parent: $room);
        $this->postEntry($a, '2026-12-10', 'addon', 200_000);
        $mistake = $this->postEntry($a, '2026-12-10', 'addon', 50_000);
        $this->postEntry($a, '2026-12-10', 'reversal', -50_000, reverses: $mistake);
        $this->postEntry($a, '2026-12-10', 'payment_edc', -1_000_000);
        $this->postEntry($a, '2026-12-10', 'payment_cash', -300_000);
        $this->postEntry($a, '2026-12-10', 'refund_cash', 100_000);
        // Moving money between folios is not revenue.
        $this->postEntry($a, '2026-12-10', 'transfer_out', -40_000);
        $this->postEntry($this->folio($arrival), '2026-12-10', 'transfer_in', 40_000);
        // The 9th belongs to month to date only.
        $this->postEntry($a, '2026-12-09', 'room_charge', 900_000);

        $this->postEntry($this->folio($arrival), '2026-12-10', 'room_charge', 800_000);

        // Same day last week.
        $this->postEntry($this->folio($this->record('MR-LW', '2026-12-03', '2026-12-04', 'checked_out')), '2026-12-03', 'room_charge', 500_000);

        // Another property of the group is not part of this report.
        $other = $this->property('MRB');
        $this->postEntry($this->folio($this->record('MR-OTH', '2026-12-10', '2026-12-11', 'checked_in', $other), $other), '2026-12-10', 'room_charge', 9_999_000);
    }

    public function test_the_report_reads_the_business_day_net_of_reversals_and_discounts(): void
    {
        $this->seedDay();

        $this->actingAs($this->viewer('finance'))->withSession(['active_property_id' => $this->property->id])
            ->get('/reports/manager?date=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Manager')
                ->where('report.date', '2026-12-10')
                ->where('report.currency_code', 'IDR')
                // 4 rooms, 1 out of order, 2 occupied.
                ->where('report.today.available_rooms', 3)
                ->where('report.today.occupied_rooms', 2)
                ->where('report.today.ooo_rooms', 1)
                ->where('report.today.occupancy_pct', 66.67)
                // Room revenue net of its discount: 1,800,000 - 100,000.
                ->where('report.today.revenue.room', 1_800_000)
                ->where('report.today.revenue.discount', -100_000)
                ->where('report.today.revenue.addon', 200_000)
                ->where('report.today.revenue.service_charge', 100_000)
                ->where('report.today.revenue.tax', 110_000)
                ->where('report.today.revenue.total', 2_110_000)
                ->where('report.today.adr_minor', 850_000)
                ->where('report.today.revpar_minor', 566_667)
                // Money in, refunds out, per method.
                ->where('report.today.payments.edc', 1_000_000)
                ->where('report.today.payments.cash', 200_000)
                ->where('report.today.payments.online', 0)
                ->where('report.today.payments.total', 1_200_000)
                ->where('report.movements.arrivals', 1)
                ->where('report.movements.departures', 1)
                ->where('report.movements.in_house', 2)
                ->where('report.movements.no_show', 1)
                ->where('report.movements.cancelled_arrivals', 1)
                // Month to date adds the 9th and the 3rd; last week is the 3rd.
                ->where('report.mtd.revenue.room', 3_200_000)
                ->where('report.last_week.date', '2026-12-03')
                ->where('report.last_week.revenue.room', 500_000));
    }

    public function test_the_report_opens_on_the_last_closed_day_and_stays_with_finance(): void
    {
        $as = fn (string $role) => $this->actingAs($this->viewer($role))->withSession(['active_property_id' => $this->property->id]);

        // Business date is the 11th, so the last closed day is the 10th.
        $as('owner')->get('/reports/manager')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('report.date', '2026-12-10'));

        $as('owner')->get('/reports/manager?date=not-a-date')->assertSessionHasErrors('date');
        $as('owner')->get('/reports/manager?date=2026-12-20')->assertSessionHasErrors('date');
        $as('front_desk')->get('/reports/manager?date=2026-12-10')->assertForbidden();
        $as('housekeeping')->get('/reports/manager?date=2026-12-10')->assertForbidden();
    }
}
