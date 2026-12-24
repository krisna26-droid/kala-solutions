<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Reservation;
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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression: out-of-order blocks and tape-chart moves must keep
 * room_type_daily_inventory (ooo_rooms / booked_count) and reservation_rooms
 * consistent with room_nights.
 */
class OooAndMoveInventoryConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    private Room $dlx101;

    private Room $dlx102;

    private Room $ste201;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Inventory Group',
            'slug' => 'kala-inv-' . Str::random(5),
        ]);

        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Nusa Dua',
            'code' => 'KND-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->deluxe = $this->createRoomType('DLX', 1_500_000);
        $this->suite = $this->createRoomType('STE', 2_500_000);

        $this->dlx101 = $this->createRoom($this->deluxe, '101');
        $this->dlx102 = $this->createRoom($this->deluxe, '102');
        $this->ste201 = $this->createRoom($this->suite, '201');

        $this->asTenant(function (): void {
            $horizon = app(InventoryHorizonService::class);
            $horizon->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2);
            $horizon->generateHorizonForRoomType($this->suite, CarbonImmutable::parse('2026-12-01'), 2);
        });
    }

    private function createRoomType(string $code, int $rate): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => $code,
            'max_occupancy' => 2,
            'base_rate_minor' => $rate,
        ]);
    }

    private function createRoom(RoomType $type, string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'room_number' => $number,
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(RoomType $type, ?Room $room, string $checkIn = '2026-12-10', string $checkOut = '2026-12-12'): Reservation
    {
        return $this->asTenant(function () use ($type, $room, $checkIn, $checkOut): Reservation {
            $guest = Guest::create([
                'tenant_id' => $this->tenant->id,
                'first_name' => 'Guest',
                'last_name' => Str::random(4),
            ]);

            $request = ['room_type_id' => $type->id];
            if ($room !== null) {
                $request['room_id'] = $room->id;
            }

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [$request]
            );
        });
    }

    /**
     * @return array<string, int>
     */
    private function inventory(RoomType $type, string $column, string $from, string $to): array
    {
        return DB::table('room_type_daily_inventory')
            ->where('room_type_id', $type->id)
            ->whereBetween('stay_date', [$from, $to])
            ->orderBy('stay_date')
            ->pluck($column, 'stay_date')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    private function oooTicket(Room $room, string $start = '2026-12-10', string $end = '2026-12-12'): MaintenanceTicket
    {
        return app(MaintenanceService::class)->createTicket($room, [
            'title' => 'AC Compressor',
            'blocks_room' => true,
            'ooo_start_date' => $start,
            'ooo_end_date' => $end,
        ]);
    }

    public function test_ooo_ticket_increments_ooo_rooms_and_resolving_releases_them(): void
    {
        $ticket = $this->oooTicket($this->dlx101);

        $this->assertSame(
            ['2026-12-09' => 0, '2026-12-10' => 1, '2026-12-11' => 1, '2026-12-12' => 0],
            $this->inventory($this->deluxe, 'ooo_rooms', '2026-12-09', '2026-12-12')
        );

        app(MaintenanceService::class)->resolveTicket($ticket);

        $this->assertSame(
            ['2026-12-10' => 0, '2026-12-11' => 0],
            $this->inventory($this->deluxe, 'ooo_rooms', '2026-12-10', '2026-12-11')
        );
        $this->assertSame(0, DB::table('room_nights')->where('maintenance_ticket_id', $ticket->id)->count());
    }

    public function test_resolving_a_ticket_twice_does_not_release_inventory_twice(): void
    {
        $first = $this->oooTicket($this->dlx101);
        $this->oooTicket($this->dlx102);

        $service = app(MaintenanceService::class);
        $service->resolveTicket($first);
        $service->resolveTicket(MaintenanceTicket::query()->findOrFail($first->id));

        // Room 102 is still out of order: exactly one OOO unit must remain.
        $this->assertSame(
            ['2026-12-10' => 1, '2026-12-11' => 1],
            $this->inventory($this->deluxe, 'ooo_rooms', '2026-12-10', '2026-12-11')
        );
    }

    public function test_ooo_ticket_cannot_take_a_unit_already_sold_to_unassigned_bookings(): void
    {
        // Both Deluxe units sold at room-type level (no physical room assigned yet).
        $this->book($this->deluxe, null);
        $this->book($this->deluxe, null);

        try {
            $this->oooTicket($this->dlx101);
            $this->fail('Expected DomainException: no spare Deluxe inventory for an OOO block.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('every room of its type is sold that night', $e->getMessage());
        }

        $this->assertSame(0, MaintenanceTicket::query()->count());
        $this->assertSame(0, DB::table('room_nights')->where('block_type', 'ooo')->count());
    }

    public function test_tape_chart_move_across_room_types_updates_reservation_room_and_inventory(): void
    {
        $reservation = $this->book($this->deluxe, $this->dlx101);
        $resRoom = $reservation->reservationRooms->first();

        $result = app(TapeChartService::class)->moveReservationRoom($this->property, $resRoom->id, $this->ste201->id);

        $this->assertTrue($result['moved']);

        $fresh = ReservationRoom::withoutGlobalScopes()->findOrFail($resRoom->id);
        $this->assertSame($this->ste201->id, (int) $fresh->room_id);
        $this->assertSame($this->suite->id, (int) $fresh->room_type_id);

        $this->assertSame(
            ['2026-12-10' => 0, '2026-12-11' => 0],
            $this->inventory($this->deluxe, 'booked_count', '2026-12-10', '2026-12-11')
        );
        $this->assertSame(
            ['2026-12-10' => 1, '2026-12-11' => 1],
            $this->inventory($this->suite, 'booked_count', '2026-12-10', '2026-12-11')
        );
    }

    public function test_tape_chart_move_rejects_an_inactive_target_room(): void
    {
        $reservation = $this->book($this->deluxe, $this->dlx101);
        $this->dlx102->update(['is_active' => false]);

        $this->expectException(DomainException::class);

        app(TapeChartService::class)->moveReservationRoom(
            $this->property,
            $reservation->reservationRooms->first()->id,
            $this->dlx102->id
        );
    }

    public function test_tape_chart_move_rejects_target_type_sold_out_to_unassigned_bookings(): void
    {
        $reservation = $this->book($this->deluxe, $this->dlx101);
        // The single Suite unit is sold at room-type level; room 201 itself has no room_nights.
        $this->book($this->suite, null);

        try {
            app(TapeChartService::class)->moveReservationRoom(
                $this->property,
                $reservation->reservationRooms->first()->id,
                $this->ste201->id
            );
            $this->fail('Expected DomainException: Suite is sold out.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('No room of this type is free on', $e->getMessage());
        }

        $this->assertSame(
            $this->dlx101->id,
            (int) ReservationRoom::withoutGlobalScopes()->findOrFail($reservation->reservationRooms->first()->id)->room_id
        );
    }
}
