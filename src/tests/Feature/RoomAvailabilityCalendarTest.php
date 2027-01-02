<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Allotment;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The room calendar repeated the tape chart in a poorer form: a room-by-date grid that could not
 * move off the next fourteen days and did not link anywhere. It now answers a different
 * question, how many rooms of each type are still for sale each night, read from the same
 * daily inventory and allotment holds the rate calendar and the booking engine sell from.
 */
class RoomAvailabilityCalendarTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $standard;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Availability Co', 'slug' => 'kala-avail-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'AV' . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->type($this->property, 'DLX', 'Deluxe', ['101', '102', '103']);
        $this->standard = $this->type($this->property, 'STD', 'Standard', ['201', '202']);

        $this->inventory($this->deluxe, '2026-12-10', 3, 1, 1);
        $this->inventory($this->deluxe, '2026-12-11', 3, 0, 3);
        $this->inventory($this->standard, '2026-12-10', 2, 0, 0);

        $this->manager = new User;
        $this->manager->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Manager',
            'email' => 'manager.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->manager, 'owner');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function type(Property $property, string $code, string $name, array $rooms): RoomType
    {
        $type = RoomType::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => $code,
            'name' => $name,
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        foreach ($rooms as $number) {
            Room::create(['tenant_id' => $property->tenant_id, 'property_id' => $property->id, 'room_type_id' => $type->id, 'room_number' => $number]);
        }

        return $type;
    }

    private function inventory(RoomType $type, string $date, int $total, int $ooo, int $booked): void
    {
        $this->asTenant(fn () => RoomTypeDailyInventory::create([
            'tenant_id' => $type->tenant_id,
            'property_id' => $type->property_id,
            'room_type_id' => $type->id,
            'stay_date' => $date,
            'total_rooms' => $total,
            'ooo_rooms' => $ooo,
            'booked_count' => $booked,
        ]));
    }

    private function calendar(string $query = '')
    {
        return $this->actingAs($this->manager)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/calendar' . $query);
    }

    public function test_each_type_shows_what_is_left_to_sell_each_night(): void
    {
        $this->calendar('?start=2026-12-10&days=7')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Calendar/Index')
                ->where('startDate', '2026-12-10')
                ->where('businessDate', '2026-12-10')
                ->where('span', 7)
                ->has('days', 7)
                ->where('days.0', ['date' => '2026-12-10', 'weekday' => 4])
                ->has('types', 2)
                ->where('types.0.code', 'DLX')
                ->where('types.0.rooms', 3)
                ->where('types.0.nights.0', ['date' => '2026-12-10', 'total' => 3, 'ooo' => 1, 'booked' => 1, 'held' => 0, 'free' => 1])
                ->where('types.0.nights.1.free', 0)
                // No inventory generated for that night yet: unknown, not sold out.
                ->where('types.0.nights.2', ['date' => '2026-12-12', 'total' => null, 'ooo' => null, 'booked' => null, 'held' => null, 'free' => null])
                ->where('types.1.code', 'STD')
                ->where('types.1.nights.0.free', 2)
                ->where('totals.0', ['date' => '2026-12-10', 'sellable' => 4, 'booked' => 1, 'free' => 3, 'occupancy' => 25, 'complete' => true])
                ->where('totals.1', ['date' => '2026-12-11', 'sellable' => 3, 'booked' => 3, 'free' => 0, 'occupancy' => 100, 'complete' => false])
                ->where('totals.2.complete', false));
    }

    public function test_rooms_held_by_an_allotment_are_not_counted_as_free(): void
    {
        $this->inventory($this->standard, '2026-12-12', 2, 0, 0);
        // Held until a day before the night, so still held on the business date.
        $this->asTenant(fn () => Allotment::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'WTB',
            'name' => 'Bali Wholesale',
            'room_type_id' => $this->standard->id,
            'start_date' => '2026-12-12',
            'end_date' => '2026-12-12',
            'rooms' => 1,
            'release_days' => 1,
            'is_active' => true,
        ]));

        $this->calendar('?start=2026-12-10&days=7')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('types.1.nights.0.held', 0)
                ->where('types.1.nights.2.held', 1)
                ->where('types.1.nights.2.free', 1)
                ->where('totals.2.free', 1));
    }

    public function test_the_range_starts_on_the_business_date_and_only_takes_known_spans(): void
    {
        $this->calendar()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('startDate', '2026-12-10')
            ->where('span', 14)
            ->has('days', 14));

        // A broken date or an odd span falls back to the defaults instead of failing.
        $this->calendar('?start=not-a-date&days=99')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('startDate', '2026-12-10')
            ->where('span', 14));

        $this->calendar('?start=2026-12-20&days=30')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('startDate', '2026-12-20')
            ->where('span', 30)
            ->has('days', 30));
    }

    public function test_the_tape_chart_counts_free_rooms_the_same_way_as_the_calendar(): void
    {
        $this->inventory($this->standard, '2026-12-12', 2, 0, 0);
        $this->asTenant(fn () => Allotment::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'WTB',
            'name' => 'Bali Wholesale',
            'room_type_id' => $this->standard->id,
            'start_date' => '2026-12-12',
            'end_date' => '2026-12-12',
            'rooms' => 1,
            'release_days' => 1,
            'is_active' => true,
        ]));

        $this->actingAs($this->manager)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/tape-chart?start_date=2026-12-10&days=14')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Operations/TapeChart')
                ->has('availability', 14)
                ->where('availability.0', ['date' => '2026-12-10', 'sellable' => 4, 'booked' => 1, 'free' => 3, 'occupancy' => 25, 'complete' => true])
                ->where('availability.1.free', 0)
                // The wholesaler's room is not free to sell on the tape chart either.
                ->where('availability.2.free', 1));
    }

    public function test_a_broken_tape_chart_date_falls_back_to_the_business_date(): void
    {
        $this->actingAs($this->manager)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/tape-chart?start_date=not-a-date')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('matrix.start_date', '2026-12-10')
                ->where('availability.0.date', '2026-12-10'));
    }

    public function test_another_propertys_room_types_are_not_listed(): void
    {
        $branch = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Branch',
            'code' => 'BR' . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->type($branch, 'VIL', 'Villa', ['901']);

        $this->calendar('?start=2026-12-10&days=7')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('types', 2)
            ->where('types.0.code', 'DLX')
            ->where('types.1.code', 'STD'));
    }
}
