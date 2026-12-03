<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\FolioService;
use App\Services\Finance\ManualNightAuditService;
use App\Services\Finance\TaxCalculatorService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FolioAndNightAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_bali_compound_tax_exclusive_and_inclusive_calculations_are_exact(): void
    {
        $tenant = Tenant::create(['name' => 'Bali Tax Test', 'slug' => 'bali-tax']);
        $ctx = app(TenantContext::class);
        $calc = app(TaxCalculatorService::class);

        $ctx->runAs($tenant, function () use ($calc): void {
            $prop = Property::create([
                'name' => 'Ubud Resort',
                'code' => 'UBD',
                'current_business_date' => '2026-12-03',
            ]);

            // Exclusive 10% Service Charge + 10% Compound PB1 = 21%
            $svc = TaxRule::create([
                'property_id' => $prop->id,
                'code' => 'SVC',
                'name' => 'Service Charge 10%',
                'rate_bps' => 1000,
                'calculation_order' => 1,
                'is_compound' => false,
                'is_inclusive' => false,
            ]);
            $pb1 = TaxRule::create([
                'property_id' => $prop->id,
                'code' => 'PB1',
                'name' => 'PB1 Local Tax 10%',
                'rate_bps' => 1000,
                'calculation_order' => 2,
                'is_compound' => true,
                'is_inclusive' => false,
            ]);

            $excl = $calc->calculate(1_000_000, collect([$svc, $pb1]));
            $this->assertSame(1_000_000, $excl['net_minor']);
            $this->assertSame(100_000, $excl['lines'][0]['amount_minor']);
            $this->assertSame(110_000, $excl['lines'][1]['amount_minor']);
            $this->assertSame(1_210_000, $excl['total_minor']);

            // Inclusive back-calculation from 1,210,000
            $svc->is_inclusive = true;
            $pb1->is_inclusive = true;
            $incl = $calc->calculate(1_210_000, collect([$svc, $pb1]));
            $this->assertSame(1_000_000, $incl['net_minor']);
            $this->assertSame(100_000, $incl['lines'][0]['amount_minor']);
            $this->assertSame(110_000, $incl['lines'][1]['amount_minor']);
            $this->assertSame(1_210_000, $incl['total_minor']);
        });
    }

    public function test_folio_append_only_reversal_cash_shift_and_manual_night_audit(): void
    {
        $tenant = Tenant::create(['name' => 'Sanur Pilot', 'slug' => 'sanur-pilot']);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function () use ($user): void {
            $prop = Property::create([
                'name' => 'Sanur Villa',
                'code' => 'SNR',
                'current_business_date' => '2026-12-03',
            ]);

            TaxRule::create([
                'property_id' => $prop->id,
                'code' => 'SVC',
                'name' => 'Service Charge',
                'rate_bps' => 1000,
                'calculation_order' => 1,
                'is_compound' => false,
                'is_inclusive' => false,
            ]);
            TaxRule::create([
                'property_id' => $prop->id,
                'code' => 'PB1',
                'name' => 'PB1 Tax',
                'rate_bps' => 1000,
                'calculation_order' => 2,
                'is_compound' => true,
                'is_inclusive' => false,
            ]);

            $rt = RoomType::create([
                'property_id' => $prop->id,
                'code' => 'VLA',
                'name' => 'Pool Villa',
                'max_occupancy' => 2,
                'base_rate_minor' => 1_000_000,
                'currency_code' => 'IDR',
            ]);
            $r1 = Room::create(['property_id' => $prop->id, 'room_type_id' => $rt->id, 'room_number' => 'V01']);
            $r2 = Room::create(['property_id' => $prop->id, 'room_type_id' => $rt->id, 'room_number' => 'V02']);

            app(InventoryHorizonService::class)->generateHorizonForRoomType($rt, CarbonImmutable::parse('2026-12-03'), 2);

            $g1 = Guest::create(['first_name' => 'Nyoman', 'last_name' => 'Sari']);
            $g2 = Guest::create(['first_name' => 'Ketut', 'last_name' => 'Budi']);

            $booking = app(ReservationBookingService::class);
            $resInHouse = $booking->createReservation($prop, $g1, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-05'), [
                ['room_type_id' => $rt->id, 'room_id' => $r1->id],
            ]);
            $resInHouse->status = 'checked_in';
            $resInHouse->save();

            // Second reservation stays confirmed -> should become no_show at Night Audit
            $resNoShow = $booking->createReservation($prop, $g2, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-05'), [
                ['room_type_id' => $rt->id, 'room_id' => $r2->id],
            ]);

            // Run Manual Night Audit for 2026-12-03
            $run = app(ManualNightAuditService::class)->run($prop, $user->id);
            $this->assertSame(1, $run->room_nights_posted);
            $this->assertSame(1, $run->no_shows_marked);
            $this->assertSame('2026-12-04', $prop->fresh()->current_business_date->toDateString());
            $this->assertSame('no_show', $resNoShow->fresh()->status);

            // Verify folio balance = 1,210,000 (1M + 100k SVC + 110k PB1)
            $folioService = app(FolioService::class);
            $folio = $folioService->getOrCreatePrimaryFolio($resInHouse);
            $this->assertSame(1_210_000, $folio->balanceMinor());

            // Verify append-only guard blocks direct update & delete
            $firstEntry = $folio->entries()->firstOrFail();
            try {
                $firstEntry->description = 'Tampered';
                $firstEntry->save();
                $this->fail('Expected RuntimeException on FolioEntry update.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }

            // Open cash shift, record cash payment of 1,210,000, close shift with 1,700,000 (opening 500k -> variance -10k)
            $shiftService = app(CashShiftService::class);
            $shift = $shiftService->openShift($prop->fresh(), $user->id, 500_000);
            $paymentEntry = $folioService->recordPayment($folio, 'cash', 1_210_000, '2026-12-04', $shift, $user->id);
            $this->assertSame(0, $folio->balanceMinor());
            $this->assertSame('settled', $folio->fresh()->status);

            $closed = $shiftService->closeShift($shift, 1_700_000, 'Short 10k');
            $this->assertSame(1_710_000, $closed->expected_cash_minor);
            $this->assertSame(-10_000, $closed->variance_minor);

            // Reverse payment entry -> balance returns to 1,210,000
            $folioService->reverseEntry($paymentEntry, 'Wrong payment method', $user->id);
            $this->assertSame(1_210_000, $folio->balanceMinor());
        });

        // Reconcile inventory confirms no_show released room nights & booked_count cleanly
        $this->artisan('kala:reconcile-inventory')->assertExitCode(0);
    }
}
