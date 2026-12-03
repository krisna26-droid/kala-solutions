<?php

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Operations\TapeChartService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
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
        Schema::disableForeignKeyConstraints();
        try {

        [$tenant, $property, $rooms] = $this->createPropertyWithRooms(3);
        $roomA = $rooms[0];
        $roomB = $rooms[1];
        $roomC = $rooms[2];

        // Seed 2 nights for reservation_room_id = 501 in Room A
        DB::table('room_nights')->insert([
            [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_id' => $roomA->id,
                'stay_date' => '2026-12-05',
                'block_type' => 'reservation',
                'reservation_room_id' => 501,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_id' => $roomA->id,
                'stay_date' => '2026-12-06',
                'block_type' => 'reservation',
                'reservation_room_id' => 501,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // Room C has an OOO block on Dec 06 (conflict)
            [
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_id' => $roomC->id,
                'stay_date' => '2026-12-06',
                'block_type' => 'ooo',
                'reservation_room_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $service = app(TapeChartService::class);

        // Moving to Room C must fail due to OOO conflict on Dec 06
        try {
            $service->moveReservationRoom($property, 501, $roomC->id);
            $this->fail('Expected DomainException when moving onto an OOO room.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('conflict', $e->getMessage());
        }

        Event::assertNotDispatched(TapeChartUpdated::class);

        // Moving to available Room B must succeed and dispatch Reverb broadcast event
        $result = $service->moveReservationRoom($property, 501, $roomB->id);
        $this->assertTrue($result['moved']);
        $this->assertSame($roomA->id, $result['from_room_id']);
        $this->assertSame($roomB->id, $result['to_room_id']);

        $this->assertSame(
            2,
            DB::table('room_nights')->where('room_id', $roomB->id)->where('reservation_room_id', 501)->count()
        );
        $this->assertSame(
            0,
            DB::table('room_nights')->where('room_id', $roomA->id)->where('reservation_room_id', 501)->count()
        );

        Event::assertDispatched(TapeChartUpdated::class, function (TapeChartUpdated $event) use ($property, $roomA, $roomB) {
            return $event->propertyId === $property->id
                && $event->action === 'room_moved'
                && $event->fromRoomId === $roomA->id
                && $event->toRoomId === $roomB->id
                && $event->reservationRoomId === 501;
        });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
}
