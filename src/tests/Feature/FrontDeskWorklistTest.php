<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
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
 * C2.1: the front desk's day. Arrivals, departures and in-house guests for the business date,
 * with readiness and balances, and check-in / check-out that respect dates, the active
 * property and every folio of the stay.
 */
class FrontDeskWorklistTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Desk Co', 'slug' => 'kala-desk-' . Str::random(4), 'status' => 'active']);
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

    public function test_worklist_shows_todays_arrivals_departures_and_in_house_guests(): void
    {
        $arrival = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12');
        $departure = $this->book([$this->rooms['102']], '2026-12-08', '2026-12-10', 'checked_in');
        $stayover = $this->book([$this->rooms['103']], '2026-12-09', '2026-12-12', 'checked_in');
        $this->book([$this->rooms['104']], '2026-12-11', '2026-12-13'); // tomorrow
        $this->book([$this->rooms['105']], '2026-12-10', '2026-12-11', 'cancelled');

        $branch = $this->makeProperty('SNR');
        $branchType = $this->makeType($branch);
        $branchRoom = $this->makeRoom($branch, $branchType, '901');
        $this->horizon($branchType);
        $this->book([$branchRoom], '2026-12-10', '2026-12-11', 'confirmed', $branch);

        $this->worklist()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('FrontDesk/Index')
            ->where('business_date', '2026-12-10')
            ->where('counts.arrivals', 1)
            ->where('counts.departures', 1)
            ->where('counts.in_house', 2)
            ->where('arrivals.0.id', $arrival->id)
            ->where('arrivals.0.confirmation_code', $arrival->confirmation_code)
            ->where('arrivals.0.rooms.0.room_number', '101')
            ->where('departures.0.id', $departure->id)
            ->where('in_house', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$departure->id, $stayover->id])->sort()->values()->all()));
    }

    public function test_arrival_readiness_explains_what_blocks_check_in(): void
    {
        $ready = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12');
        $dirty = $this->book([$this->rooms['102']], '2026-12-10', '2026-12-12');
        $this->rooms['102']->forceFill(['housekeeping_status' => 'dirty'])->save();
        $unassigned = $this->book([null], '2026-12-10', '2026-12-12');

        $this->worklist()->assertInertia(function (AssertableInertia $page) use ($ready, $dirty, $unassigned): void {
            $rows = collect($page->toArray()['props']['arrivals'])->keyBy('id');
            $this->assertTrue($rows[$ready->id]['ready']);
            $this->assertFalse($rows[$dirty->id]['ready']);
            $this->assertSame('room_not_clean', $rows[$dirty->id]['blocker']);
            $this->assertFalse($rows[$unassigned->id]['ready']);
            $this->assertSame('unassigned', $rows[$unassigned->id]['blocker']);
        });
    }

    public function test_guests_cannot_check_in_before_their_arrival_date(): void
    {
        $tomorrow = $this->book([$this->rooms['101']], '2026-12-11', '2026-12-13');

        $this->submit("/reservations/{$tomorrow->id}/check-in")->assertSessionHasErrors('status');

        $this->assertSame('confirmed', $tomorrow->fresh()->status);
    }

    public function test_check_in_and_check_out_are_limited_to_the_active_property(): void
    {
        $arrival = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12');
        $inHouse = $this->book([$this->rooms['102']], '2026-12-09', '2026-12-10', 'checked_in');
        $branch = $this->makeProperty('SNR');

        $this->submit("/reservations/{$arrival->id}/check-in", $branch)->assertNotFound();
        $this->submit("/reservations/{$inHouse->id}/check-out", $branch)->assertNotFound();

        $this->assertSame('confirmed', $arrival->fresh()->status);
        $this->assertSame('checked_in', $inHouse->fresh()->status);
    }

    public function test_check_in_on_the_arrival_day_succeeds(): void
    {
        $arrival = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12');

        $this->submit("/reservations/{$arrival->id}/check-in")->assertSessionHasNoErrors();

        $this->assertSame('checked_in', $arrival->fresh()->status);
    }

    public function test_check_out_needs_every_folio_settled_and_closes_them_all(): void
    {
        $group = $this->book([$this->rooms['101'], $this->rooms['102']], '2026-12-09', '2026-12-10', 'checked_in');

        $roomFolio = $this->asTenant(function () use ($group): Folio {
            $folios = app(FolioService::class);
            $folios->getOrCreatePrimaryFolio($group);
            $roomFolio = $folios->createRoomFolios($group)[0];
            $folios->postAddonCharge($roomFolio, 'Minibar', 150_000, '2026-12-10', false);

            return $roomFolio;
        });

        $this->submit("/reservations/{$group->id}/check-out")->assertSessionHasErrors('status');
        $this->assertSame('checked_in', $group->fresh()->status);

        $this->asTenant(fn () => app(FolioService::class)->recordPayment($roomFolio->fresh(), 'edc', 150_000, '2026-12-10'));

        $this->submit("/reservations/{$group->id}/check-out")->assertSessionHasNoErrors();

        $this->assertSame('checked_out', $group->fresh()->status);
        $this->assertSame(
            ['closed'],
            Folio::withoutGlobalScopes()->where('reservation_id', $group->id)->pluck('status')->unique()->values()->all(),
        );
    }

    public function test_dashboard_lists_arrivals_by_confirmation_code_with_full_counts(): void
    {
        $this->withoutVite();
        $codes = [];
        foreach (['101', '102', '103', '104', '105'] as $number) {
            $codes[] = $this->book([$this->rooms[$number]], '2026-12-10', '2026-12-11')->confirmation_code;
        }

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('kpis.arrivals_today', 5)
                ->where('arrivals.0.code', $codes[0]));
    }
}
