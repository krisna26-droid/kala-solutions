<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\MaintenanceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression: room_type_daily_inventory.total_rooms must follow room
 * creation/activation, and inventory drift (from legacy raw writes) must be
 * detectable by kala:reconcile-inventory and fixable by kala:repair-inventory.
 */
class RoomInventorySyncAndRepairTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private Room $room101;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Sync Group',
            'slug' => 'kala-sync-' . Str::random(5),
        ]);

        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed',
            'code' => 'KAM-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
        ]);

        $this->room101 = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => '101',
        ]);

        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-10'), 2));

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ])->save();
        $this->grantRole($this->staff);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function postAsStaff(string $uri, array $payload = [])
    {
        return $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function inventoryValue(RoomType $type, string $date, string $column): ?int
    {
        $value = DB::table('room_type_daily_inventory')
            ->where('room_type_id', $type->id)
            ->where('stay_date', $date)
            ->value($column);

        return $value === null ? null : (int) $value;
    }

    private function book(?Room $room, string $checkIn = '2026-12-15', string $checkOut = '2026-12-17'): Reservation
    {
        return $this->asTenant(function () use ($room, $checkIn, $checkOut): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Guest', 'last_name' => Str::random(4)]);
            $request = ['room_type_id' => $this->deluxe->id];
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

    // ---------------------------------------------------------------- room count sync

    public function test_adding_a_room_increases_total_rooms_in_the_existing_horizon(): void
    {
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));

        $this->postAsStaff('/rates/rooms', ['room_type_id' => $this->deluxe->id, 'room_number' => '102'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));
    }

    public function test_new_room_type_gets_a_horizon_and_is_bookable_from_the_front_desk(): void
    {
        $this->postAsStaff('/rates/room-types', [
            'code' => 'VLA',
            'name' => 'Pool Villa',
            'max_occupancy' => 2,
            'base_rate_minor' => 3_000_000,
        ])->assertSessionHasNoErrors();

        $villa = RoomType::withoutGlobalScopes()->where('property_id', $this->property->id)->where('code', 'VLA')->firstOrFail();

        $this->postAsStaff('/rates/rooms', ['room_type_id' => $villa->id, 'room_number' => 'V1'])->assertSessionHasNoErrors();
        $villaRoom = Room::withoutGlobalScopes()->where('property_id', $this->property->id)->where('room_number', 'V1')->firstOrFail();

        $this->assertSame(1, $this->inventoryValue($villa, '2027-06-01', 'total_rooms'));

        $this->postAsStaff('/reservations', [
            'first_name' => 'Ayu',
            'last_name' => 'Lestari',
            'room_id' => $villaRoom->id,
            'check_in_date' => '2027-06-01',
            'check_out_date' => '2027-06-03',
        ]);

        $this->assertTrue(
            Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->where('check_in_date', '2027-06-01')->exists(),
            'Front-desk booking for a new room type must succeed (inventory horizon present).'
        );
    }

    public function test_deactivating_and_reactivating_a_room_updates_total_rooms(): void
    {
        $this->postAsStaff('/rates/rooms', ['room_type_id' => $this->deluxe->id, 'room_number' => '102']);
        $room102 = Room::withoutGlobalScopes()->where('room_number', '102')->firstOrFail();

        $this->postAsStaff("/rates/rooms/{$room102->id}/toggle")->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));

        $this->postAsStaff("/rates/rooms/{$room102->id}/toggle")->assertSessionHasNoErrors();
        $this->assertSame(2, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));
    }

    public function test_cannot_deactivate_a_room_with_future_assigned_reservations(): void
    {
        $this->book($this->room101);

        $this->postAsStaff("/rates/rooms/{$this->room101->id}/toggle")->assertSessionHas('error');

        $this->assertTrue((bool) Room::withoutGlobalScopes()->findOrFail($this->room101->id)->is_active);
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));
    }

    public function test_cannot_deactivate_a_room_whose_unit_is_sold_to_an_unassigned_booking(): void
    {
        $this->book(null); // holds the only Deluxe unit, no physical room assigned

        $this->postAsStaff("/rates/rooms/{$this->room101->id}/toggle")->assertSessionHas('error');

        $this->assertTrue((bool) Room::withoutGlobalScopes()->findOrFail($this->room101->id)->is_active);
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-15', 'total_rooms'));
    }

    // ---------------------------------------------------------------- reconcile / repair

    public function test_reconcile_detects_inventory_that_undercounts_real_bookings(): void
    {
        $this->book($this->room101);
        // Legacy drift: bookings exist but the counter says zero (old OTA ingest behaviour).
        DB::table('room_type_daily_inventory')->where('room_type_id', $this->deluxe->id)->update(['booked_count' => 0]);

        $this->artisan('kala:reconcile-inventory')->assertExitCode(1);
    }

    public function test_reconcile_passes_on_consistent_inventory(): void
    {
        $this->book($this->room101);

        $this->artisan('kala:reconcile-inventory')->assertExitCode(0);
    }

    public function test_repair_dry_run_reports_drift_without_writing(): void
    {
        $this->book($this->room101);
        DB::table('room_type_daily_inventory')->where('room_type_id', $this->deluxe->id)->update(['booked_count' => 0]);

        $this->artisan('kala:repair-inventory', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame(0, $this->inventoryValue($this->deluxe, '2026-12-15', 'booked_count'));
    }

    public function test_repair_fixes_counters_and_legacy_ota_reservation_room_status(): void
    {
        $reservation = $this->book($this->room101);
        $this->postAsStaff('/rates/rooms', ['room_type_id' => $this->deluxe->id, 'room_number' => '102']);
        $room102 = Room::withoutGlobalScopes()->where('room_number', '102')->firstOrFail();
        app(MaintenanceService::class)->createTicket($room102, [
            'title' => 'Broken AC',
            'blocks_room' => true,
            'ooo_start_date' => '2026-12-20',
            'ooo_end_date' => '2026-12-21',
        ]);

        // Simulate the legacy state left behind by the old raw-insert code paths.
        DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->update(['status' => 'confirmed']);
        DB::table('room_type_daily_inventory')->where('room_type_id', $this->deluxe->id)->update([
            'booked_count' => 0,
            'ooo_rooms' => 0,
            'total_rooms' => 1,
        ]);

        $this->artisan('kala:repair-inventory')->assertExitCode(0);

        $this->assertSame('active', DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->value('status'));
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-15', 'booked_count'));
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-16', 'booked_count'));
        $this->assertSame(0, $this->inventoryValue($this->deluxe, '2026-12-17', 'booked_count'));
        $this->assertSame(1, $this->inventoryValue($this->deluxe, '2026-12-20', 'ooo_rooms'));
        $this->assertSame(2, $this->inventoryValue($this->deluxe, '2026-12-20', 'total_rooms'));

        $this->artisan('kala:reconcile-inventory')->assertExitCode(0);
    }

    public function test_repair_maps_legacy_status_of_cancelled_reservations_to_cancelled(): void
    {
        $reservation = $this->book(null);
        DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'cancelled']);
        DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->update(['status' => 'confirmed']);

        $this->artisan('kala:repair-inventory')->assertExitCode(0);

        $this->assertSame('cancelled', DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->value('status'));
        $this->assertSame(0, $this->inventoryValue($this->deluxe, '2026-12-15', 'booked_count'));
    }

    public function test_inventory_reconciliation_is_scheduled_daily(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn ($event) => (string) ($event->command ?? $event->description ?? ''));

        $this->assertTrue(
            $commands->contains(fn (string $c) => str_contains($c, 'kala:reconcile-inventory')),
            'Expected kala:reconcile-inventory to be scheduled.'
        );
    }
}
