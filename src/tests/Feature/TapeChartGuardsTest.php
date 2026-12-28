<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\MaintenanceTicket;
use App\Models\PaymentTransaction;
use App\Models\ReservationRoom;
use App\Models\RoomNight;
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
 * The tape chart follows the same rules as the reservation page: a room is moved only while the
 * stay allows it, never into a room out of service, and the move is audited. Rooms not yet given a
 * room are shown so they can be placed. Quick bookings never start before the business date, and
 * the page sends staff only what their role may see.
 */
class TapeChartGuardsTest extends TestCase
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

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Tape Co', 'slug' => 'kala-tape-' . Str::random(4), 'status' => 'active']);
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

    private const MOVE_TOKEN = 'tape-guard-token';

    private function move(ReservationRoom $line, Room $target, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->frontDesk)
            ->withSession(['_token' => self::MOVE_TOKEN, 'active_property_id' => $this->property->id])
            ->post('/tape-chart/move', ['_token' => self::MOVE_TOKEN, 'reservation_room_id' => $line->id, 'target_room_id' => $target->id], ['X-CSRF-TOKEN' => self::MOVE_TOKEN]);
    }

    private function lineOf(Reservation $reservation): ReservationRoom
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    private function nightsIn(ReservationRoom $line, Room $room): int
    {
        return RoomNight::withoutGlobalScopes()->where('reservation_room_id', $line->id)->where('room_id', $room->id)->count();
    }

    private function chart(User $as)
    {
        $this->withoutVite();

        return $this->actingAs($as)->withSession(['active_property_id' => $this->property->id])->get('/tape-chart?start_date=2026-12-10');
    }

    public function test_a_closed_stay_or_a_guest_mid_stay_is_not_moved(): void
    {
        $left = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12', 'checked_out');
        $midStay = $this->book([$this->rooms['102']], '2026-12-08', '2026-12-12', 'checked_in');
        $arrivedToday = $this->book([$this->rooms['103']], '2026-12-10', '2026-12-12', 'checked_in');

        $this->move($this->lineOf($left), $this->rooms['104'])->assertSessionHas('error');
        $this->move($this->lineOf($midStay), $this->rooms['104'])->assertSessionHas('error');
        $this->assertSame(0, $this->nightsIn($this->lineOf($left), $this->rooms['104']));
        $this->assertSame(4, $this->nightsIn($this->lineOf($midStay), $this->rooms['102']));

        $this->move($this->lineOf($arrivedToday), $this->rooms['105'])->assertSessionHas('success');
        $this->assertSame(2, $this->nightsIn($this->lineOf($arrivedToday), $this->rooms['105']));
    }

    public function test_a_room_out_of_service_is_refused_and_a_move_is_audited(): void
    {
        $stay = $this->book([$this->rooms['101']], '2026-12-11', '2026-12-13');
        MaintenanceTicket::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_id' => $this->rooms['104']->id,
            'title' => 'AC rusak', 'priority' => 'high', 'status' => 'open', 'out_of_service' => true,
        ]);

        $this->move($this->lineOf($stay), $this->rooms['104'])->assertSessionHas('error');
        $this->assertSame(2, $this->nightsIn($this->lineOf($stay), $this->rooms['101']));

        $this->move($this->lineOf($stay), $this->rooms['102'])->assertSessionHas('success');
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'reservation.room_moved')->where('auditable_id', $stay->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame('102', $audit->metadata['to']['room_number']);
        $this->assertSame('tape_chart', $audit->metadata['via']);
    }

    public function test_rooms_still_to_be_placed_are_listed_and_can_be_placed(): void
    {
        $open = $this->book([null], '2026-12-11', '2026-12-13');

        $this->chart($this->frontDesk)->assertOk()->assertInertia(function (AssertableInertia $page) use ($open): void {
            $unassigned = collect($page->toArray()['props']['matrix']['unassigned']);
            $this->assertCount(1, $unassigned);
            $this->assertSame($this->lineOf($open)->id, $unassigned[0]['reservation_room_id']);
            $this->assertSame('Deluxe', $unassigned[0]['room_type_name']);
            $this->assertSame('2026-12-11', $unassigned[0]['check_in_date']);
        });

        $this->move($this->lineOf($open), $this->rooms['103'])->assertSessionHas('success');
        $this->assertSame(2, $this->nightsIn($this->lineOf($open), $this->rooms['103']));
    }

    public function test_quick_booking_never_starts_before_the_business_date(): void
    {
        $before = Guest::withoutGlobalScopes()->count();

        $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::MOVE_TOKEN, 'active_property_id' => $this->property->id])
            ->post('/tape-chart/quick-book', [
                '_token' => self::MOVE_TOKEN, 'first_name' => 'Made', 'last_name' => 'Lalu', 'room_id' => $this->rooms['105']->id,
                'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-11',
            ], ['X-CSRF-TOKEN' => self::MOVE_TOKEN])
            ->assertSessionHasErrors('check_in_date');

        $this->assertSame($before, Guest::withoutGlobalScopes()->count());
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->where('room_id', $this->rooms['105']->id)->count());
    }

    public function test_the_page_sends_only_what_the_role_may_see(): void
    {
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit',
            'external_reference' => 'TC-LINK-1', 'amount_minor' => 500_000, 'currency' => 'IDR', 'status' => 'pending',
            'purpose' => 'deposit', 'checkout_url' => 'https://checkout.example/secret', 'metadata' => ['email' => 'guest@example.com'],
        ]);
        $this->rooms['105']->forceFill(['is_active' => false])->save();

        $this->chart($this->frontDesk)->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            $this->assertSame([], $props['recentPayments']);
            $this->assertArrayNotHasKey('translations', $props);
            $this->assertNotContains('105', collect($props['matrix']['rooms'])->pluck('room_number')->all());
        });

        $finance = new User;
        $finance->forceFill([
            'tenant_id' => $this->tenant->id, 'name' => 'Finance', 'email' => 'fin.' . Str::random(6) . '@kala.test', 'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($finance, 'finance');
        $this->grantRole($finance, 'front_desk');

        $this->chart($finance)->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $payments = $page->toArray()['props']['recentPayments'];
            $this->assertCount(1, $payments);
            $this->assertSame(['id', 'provider', 'status', 'purpose', 'amount_minor', 'currency', 'created_at'], array_keys($payments[0]));
        });
    }
}
