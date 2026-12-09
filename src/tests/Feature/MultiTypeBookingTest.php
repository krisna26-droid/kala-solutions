<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.6d: the new-reservation form books several room types and quantities at once,
 * with group name, guest counts, source, notes and (for rate managers) a group price.
 */
class MultiTypeBookingTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'multi-type-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Multi Co', 'slug' => 'kala-multi-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Jimbaran',
            'code' => 'JMB' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->createType('DLX', 'Deluxe', 1_000_000, 2);
        $this->suite = $this->createType('STE', 'Suite', 2_500_000, 3);
        foreach (['101' => $this->deluxe, '102' => $this->deluxe, '103' => $this->deluxe, '201' => $this->suite] as $number => $type) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $type->id,
                'room_number' => (string) $number,
            ]);
        }

        app(TenantContext::class)->runAs($this->tenant, function (): void {
            $horizon = app(InventoryHorizonService::class);
            $horizon->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2);
            $horizon->generateHorizonForRoomType($this->suite, CarbonImmutable::parse('2026-12-01'), 2);
        });
    }

    private function createType(string $code, string $name, int $rate, int $occupancy): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => $name,
            'max_occupancy' => $occupancy,
            'base_rate_minor' => $rate,
        ]);
    }

    private function user(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($user, $role);

        return $user;
    }

    /** @param  array<string, mixed>  $overrides */
    private function book(array $overrides = [], string $role = 'front_desk')
    {
        $payload = array_merge([
            '_token' => self::TOKEN,
            'first_name' => 'Kadek',
            'last_name' => 'Pratama',
            'check_in_date' => '2026-12-12',
            'check_out_date' => '2026-12-14',
            'adults' => 4,
            'children' => 1,
            'source' => 'email',
            'group_name' => 'Bali Retreat 2026',
            'notes' => 'Late arrival',
            'lines' => [
                ['room_type_id' => $this->deluxe->id, 'quantity' => 2],
                ['room_type_id' => $this->suite->id, 'quantity' => 1, 'room_ids' => [$this->rooms['201']->id]],
            ],
        ], $overrides);

        return $this->actingAs($this->user($role))
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/reservations', $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function booked(RoomType $type, string $date = '2026-12-12'): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $type->id)
            ->where('stay_date', $date)
            ->value('booked_count');
    }

    private function onlyReservation(): Reservation
    {
        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->sole();
    }

    public function test_one_reservation_books_several_room_types_with_group_details(): void
    {
        $response = $this->book();

        $reservation = $this->onlyReservation();
        $response->assertSessionHasNoErrors()->assertRedirect("/reservations/{$reservation->id}");

        $rooms = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->get();
        $this->assertCount(3, $rooms);
        $this->assertSame(2, $rooms->where('room_type_id', $this->deluxe->id)->whereNull('room_id')->count());
        $this->assertSame($this->rooms['201']->id, (int) $rooms->firstWhere('room_type_id', $this->suite->id)->room_id);

        $this->assertSame(2, $this->booked($this->deluxe));
        $this->assertSame(1, $this->booked($this->suite));
        $this->assertSame(2 * 2 * 1_000_000 + 2 * 2_500_000, (int) $reservation->estimated_total_minor);

        $this->assertSame('Bali Retreat 2026', $reservation->group_name);
        $this->assertSame(4, (int) $reservation->adults);
        $this->assertSame(1, (int) $reservation->children);
        $this->assertSame('email', $reservation->source);
        $this->assertSame('Late arrival', $reservation->notes);
    }

    public function test_some_rooms_of_a_line_can_be_assigned_and_the_rest_left_open(): void
    {
        $this->book([
            'group_name' => null,
            'adults' => 2,
            'children' => 0,
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 2, 'room_ids' => [$this->rooms['103']->id]]],
        ])->assertSessionHasNoErrors();

        // Rooms are stored in lock order (unassigned first), so compare without relying on order.
        $rooms = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $this->onlyReservation()->id)->get();
        $this->assertCount(2, $rooms);
        $this->assertSame([$this->rooms['103']->id], $rooms->whereNotNull('room_id')->pluck('room_id')->map(fn ($id) => (int) $id)->values()->all());
        $this->assertSame(1, $rooms->whereNull('room_id')->count());
    }

    public function test_manager_sets_a_group_price_per_line(): void
    {
        $this->book([
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 2, 'rate_minor' => 800_000]],
            'adults' => 4,
            'children' => 0,
        ], 'manager')->assertSessionHasNoErrors();

        $reservation = $this->onlyReservation();
        $prices = ReservationRoomRate::withoutGlobalScopes()
            ->whereIn('reservation_room_id', ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id'))
            ->pluck('rate_minor')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $this->assertSame([800_000], $prices);
        $this->assertSame(4 * 800_000, (int) $reservation->estimated_total_minor);
    }

    public function test_front_desk_cannot_set_a_group_price_and_nothing_is_created(): void
    {
        $guests = Guest::withoutGlobalScopes()->count();

        $this->book([
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 1, 'rate_minor' => 100_000]],
            'adults' => 2,
            'children' => 0,
        ])->assertSessionHasErrors('rate_minor');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame($guests, Guest::withoutGlobalScopes()->count());
    }

    public function test_sold_out_request_creates_nothing_not_even_the_guest(): void
    {
        $guests = Guest::withoutGlobalScopes()->count();

        $this->book([
            'lines' => [['room_type_id' => $this->suite->id, 'quantity' => 2]],
            'adults' => 2,
            'children' => 0,
        ])->assertSessionHasErrors('booking');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame($guests, Guest::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->booked($this->suite));
    }

    public function test_guests_cannot_exceed_the_capacity_of_the_booked_rooms(): void
    {
        $this->book([
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 1]],
            'adults' => 3,
            'children' => 0,
        ])->assertSessionHasErrors('adults');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
    }

    public function test_assigned_rooms_must_belong_to_the_line_type_and_fit_its_quantity(): void
    {
        $this->book([
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 1, 'room_ids' => [$this->rooms['201']->id]]],
            'adults' => 2,
            'children' => 0,
        ])->assertSessionHasErrors('lines');

        $this->book([
            'lines' => [['room_type_id' => $this->deluxe->id, 'quantity' => 1, 'room_ids' => [$this->rooms['101']->id, $this->rooms['102']->id]]],
            'adults' => 2,
            'children' => 0,
        ])->assertSessionHasErrors('lines');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
    }
}
