<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BookingPolicy;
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
use App\Services\Finance\FolioService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression: a payment that staff reverse (recorded by mistake, a card that bounced) is no longer
 * money the guest paid. The stay totals and the deposit shown to staff and guests used to count it
 * as paid, and counted its reversal as a charge, so "paid", "total" and any refund due were too high.
 */
class PaymentReversalTotalsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private User $finance;

    private Property $property;

    private RoomType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Reversal', 'slug' => 'kala-rev-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Reversal',
            'code' => 'RV' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'RIC', 'name' => 'Rice Field Suite', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        Room::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'room_type_id' => $this->type->id, 'room_number' => 'S01',
        ]);
        BookingPolicy::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'name' => 'Flexible', 'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'first_night', 'no_show_penalty_type' => 'full_stay',
            'deposit_type' => 'percent', 'deposit_percent' => 30, 'is_default' => true,
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
        $this->finance = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'finance');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** Two nights at 1,000,000 with a 30% deposit (600,000); 400,000 paid by card and reversed, then 300,000 paid. */
    private function stayWithAReversedPayment(): Reservation
    {
        return $this->asTenant(function (): Reservation {
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Nyoman', 'last_name' => 'Sari']),
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-12'),
                [['room_type_id' => $this->type->id]],
            );
            $folios = app(FolioService::class);
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            $mistake = $folios->recordPayment($folio, 'edc', 400_000, '2026-12-05', null, null, 'Wrong card');
            $folios->reverseEntry($mistake, 'Card declined by the bank', $this->finance->id);
            $folios->recordPayment($folio, 'edc', 300_000, '2026-12-05');

            return $reservation->fresh();
        });
    }

    public function test_a_reversed_payment_is_not_counted_as_paid_or_as_a_charge(): void
    {
        $reservation = $this->stayWithAReversedPayment();
        $this->assertSame(3, FolioEntry::withoutGlobalScopes()->count());

        $totals = ReservationTotals::for($reservation);

        $this->assertSame(300_000, $totals['paid_minor']);
        $this->assertSame(2_000_000, $totals['charges_minor']);
        $this->assertSame(2_000_000, $totals['total_minor']);
        $this->assertSame(1_700_000, $totals['balance_minor']);
    }

    public function test_the_deposit_on_the_reservation_page_counts_only_money_kept(): void
    {
        $reservation = $this->stayWithAReversedPayment();
        $staff = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->withoutVite();
        $this->actingAs($staff)->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deposit.required_minor', 600_000)
                ->where('deposit.paid_minor', 300_000)
                ->where('deposit.is_met', false));
    }

    public function test_a_reversed_refund_counts_the_money_as_kept_again(): void
    {
        $reservation = $this->asTenant(function (): Reservation {
            $reservation = $this->stayWithAReversedPayment();
            $folios = app(FolioService::class);
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            // 300,000 paid, then 2,000,000 more: a credit of 300,000 that is refunded, and the refund reversed.
            $folios->recordPayment($folio, 'edc', 2_000_000, '2026-12-05');
            $refund = $folios->recordRefund($folio, 'edc', 300_000, '2026-12-05', null, $this->finance->id, 'Overpaid');
            $folios->reverseEntry($refund, 'Refund entered twice', $this->finance->id);

            return $reservation->fresh();
        });

        $totals = ReservationTotals::for($reservation);
        $this->assertSame(2_300_000, $totals['paid_minor']);
        $this->assertSame(2_000_000, $totals['total_minor']);
        $this->assertSame(-300_000, $totals['balance_minor']);
    }

    public function test_a_reversed_cash_payment_is_not_expected_in_the_drawer(): void
    {
        $shift = $this->asTenant(function () {
            $shifts = app(\App\Services\Finance\CashShiftService::class);
            $shift = $shifts->openShift($this->property, $this->finance->id, 1_000_000);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Kadek', 'last_name' => 'Cash']),
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-11'),
                [['room_type_id' => $this->type->id]],
            );
            $folios = app(FolioService::class);
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            // 500,000 typed by mistake and reversed; 200,000 really taken.
            $mistake = $folios->recordPayment($folio, 'cash', 500_000, '2026-12-05', $shift, $this->finance->id);
            $folios->reverseEntry($mistake, 'Typed twice', $this->finance->id);
            $folios->recordPayment($folio, 'cash', 200_000, '2026-12-05', $shift, $this->finance->id);

            return $shifts->closeShift($shift, 1_200_000);
        });

        $this->assertSame(1_200_000, (int) $shift->expected_cash_minor);
        $this->assertSame(0, (int) $shift->variance_minor);
    }
}
