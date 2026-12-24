<?php

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\Guest;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\MaintenanceService;
use App\Services\Operations\TapeChartService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class TapeChartAndRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private function createPropertyWithRooms(int $roomCount): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Resort Group',
            'slug' => 'kala-resort-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'KSM-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-01',
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'STD',
            'name' => 'Standard Room',
            'base_occupancy' => 2,
            'max_occupancy' => 3,
            'base_rate_minor' => 1_200_000,
        ]);

        $now = now();
        $roomRows = [];
        for ($i = 1; $i <= $roomCount; $i++) {
            $roomRows[] = [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $roomType->id,
                'room_number' => (string) (100 + $i),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('rooms')->insert($roomRows);

        $rooms = Room::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->orderBy('id')
            ->get();

        return [$tenant, $property, $rooms];
    }

    public function test_tape_chart_matrix_handles_100_rooms_by_90_days_efficiently(): void
    {
        [$tenant, $property, $rooms] = $this->createPropertyWithRooms(100);

        // Seed an OOO block on room #1 for 3 nights
        $firstRoom = $rooms->first();
        DB::table('room_nights')->insert([
            [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_id' => $firstRoom->id,
                'stay_date' => '2026-12-01',
                'block_type' => 'ooo',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_id' => $firstRoom->id,
                'stay_date' => '2026-12-02',
                'block_type' => 'ooo',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $service = app(TapeChartService::class);
        $matrix = $service->getMatrix($property, '2026-12-01', 90);

        $this->assertSame(100, $matrix['room_count']);
        $this->assertSame(90, $matrix['days']);
        $this->assertCount(90, $matrix['dates']);
        $this->assertSame('ooo', $matrix['rooms'][0]['cells']['2026-12-01']['block_type']);
        $this->assertSame('ooo', $matrix['rooms'][0]['cells']['2026-12-02']['block_type']);
    }

    public function test_move_reservation_room_updates_inventory_blocks_conflicts_and_broadcasts_reverb_event(): void
    {
        Event::fake([TapeChartUpdated::class]);

        [$tenant, $property, $rooms] = $this->createPropertyWithRooms(3);
        $roomA = $rooms[0];
        $roomB = $rooms[1];
        $roomC = $rooms[2];

        // Real 2-night reservation in Room A (Dec 05-06) and an OOO block on Room C (Dec 06).
        $resRoom = app(TenantContext::class)->runAs($tenant, function () use ($tenant, $property, $roomA): ReservationRoom {
            $roomType = RoomType::query()->findOrFail($roomA->room_type_id);
            app(InventoryHorizonService::class)->generateHorizonForRoomType($roomType, CarbonImmutable::parse('2026-12-01'), 1);

            $guest = Guest::create(['tenant_id' => $tenant->id, 'first_name' => 'Tape', 'last_name' => 'Chart']);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse('2026-12-05'),
                CarbonImmutable::parse('2026-12-07'),
                [['room_type_id' => $roomA->room_type_id, 'room_id' => $roomA->id]]
            );

            return $reservation->reservationRooms->first();
        });

        app(MaintenanceService::class)->createTicket($roomC, [
            'title' => 'Leaking shower',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-06',
            'ooo_end_date' => '2026-12-07',
        ]);

        $service = app(TapeChartService::class);

        // Moving to Room C must fail due to OOO conflict on Dec 06
        try {
            $service->moveReservationRoom($property, $resRoom->id, $roomC->id);
            $this->fail('Expected DomainException when moving onto an OOO room.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('is already occupied or out of order', $e->getMessage());
        }

        Event::assertNotDispatched(TapeChartUpdated::class);

        // Moving to available Room B must succeed and dispatch Reverb broadcast event
        $result = $service->moveReservationRoom($property, $resRoom->id, $roomB->id);
        $this->assertTrue($result['moved']);
        $this->assertSame($roomA->id, $result['from_room_id']);
        $this->assertSame($roomB->id, $result['to_room_id']);
        $this->assertSame(['2026-12-05', '2026-12-06'], $result['dates']);

        $this->assertSame(
            2,
            DB::table('room_nights')->where('room_id', $roomB->id)->where('reservation_room_id', $resRoom->id)->count()
        );
        $this->assertSame(
            0,
            DB::table('room_nights')->where('room_id', $roomA->id)->where('reservation_room_id', $resRoom->id)->count()
        );
        $this->assertSame($roomB->id, (int) ReservationRoom::withoutGlobalScopes()->findOrFail($resRoom->id)->room_id);

        Event::assertDispatched(TapeChartUpdated::class, function (TapeChartUpdated $event) use ($property, $roomA, $roomB, $resRoom) {
            return $event->propertyId === $property->id
                && $event->action === 'room_moved'
                && $event->fromRoomId === $roomA->id
                && $event->toRoomId === $roomB->id
                && $event->reservationRoomId === $resRoom->id;
        });
    }
}
