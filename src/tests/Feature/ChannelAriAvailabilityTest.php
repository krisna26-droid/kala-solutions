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
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Channels\ChannelManagerService;
use App\Services\Operations\FrontDeskService;
use App\Services\Operations\MaintenanceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression: the availability sent to channels must count every room sold, including bookings that
 * have no room assigned yet. Counting only assigned room nights told channels there were free rooms
 * that were already sold, which leads to overbooking.
 */
class ChannelAriAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    private ChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala ARI', 'slug' => 'kala-ari-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ARI',
            'code' => 'ARI' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['R1', 'R2', 'R3'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $plan = RatePlan::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id,
            'code' => 'BAR', 'name' => 'Best available', 'meal_plan' => 'RO', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
        $this->connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'channel_code' => 'agoda', 'name' => 'Agoda', 'is_active' => true,
        ]);
        ChannelRoomMapping::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'channel_connection_id' => $this->connection->id,
            'room_type_id' => $this->type->id, 'rate_plan_id' => $plan->id,
            'external_room_id' => 'AG-DLX', 'external_rate_id' => 'AG-BAR', 'is_active' => true,
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(string $in, string $out, ?Room $room = null): Reservation
    {
        return $this->asTenant(fn () => app(ReservationBookingService::class)->createReservation(
            $this->property,
            Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]),
            CarbonImmutable::parse($in),
            CarbonImmutable::parse($out),
            [array_filter(['room_type_id' => $this->type->id, 'room_id' => $room?->id])],
        ));
    }

    /** @return array<string, int> available units per night */
    private function availability(string $start, int $days): array
    {
        return collect($this->asTenant(fn () => app(ChannelManagerService::class)
            ->buildAriPayload($this->property, $this->connection, $start, $days)))
            ->mapWithKeys(fn (array $item): array => [$item['stay_date'] => (int) $item['available_units']])
            ->all();
    }

    public function test_bookings_without_a_room_yet_count_as_sold_for_channels(): void
    {
        // The 15th: one booking with no room assigned. The 16th: one booking in room R1.
        $unassigned = $this->book('2026-12-15', '2026-12-16');
        $this->book('2026-12-16', '2026-12-17', $this->rooms['R1']);

        $this->assertSame(['2026-12-15' => 2, '2026-12-16' => 2, '2026-12-17' => 3], $this->availability('2026-12-15', 3));

        // Out of order and sold are both counted, without counting a room twice.
        $this->asTenant(fn () => app(MaintenanceService::class)->createTicket($this->rooms['R2'], [
            'title' => 'Aircon repair',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-15',
            'ooo_end_date' => '2026-12-17',
        ]));
        $this->assertSame(['2026-12-15' => 1, '2026-12-16' => 1, '2026-12-17' => 3], $this->availability('2026-12-15', 3));

        // A cancelled booking gives its room back to the channels.
        $this->asTenant(fn () => app(FrontDeskService::class)->cancel($unassigned, null, 'Guest cancelled', true, 'test'));
        $this->assertSame(['2026-12-15' => 2, '2026-12-16' => 1, '2026-12-17' => 3], $this->availability('2026-12-15', 3));
    }

    public function test_a_sold_out_night_is_sent_as_closed(): void
    {
        $this->book('2026-12-20', '2026-12-21');
        $this->book('2026-12-20', '2026-12-21');
        $this->book('2026-12-20', '2026-12-21', $this->rooms['R3']);

        $item = collect($this->asTenant(fn () => app(ChannelManagerService::class)
            ->buildAriPayload($this->property, $this->connection, '2026-12-20', 1)))->first();

        $this->assertSame(0, (int) $item['available_units']);
        $this->assertTrue((bool) $item['stop_sell']);
    }
}
