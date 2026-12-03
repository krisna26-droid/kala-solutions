<?php

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Channels\ChannelManagerService;
use App\Services\Operations\MaintenanceService;
use App\Services\Pricing\RateRestrictionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChannelManagerTest extends TestCase
{
    use RefreshDatabase;

    private function seedOtaEnvironment(): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala OTA Group',
            'slug' => 'kala-ota-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Seminyak Suites',
            'code' => 'KSS-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'SUITE',
            'name' => 'Garden Suite',
            'base_occupancy' => 2,
            'max_occupancy' => 3,
            'base_rate_minor' => 1_800_000,
        ]);

        $room1 = Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '201',
        ]);

        $room2 = Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => '202',
        ]);

        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => 'OTA-RO',
            'name' => 'OTA Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_800_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 250_000,
            'is_active' => true,
        ]);

        $connection = ChannelConnection::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com Direct XML',
            'is_active' => true,
        ]);

        $mapping = ChannelRoomMapping::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_connection_id' => $connection->id,
            'room_type_id' => $roomType->id,
            'rate_plan_id' => $ratePlan->id,
            'external_room_id' => 'BDC-RM-901',
            'external_rate_id' => 'BDC-RT-STANDARD',
            'is_active' => true,
        ]);

        return [$tenant, $property, $roomType, $room1, $room2, $ratePlan, $connection, $mapping];
    }

    public function test_ari_push_calculates_exact_availability_rates_and_restrictions(): void
    {
        [, $property, , $room1, , $ratePlan, $connection] = $this->seedOtaEnvironment();

        // Put Room 201 into OOO on 2026-12-11 (reduces availability from 2 to 1)
        app(MaintenanceService::class)->createTicket($room1, [
            'title' => 'Jacuzzi Valve Maintenance',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-11',
            'ooo_end_date' => '2026-12-12',
        ]);

        // Set rate override & min_los on 2026-12-11
        app(RateRestrictionService::class)->upsertRange($ratePlan, '2026-12-11', '2026-12-11', [
            'rate_override_minor' => 2_200_000,
            'min_los' => 2,
            'closed_to_arrival' => true,
        ]);

        $result = app(ChannelManagerService::class)->pushAri($property, $connection, '2026-12-10', 3);

        $this->assertSame(3, $result['items_pushed']);
        $itemsByDate = collect($result['items'])->keyBy('stay_date');

        // Dec 10: 2 available, base rate 1.8M
        $this->assertSame(2, $itemsByDate['2026-12-10']['available_units']);
        $this->assertSame(1_800_000, $itemsByDate['2026-12-10']['rate_minor']);
        $this->assertFalse($itemsByDate['2026-12-10']['closed_to_arrival']);

        // Dec 11: 1 available (due to OOO), override rate 2.2M, min_los 2, CTA true
        $this->assertSame(1, $itemsByDate['2026-12-11']['available_units']);
        $this->assertSame(2_200_000, $itemsByDate['2026-12-11']['rate_minor']);
        $this->assertSame(2, $itemsByDate['2026-12-11']['min_los']);
        $this->assertTrue($itemsByDate['2026-12-11']['closed_to_arrival']);
    }

    public function test_ota_reservation_pull_allocates_room_locks_nights_broadcasts_and_is_idempotent(): void
    {
        Event::fake([TapeChartUpdated::class]);

        [, $property, , $room1, , , $connection] = $this->seedOtaEnvironment();
        $service = app(ChannelManagerService::class);

        $otaPayload = [
            'external_booking_id' => 'BDC-2026-889900',
            'external_room_id' => 'BDC-RM-901',
            'external_rate_id' => 'BDC-RT-STANDARD',
            'check_in' => '2026-12-15',
            'check_out' => '2026-12-18',
            'adults' => 2,
            'children' => 0,
            'currency' => 'IDR',
            'total_minor' => 5_400_000,
            'guest' => [
                'first_name' => 'Chloe',
                'last_name' => 'Bennett',
                'email' => 'chloe@example.com',
                'nationality_code' => 'AU',
            ],
        ];

        // First pull creates reservation, allocates Room 201, locks 3 nights, and dispatches Reverb event
        $first = $service->ingestReservation($property, $connection, $otaPayload);
        $this->assertFalse($first['idempotent_skip']);
        $this->assertSame('ingested', $first['status']);
        $this->assertSame($room1->id, $first['room_id']);
        $this->assertCount(3, $first['dates']);

        $this->assertSame(
            3,
            DB::table('room_nights')->where('room_id', $room1->id)->where('block_type', 'reservation')->count()
        );

        Event::assertDispatched(TapeChartUpdated::class, function (TapeChartUpdated $event) use ($property, $room1) {
            return $event->propertyId === $property->id
                && $event->action === 'ota_booking_ingested'
                && $event->toRoomId === $room1->id;
        });

        // Duplicate pull with same external_booking_id is idempotently skipped
        $duplicate = $service->ingestReservation($property, $connection, $otaPayload);
        $this->assertTrue($duplicate['idempotent_skip']);
        $this->assertSame('already_ingested', $duplicate['status']);
    }

    public function test_ota_reservation_pull_rejects_overbooking_when_no_rooms_available(): void
    {
        [, $property, , , , , $connection] = $this->seedOtaEnvironment();
        $service = app(ChannelManagerService::class);

        $basePayload = [
            'external_room_id' => 'BDC-RM-901',
            'external_rate_id' => 'BDC-RT-STANDARD',
            'check_in' => '2026-12-20',
            'check_out' => '2026-12-22',
            'total_minor' => 3_600_000,
            'guest' => ['first_name' => 'Guest', 'last_name' => 'One'],
        ];

        // Fill Room 201 and Room 202 (only 2 rooms exist in SUITE)
        $service->ingestReservation($property, $connection, array_merge($basePayload, ['external_booking_id' => 'BDC-001']));
        $service->ingestReservation($property, $connection, array_merge($basePayload, ['external_booking_id' => 'BDC-002']));

        // 3rd OTA booking on overlapping dates must throw DomainException
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('overbooking conflict');

        $service->ingestReservation($property, $connection, array_merge($basePayload, ['external_booking_id' => 'BDC-003']));
    }
}
