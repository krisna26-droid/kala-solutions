<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Channels\ChannelManagerService;
use App\Services\Operations\FrontDeskService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression: OTA bookings must go through the same booking path as every other
 * reservation, so room_type_daily_inventory, room_nights and reservation_rooms
 * stay consistent (counted, cancellable, chargeable).
 */
class OtaIngestInventoryConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private Room $room1;

    private Room $room2;

    private ChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala OTA Consistency',
            'slug' => 'kala-ota-cons-' . Str::random(5),
        ]);

        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Legian',
            'code' => 'KLG-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
        ]);

        $this->room1 = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => '101',
        ]);

        $this->room2 = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => '102',
        ]);

        $ratePlan = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'code' => 'OTA-RO',
            'name' => 'OTA Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_500_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);

        $this->connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'channel_code' => 'agoda',
            'name' => 'Agoda',
            'is_active' => true,
        ]);

        ChannelRoomMapping::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'channel_connection_id' => $this->connection->id,
            'room_type_id' => $this->roomType->id,
            'rate_plan_id' => $ratePlan->id,
            'external_room_id' => 'AGD-RM-1',
            'external_rate_id' => 'AGD-RT-1',
            'is_active' => true,
        ]);

        app(TenantContext::class)->runAs($this->tenant, function (): void {
            app(InventoryHorizonService::class)->generateHorizonForRoomType(
                $this->roomType,
                CarbonImmutable::parse('2026-12-01'),
                2
            );
        });
    }

    private function otaPayload(string $bookingId, string $checkIn = '2026-12-15', string $checkOut = '2026-12-17'): array
    {
        return [
            'external_booking_id' => $bookingId,
            'external_room_id' => 'AGD-RM-1',
            'external_rate_id' => 'AGD-RT-1',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'adults' => 2,
            'currency' => 'IDR',
            'total_minor' => 3_200_000,
            'guest' => [
                'first_name' => 'Chloe',
                'last_name' => 'Bennett',
                'email' => 'chloe@example.com',
                'nationality_code' => 'AU',
            ],
        ];
    }

    private function ingest(string $bookingId, string $checkIn = '2026-12-15', string $checkOut = '2026-12-17'): array
    {
        return app(ChannelManagerService::class)->ingestReservation(
            $this->property,
            $this->connection,
            $this->otaPayload($bookingId, $checkIn, $checkOut)
        );
    }

    /**
     * @return array<string, int>
     */
    private function bookedCounts(string $from, string $to): array
    {
        return DB::table('room_type_daily_inventory')
            ->where('room_type_id', $this->roomType->id)
            ->whereBetween('stay_date', [$from, $to])
            ->orderBy('stay_date')
            ->pluck('booked_count', 'stay_date')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    public function test_ota_booking_increments_room_type_inventory(): void
    {
        $this->ingest('AGD-1001');

        $this->assertSame(
            ['2026-12-14' => 0, '2026-12-15' => 1, '2026-12-16' => 1, '2026-12-17' => 0],
            $this->bookedCounts('2026-12-14', '2026-12-17')
        );
    }

    public function test_ota_reservation_room_is_active_and_primary_guest_is_linked(): void
    {
        $result = $this->ingest('AGD-1002');

        $reservationRoom = DB::table('reservation_rooms')->where('id', $result['reservation_room_id'])->first();
        $this->assertSame('active', $reservationRoom->status);

        $reservation = DB::table('reservations')->where('id', $result['reservation_id'])->first();
        $this->assertSame('confirmed', $reservation->status);
        $this->assertSame('agoda', $reservation->source);

        $this->assertTrue(
            DB::table('reservation_guests')
                ->where('reservation_id', $result['reservation_id'])
                ->where('guest_id', $reservation->primary_guest_id)
                ->where('is_primary', true)
                ->exists()
        );

        $guest = Guest::withoutGlobalScopes()->findOrFail($reservation->primary_guest_id);
        $this->assertNotEmpty($guest->uuid);
        $this->assertSame('AU', $guest->nationality_code);
    }

    public function test_ota_booking_never_allocates_an_inactive_room(): void
    {
        $this->room1->update(['is_active' => false]);

        $result = $this->ingest('AGD-1003');

        $this->assertSame($this->room2->id, $result['room_id']);
        $this->assertSame('102', $result['room_number']);
    }

    public function test_cancelling_an_ota_booking_releases_room_nights_and_inventory(): void
    {
        $result = $this->ingest('AGD-1004');

        $staff = new User;
        $staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        app(TenantContext::class)->runAs($this->tenant, function () use ($result, $staff): void {
            $reservation = Reservation::query()->findOrFail($result['reservation_id']);
            app(FrontDeskService::class)->cancel($reservation, $staff->id, 'Cancelled by OTA');
        });

        $this->assertSame(0, DB::table('room_nights')->where('reservation_room_id', $result['reservation_room_id'])->count());
        $this->assertSame(
            ['2026-12-15' => 0, '2026-12-16' => 0],
            $this->bookedCounts('2026-12-15', '2026-12-16')
        );
    }

    public function test_ota_booking_respects_inventory_held_by_unassigned_reservations(): void
    {
        // A room-type-level booking without a physical room holds 1 of the 2 Deluxe units.
        app(TenantContext::class)->runAs($this->tenant, function (): void {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Walk', 'last_name' => 'In']);
            app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-15'),
                CarbonImmutable::parse('2026-12-17'),
                [['room_type_id' => $this->roomType->id]]
            );
        });

        $this->ingest('AGD-1005');

        // Room 102 has no room_nights, but the Deluxe type is sold out (walk-in + OTA = 2 units).
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('overbooking conflict');

        $this->ingest('AGD-1006');
    }

    public function test_rejected_ota_booking_leaves_no_partial_records(): void
    {
        $this->ingest('AGD-2001');
        $this->ingest('AGD-2002');

        $reservationsBefore = DB::table('reservations')->count();
        $guestsBefore = DB::table('guests')->count();

        try {
            $this->ingest('AGD-2003');
            $this->fail('Expected overbooking conflict.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('overbooking conflict', $e->getMessage());
        }

        $this->assertSame($reservationsBefore, DB::table('reservations')->count());
        $this->assertSame($guestsBefore, DB::table('guests')->count());
        $this->assertFalse(
            DB::table('channel_sync_logs')->where('external_event_id', 'AGD-2003')->exists()
        );
    }
}
