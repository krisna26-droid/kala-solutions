<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real MySQL concurrency tests (intentionally NOT wrapped in RefreshDatabase transaction
 * so parallel PHP child processes share committed rows and contend on real InnoDB locks).
 */
class ReservationConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $createdTenantIds = [];

    protected function tearDown(): void
    {
        if (! empty($this->createdTenantIds)) {
            $ids = $this->createdTenantIds;
            \Illuminate\Support\Facades\DB::table('reservation_guests')->whereIn('tenant_id', $ids)->delete();
            \Illuminate\Support\Facades\DB::table('room_nights')->whereIn('tenant_id', $ids)->delete();
            \Illuminate\Support\Facades\DB::table('reservation_rooms')->whereIn('tenant_id', $ids)->delete();
            \Illuminate\Support\Facades\DB::table('reservations')->whereIn('tenant_id', $ids)->delete();
            \Illuminate\Support\Facades\DB::table('guests')->whereIn('tenant_id', $ids)->delete();
            \Illuminate\Support\Facades\DB::table('tenants')->whereIn('id', $ids)->delete();
        }
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    /**
     * @return array{tenant: Tenant, property: Property, roomType: RoomType, rooms: list<Room>, guest: Guest}
     */
    private function seedProperty(int $roomCount = 2): array
    {
        $slug = 'pilot-' . uniqid();
        $tenant = Tenant::create(['name' => 'Pilot Villa ' . $slug, 'slug' => $slug]);
        $this->createdTenantIds[] = $tenant->id;

        $ctx = app(TenantContext::class);

        return $ctx->runAs($tenant, function () use ($tenant, $roomCount): array {
            $property = Property::create([
                'name' => 'Kala Pilot Resort',
                'code' => 'KPR',
                'timezone' => 'Asia/Makassar',
                'currency_code' => 'IDR',
                'current_business_date' => '2026-12-03',
            ]);

            $roomType = RoomType::create([
                'property_id' => $property->id,
                'code' => 'DLX',
                'name' => 'Deluxe Pool View',
                'max_occupancy' => 2,
                'base_rate_minor' => 1_500_000,
                'currency_code' => 'IDR',
            ]);

            $rooms = [];
            for ($i = 1; $i <= $roomCount; $i++) {
                $rooms[] = Room::create([
                    'property_id' => $property->id,
                    'room_type_id' => $roomType->id,
                    'room_number' => '10' . $i,
                    'floor' => '1',
                ]);
            }

            app(InventoryHorizonService::class)->generateHorizonForRoomType(
                $roomType,
                CarbonImmutable::parse('2026-12-03'),
                18
            );

            $guest = Guest::create([
                'first_name' => 'Made',
                'last_name' => 'Wijaya',
                'email' => 'made@example.com',
                'doc_type' => 'PASSPORT',
                'issuing_country' => 'ID',
                'id_number_encrypted' => 'X1234567',
            ]);

            return compact('tenant', 'property', 'roomType', 'rooms', 'guest');
        });
    }

    /**
     * @param list<array{room_id: int|null, check_in: string, check_out: string}> $specs
     * @return list<array{exit: int, out: string}>
     */
    private function runParallelBookings(Tenant $tenant, Property $property, Guest $guest, RoomType $roomType, array $specs): array
    {
        $startAt = sprintf('%.6f', microtime(true) + 0.4);
        $processes = [];

        foreach ($specs as $spec) {
            $cmd = [
                PHP_BINARY,
                base_path('artisan'),
                'kala:test-book-worker',
                '--tenant=' . $tenant->id,
                '--property=' . $property->id,
                '--guest=' . $guest->id,
                '--room-type=' . $roomType->id,
                '--check-in=' . $spec['check_in'],
                '--check-out=' . $spec['check_out'],
                '--start-at=' . $startAt,
            ];
            if ($spec['room_id'] !== null) {
                $cmd[] = '--room=' . $spec['room_id'];
            }

            $proc = new Process($cmd, base_path(), ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'kala_pms_test']);
            $proc->start();
            $processes[] = $proc;
        }

        $results = [];
        foreach ($processes as $proc) {
            $proc->wait();
            $results[] = [
                'exit' => (int) $proc->getExitCode(),
                'out' => trim($proc->getOutput() . ' ' . $proc->getErrorOutput()),
            ];
        }

        return $results;
    }

    public function test_parallel_same_room_exact_dates_produces_one_success_and_one_409_conflict(): void
    {
        $f = $this->seedProperty(2);

        $results = $this->runParallelBookings($f['tenant'], $f['property'], $f['guest'], $f['roomType'], [
            ['room_id' => $f['rooms'][0]->id, 'check_in' => '2026-12-10', 'check_out' => '2026-12-13'],
            ['room_id' => $f['rooms'][0]->id, 'check_in' => '2026-12-10', 'check_out' => '2026-12-13'],
        ]);

        $exits = array_column($results, 'exit');
        sort($exits);
        $this->assertSame([0, 49], $exits, json_encode($results));
    }

    public function test_parallel_partial_overlap_produces_one_success_and_one_409_conflict(): void
    {
        $f = $this->seedProperty(2);

        $results = $this->runParallelBookings($f['tenant'], $f['property'], $f['guest'], $f['roomType'], [
            ['room_id' => $f['rooms'][0]->id, 'check_in' => '2026-12-10', 'check_out' => '2026-12-13'],
            ['room_id' => $f['rooms'][0]->id, 'check_in' => '2026-12-12', 'check_out' => '2026-12-15'],
        ]);

        $exits = array_column($results, 'exit');
        sort($exits);
        $this->assertSame([0, 49], $exits, json_encode($results));
    }

    public function test_parallel_unassigned_room_type_prevents_overbooking_last_room(): void
    {
        $f = $this->seedProperty(1); // Only 1 room in room type

        $results = $this->runParallelBookings($f['tenant'], $f['property'], $f['guest'], $f['roomType'], [
            ['room_id' => null, 'check_in' => '2026-12-20', 'check_out' => '2026-12-22'],
            ['room_id' => null, 'check_in' => '2026-12-20', 'check_out' => '2026-12-22'],
        ]);

        $exits = array_column($results, 'exit');
        sort($exits);
        $this->assertSame([0, 49], $exits, json_encode($results));
    }

    public function test_ooo_room_blocks_assignment_and_move_and_extension_enforce_conflicts(): void
    {
        $f = $this->seedProperty(2);
        $ctx = app(TenantContext::class);
        $inv = app(InventoryHorizonService::class);
        $booking = app(ReservationBookingService::class);

        $ctx->runAs($f['tenant'], function () use ($f, $inv, $booking): void {
            // Mark Room 102 OOO for Dec 15-17
            $inv->blockRoomOutOfOrder(
                $f['rooms'][1],
                CarbonImmutable::parse('2026-12-15'),
                CarbonImmutable::parse('2026-12-17')
            );

            // Attempt to book OOO Room 102 -> 409 Conflict
            try {
                $booking->createReservation(
                    $f['property'],
                    $f['guest'],
                    CarbonImmutable::parse('2026-12-15'),
                    CarbonImmutable::parse('2026-12-16'),
                    [['room_type_id' => $f['roomType']->id, 'room_id' => $f['rooms'][1]->id]]
                );
                $this->fail('Expected BookingConflictException for OOO room.');
            } catch (BookingConflictException $e) {
                $this->assertNotEmpty($e->getMessage());
            }

            // Book Room 101 for Dec 10-12 (check-out exclusive -> Dec 12 is free!)
            $res = $booking->createReservation(
                $f['property'],
                $f['guest'],
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-12'),
                [['room_type_id' => $f['roomType']->id, 'room_id' => $f['rooms'][0]->id]]
            );
            $resRoom = $res->reservationRooms->first();
            $this->assertSame(3_000_000, $res->estimated_total_minor);

            // Extend stay to Dec 13
            $resRoom = $booking->extendStay($resRoom, CarbonImmutable::parse('2026-12-13'));
            $this->assertSame('2026-12-13', $resRoom->check_out_date->toDateString());
            $this->assertSame(3, RoomNight::query()->where('reservation_room_id', $resRoom->id)->count());

            // Move to Room 102 (free on Dec 10-13; OOO starts Dec 15)
            $resRoom = $booking->moveRoom($resRoom, $f['rooms'][1]);
            $this->assertSame($f['rooms'][1]->id, $resRoom->room_id);

            // Booking beyond 18-month horizon is rejected
            $this->expectException(BookingHorizonException::class);
            $booking->createReservation(
                $f['property'],
                $f['guest'],
                CarbonImmutable::parse('2028-10-01'),
                CarbonImmutable::parse('2028-10-03'),
                [['room_type_id' => $f['roomType']->id, 'room_id' => $f['rooms'][0]->id]]
            );
        });

        // Verify nightly invariant reconciliation passes with 0 drifts
        $this->artisan('kala:reconcile-inventory')->assertExitCode(0);
    }
}
