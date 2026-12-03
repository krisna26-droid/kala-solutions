<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\HousekeepingTask;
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
use App\Services\Operations\FrontDeskService;
use App\Services\Operations\HousekeepingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FrontDeskAndHousekeepingTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_phase1_pilot_lifecycle_booking_to_housekeeping(): void
    {
        $tenant = Tenant::create(['name' => 'Pilot E2E', 'slug' => 'pilot-e2e']);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function () use ($user): void {
            $prop = Property::create([
                'name' => 'Sanur Pilot',
                'code' => 'SPL',
                'current_business_date' => '2026-12-03',
            ]);
            TaxRule::create(['property_id' => $prop->id, 'code' => 'SVC', 'name' => 'Service', 'rate_bps' => 1000, 'calculation_order' => 1]);
            TaxRule::create(['property_id' => $prop->id, 'code' => 'PB1', 'name' => 'PB1', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true]);

            $rt = RoomType::create(['property_id' => $prop->id, 'code' => 'DLX', 'name' => 'Deluxe', 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR']);
            $room = Room::create(['property_id' => $prop->id, 'room_type_id' => $rt->id, 'room_number' => '101']);
            app(InventoryHorizonService::class)->generateHorizonForRoomType($rt, CarbonImmutable::parse('2026-12-03'), 2);

            $guest = Guest::create(['first_name' => 'Ayu', 'last_name' => 'Lestari']);
            $res = app(ReservationBookingService::class)->createReservation(
                $prop,
                $guest,
                CarbonImmutable::parse('2026-12-03'),
                CarbonImmutable::parse('2026-12-04'),
                [['room_type_id' => $rt->id, 'room_id' => $room->id]]
            );

            $frontDesk = app(FrontDeskService::class);
            $res = $frontDesk->checkIn($res, $user->id);
            $this->assertSame('checked_in', $res->status);

            // Night Audit posts 1,210,000
            app(ManualNightAuditService::class)->run($prop, $user->id);

            // Unpaid checkout MUST be blocked
            try {
                $frontDesk->checkOut($res, $user->id);
                $this->fail('Expected RuntimeException when checking out with unpaid balance.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('unpaid folio balance', $e->getMessage());
            }

            // Open shift, pay 1,210,000 cash, checkout succeeds
            $shift = app(CashShiftService::class)->openShift($prop->fresh(), $user->id, 200_000);
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($res);
            app(FolioService::class)->recordPayment($folio, 'cash', 1_210_000, '2026-12-04', $shift, $user->id);

            $res = $frontDesk->checkOut($res, $user->id);
            $this->assertSame('checked_out', $res->status);
            $this->assertSame('dirty', $room->fresh()->housekeeping_status);
            $this->assertSame(1, HousekeepingTask::query()->where('room_id', $room->id)->where('status', 'pending')->count());

            // Housekeeping marks room clean -> inspected
            app(HousekeepingService::class)->updateRoomStatus($room->fresh(), 'inspected', $user->id);
            $this->assertSame('inspected', $room->fresh()->housekeeping_status);
            $this->assertSame(1, HousekeepingTask::query()->where('room_id', $room->id)->where('status', 'inspected')->count());
        });
    }
}
