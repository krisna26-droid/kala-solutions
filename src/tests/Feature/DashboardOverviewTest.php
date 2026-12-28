<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The dashboard answers "how full are we and what needs doing": occupancy from rooms sold (not
 * from how many bookings are in house), the next two weeks, what needs attention today, and for
 * finance the last closed day and the month, the same figures as the manager's report.
 */
class DashboardOverviewTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'front-desk-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Dash Co', 'slug' => 'kala-dash-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('UBD');
        $this->deluxe = $this->makeType($this->property);
        foreach (['101', '102', '103', '104', '105'] as $number) {
            $this->rooms[$number] = $this->makeRoom($this->property, $this->deluxe, $number);
        }
        $this->horizon($this->deluxe);

        $this->frontDesk = new User;
        $this->frontDesk->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->frontDesk, 'front_desk');
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => "Kala {$prefix}",
            'code' => $prefix . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function makeType(Property $property): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
    }

    private function makeRoom(Property $property, RoomType $type, string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $type->id,
            'room_number' => $number,
        ]);
    }

    private function horizon(RoomType $type): void
    {
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param  list<Room|null>  $rooms */
    private function book(array $rooms, string $checkIn, string $checkOut, string $status = 'confirmed', ?Property $property = null): Reservation
    {
        $property ??= $this->property;
        $reservation = $this->asTenant(function () use ($rooms, $checkIn, $checkOut, $property): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Nyoman', 'last_name' => Str::random(6)]);

            return app(ReservationBookingService::class)->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                array_map(fn (?Room $room): array => $room
                    ? ['room_type_id' => $room->room_type_id, 'room_id' => $room->id]
                    : ['room_type_id' => $this->deluxe->id], $rooms),
            );
        });

        if ($status !== 'confirmed') {
            $reservation->forceFill(['status' => $status])->save();
        }

        return $reservation->fresh();
    }

    private function submit(string $uri, ?Property $active = null)
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => ($active ?? $this->property)->id])
            ->post($uri, ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function worklist()
    {
        $this->withoutVite();

        return $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/front-desk')
            ->assertOk();
    }

    private function dashboard(User $as)
    {
        $this->withoutVite();

        return $this->actingAs($as)->withSession(['active_property_id' => $this->property->id])->get('/dashboard');
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id, 'name' => ucfirst($role), 'email' => $role . '.' . Str::random(6) . '@kala.test', 'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    public function test_occupancy_counts_rooms_sold_tonight_not_bookings_in_house(): void
    {
        // One group booking takes two of the five rooms tonight; nobody has checked in yet.
        $this->book([$this->rooms['101'], $this->rooms['102']], '2026-12-10', '2026-12-12');
        // A room taken out of use, the way the rates page does it: off the inventory too.
        $this->rooms['105']->forceFill(['is_active' => false, 'housekeeping_status' => 'dirty'])->save();
        $this->asTenant(fn () => app(InventoryHorizonService::class)->syncRoomCountDelta($this->deluxe, -1, CarbonImmutable::parse('2026-12-10')));

        $this->dashboard($this->frontDesk)->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            $this->assertSame(2, $props['tonight']['sold_rooms']);
            $this->assertSame(4, $props['tonight']['available_rooms']);
            $this->assertEqualsWithDelta(50.0, $props['tonight']['occupancy_pct'], 0.01);
            $this->assertEqualsWithDelta(50.0, $props['kpis']['occupancy_rate'], 0.01);
            $this->assertSame(4, $props['kpis']['total_rooms']);
            // The inactive room is not counted as dirty.
            $this->assertSame(0, $props['housekeeping']['dirty']);
        });
    }

    public function test_the_next_two_weeks_are_shown_night_by_night(): void
    {
        $this->book([$this->rooms['101']], '2026-12-11', '2026-12-13');

        $this->dashboard($this->frontDesk)->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $nights = collect($page->toArray()['props']['outlook']);
            $this->assertCount(14, $nights);
            $this->assertSame('2026-12-10', $nights[0]['date']);
            $this->assertSame(1, $nights->firstWhere('date', '2026-12-11')['sold_rooms']);
            $this->assertSame(1, $nights->firstWhere('date', '2026-12-11')['arrivals']);
            $this->assertSame(0, $nights->firstWhere('date', '2026-12-13')['sold_rooms']);
        });
    }

    public function test_what_needs_attention_is_counted(): void
    {
        $this->book([null], '2026-12-12', '2026-12-14');
        $this->book([$this->rooms['103']], '2026-12-07', '2026-12-09', 'checked_in');
        $this->rooms['104']->forceFill(['housekeeping_status' => 'dirty'])->save();
        MaintenanceTicket::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_id' => $this->rooms['102']->id,
            'title' => 'Lampu mati', 'priority' => 'low', 'status' => 'open',
        ]);

        $this->dashboard($this->frontDesk)->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $attention = $page->toArray()['props']['attention'];
            $this->assertSame(1, $attention['unassigned']);
            $this->assertSame(1, $attention['overdue_departures']);
            $this->assertSame(1, $attention['dirty_rooms']);
            $this->assertSame(1, $attention['open_tickets']);
        });
    }

    public function test_performance_is_for_finance_only(): void
    {
        $this->dashboard($this->frontDesk)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('performance', null));

        $this->dashboard($this->staff('owner'))->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $performance = $page->toArray()['props']['performance'];
            $this->assertSame('2026-12-09', $performance['date']);
            foreach (['last_day', 'mtd'] as $period) {
                foreach (['occupancy_pct', 'adr_minor', 'revpar_minor', 'room_net_minor'] as $key) {
                    $this->assertArrayHasKey($key, $performance[$period]);
                }
            }
            $this->assertCount(14, $performance['trend']);
            $this->assertSame('2026-12-09', end($performance['trend'])['date']);
        });
    }
}
