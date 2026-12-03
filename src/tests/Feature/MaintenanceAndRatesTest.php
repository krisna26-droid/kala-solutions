<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Operations\MaintenanceService;
use App\Services\Pricing\RateRestrictionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MaintenanceAndRatesTest extends TestCase
{
    use RefreshDatabase;

    private function seedPropertyAndRoom(): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Villa Group',
            'slug' => 'kala-villa-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'KUB-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe Pool',
            'base_occupancy' => 2,
            'max_occupancy' => 3,
            'base_rate_minor' => 1_500_000,
        ]);

        $room = Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '101',
        ]);

        return [$tenant, $property, $roomType, $room];
    }

    public function test_ooo_maintenance_ticket_blocks_and_releases_room_nights(): void
    {
        [, , , $room] = $this->seedPropertyAndRoom();
        $service = app(MaintenanceService::class);

        $ticket = $service->createTicket($room, [
            'title' => 'AC Compressor Replacement',
            'priority' => 'high',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-10',
            'ooo_end_date' => '2026-12-13',
        ]);

        $this->assertSame('open', $ticket->status);
        $this->assertSame(
            3,
            DB::table('room_nights')->where('room_id', $room->id)->where('block_type', 'ooo')->count()
        );

        // Overlapping OOO ticket must fail
        try {
            $service->createTicket($room, [
                'title' => 'Plumbing Check',
                'blocks_room' => true,
                'ooo_start_date' => '2026-12-12',
                'ooo_end_date' => '2026-12-14',
            ]);
            $this->fail('Expected DomainException for overlapping OOO block.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already has an active reservation or OOO block', $e->getMessage());
        }

        // Resolving releases room_nights
        $resolved = $service->resolveTicket($ticket);
        $this->assertSame('resolved', $resolved->status);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertSame(
            0,
            DB::table('room_nights')->where('room_id', $room->id)->where('block_type', 'ooo')->count()
        );
    }

    public function test_rate_quote_applies_overrides_extra_person_and_enforces_cta_ctd_los_stop_sell(): void
    {
        [$tenant, $property, $roomType] = $this->seedPropertyAndRoom();
        $pricing = app(RateRestrictionService::class);

        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => 'BAR-BB',
            'name' => 'Best Available Rate (Breakfast)',
            'meal_plan' => 'BB',
            'base_rate_minor' => 1_500_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 300_000,
            'is_active' => true,
        ]);

        // High season override on Dec 11 + min_los 2 on Dec 10
        $pricing->upsertRange($ratePlan, '2026-12-10', '2026-12-10', [
            'min_los' => 2,
        ]);
        $pricing->upsertRange($ratePlan, '2026-12-11', '2026-12-11', [
            'rate_override_minor' => 2_000_000,
        ]);

        // Valid 2-night stay for 3 adults (1 extra person)
        $quote = $pricing->quoteStay($ratePlan, '2026-12-10', '2026-12-12', 3);
        $this->assertSame('BB', $quote['meal_plan']);
        $this->assertSame(2, $quote['nights']);
        $this->assertSame(3_500_000, $quote['room_total_minor']); // 1.5M + 2.0M
        $this->assertSame(600_000, $quote['extra_person_total_minor']); // 300k * 2 nights
        $this->assertSame(4_100_000, $quote['total_minor']);

        // Min LOS violation (1 night on Dec 10)
        try {
            $pricing->quoteStay($ratePlan, '2026-12-10', '2026-12-11', 2);
            $this->fail('Expected Min LOS DomainException.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Minimum length of stay', $e->getMessage());
        }

        // CTA violation
        $pricing->upsertRange($ratePlan, '2026-12-15', '2026-12-15', ['closed_to_arrival' => true]);
        try {
            $pricing->quoteStay($ratePlan, '2026-12-15', '2026-12-17', 2);
            $this->fail('Expected CTA DomainException.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Closed to Arrival', $e->getMessage());
        }

        // CTD violation
        $pricing->upsertRange($ratePlan, '2026-12-18', '2026-12-18', ['closed_to_departure' => true]);
        try {
            $pricing->quoteStay($ratePlan, '2026-12-16', '2026-12-18', 2);
            $this->fail('Expected CTD DomainException.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Closed to Departure', $e->getMessage());
        }

        // Stop-Sell violation
        $pricing->upsertRange($ratePlan, '2026-12-20', '2026-12-20', ['stop_sell' => true]);
        try {
            $pricing->quoteStay($ratePlan, '2026-12-19', '2026-12-21', 2);
            $this->fail('Expected Stop-Sell DomainException.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Stop-Sell', $e->getMessage());
        }
    }
}
