<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.6b: group bookings. A reservation carries a group name and can gain or release rooms
 * after it was made, with inventory, room blocks and locked prices kept consistent.
 */
class ReservationGroupBookingTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'group-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    private Room $room101;

    private Room $room102;

    private Room $suite201;

    private Room $suite202;

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Group Co', 'slug' => 'kala-group-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lovina',
            'code' => 'LOV' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->createType('DLX', 'Deluxe', 1_000_000);
        $this->suite = $this->createType('STE', 'Suite', 2_500_000);
        $this->room101 = $this->createRoom($this->deluxe, '101');
        $this->room102 = $this->createRoom($this->deluxe, '102');
        $this->suite201 = $this->createRoom($this->suite, '201');
        $this->suite202 = $this->createRoom($this->suite, '202');

        $this->asTenant(function (): void {
            $horizon = app(InventoryHorizonService::class);
            $horizon->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2);
            $horizon->generateHorizonForRoomType($this->suite, CarbonImmutable::parse('2026-12-01'), 2);
        });

        $this->frontDesk = $this->makeUser('front_desk');
    }

    private function createType(string $code, string $name, int $rate): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => $name,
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

    private function makeUser(string $role): User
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

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param  list<Room|null>  $rooms  null = unassigned deluxe */
    private function book(array $rooms, string $checkIn = '2026-12-12', string $checkOut = '2026-12-14'): Reservation
    {
        return $this->asTenant(function () use ($rooms, $checkIn, $checkOut): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => Str::random(5)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                array_map(fn (?Room $room): array => $room
                    ? ['room_type_id' => $room->room_type_id, 'room_id' => $room->id]
                    : ['room_type_id' => $this->deluxe->id], $rooms),
            );
        });
    }

    private function submit(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** @return array<string, int> */
    private function booked(RoomType $type): array
    {
        return RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $type->id)
            ->whereBetween('stay_date', ['2026-12-12', '2026-12-13'])
            ->orderBy('stay_date')
            ->get()
            ->mapWithKeys(fn ($row): array => [CarbonImmutable::parse($row->stay_date)->toDateString() => (int) $row->booked_count])
            ->all();
    }

    private function activeRooms(Reservation $reservation)
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->where('status', 'active')->orderBy('id')->get();
    }

    private function lastAudit(Reservation $reservation, string $action): ?AuditLog
    {
        return AuditLog::withoutGlobalScopes()->where('action', $action)->where('auditable_id', $reservation->id)->latest('id')->first();
    }

    public function test_group_name_is_saved_and_listed(): void
    {
        $this->withoutVite();
        $reservation = $this->book([$this->room101, $this->room102]);

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/details", [
            'adults' => 4,
            'children' => 0,
            'source' => 'direct',
            'group_name' => 'Sanjaya Wedding',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Sanjaya Wedding', $reservation->fresh()->group_name);

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/reservations')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservations.0.group_name', 'Sanjaya Wedding')
                ->where('reservations.0.rooms_count', 2));
    }

    public function test_adding_an_assigned_room_books_inventory_blocks_and_prices(): void
    {
        $reservation = $this->book([$this->room101]);

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->suite->id,
            'room_id' => $this->suite201->id,
        ])->assertSessionHasNoErrors();

        $rooms = $this->activeRooms($reservation);
        $this->assertCount(2, $rooms);
        $added = $rooms->last();
        $this->assertSame($this->suite201->id, (int) $added->room_id);
        $this->assertSame('2026-12-12', $added->check_in_date->toDateString());
        $this->assertSame('2026-12-14', $added->check_out_date->toDateString());

        $this->assertSame(['2026-12-12' => 1, '2026-12-13' => 1], $this->booked($this->suite));
        $this->assertSame(2, RoomNight::withoutGlobalScopes()->where('reservation_room_id', $added->id)->count());
        $this->assertSame(5_000_000, (int) ReservationRoomRate::withoutGlobalScopes()->where('reservation_room_id', $added->id)->sum('rate_minor'));
        $this->assertSame(2_000_000 + 5_000_000, (int) $reservation->fresh()->estimated_total_minor);

        $log = $this->lastAudit($reservation, 'reservation.room_added');
        $this->assertSame('201', $log->metadata['room_number']);
        $this->assertSame('Suite', $log->metadata['room_type']);
    }

    public function test_manager_can_add_a_room_at_a_group_price(): void
    {
        $reservation = $this->book([$this->room101]);

        $this->submit($this->makeUser('manager'), "/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->deluxe->id,
            'rate_minor' => 850_000,
        ])->assertSessionHasNoErrors();

        $added = $this->activeRooms($reservation)->last();
        $this->assertNull($added->room_id);
        $this->assertSame([850_000, 850_000], ReservationRoomRate::withoutGlobalScopes()
            ->where('reservation_room_id', $added->id)->orderBy('stay_date')->pluck('rate_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['2026-12-12' => 2, '2026-12-13' => 2], $this->booked($this->deluxe));
        $this->assertSame(850_000, $this->lastAudit($reservation, 'reservation.room_added')->metadata['rate_minor']);
    }

    public function test_front_desk_cannot_set_a_custom_price(): void
    {
        $reservation = $this->book([$this->room101]);

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->deluxe->id,
            'rate_minor' => 100_000,
        ])->assertSessionHasErrors('rate_minor');

        $this->assertCount(1, $this->activeRooms($reservation));
    }

    public function test_adding_a_sold_out_room_type_changes_nothing(): void
    {
        $reservation = $this->book([$this->room101]);
        $this->book([$this->suite201, $this->suite202]); // both suites are taken

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->suite->id,
        ])->assertSessionHasErrors('rooms');

        $this->assertCount(1, $this->activeRooms($reservation));
        $this->assertSame(['2026-12-12' => 2, '2026-12-13' => 2], $this->booked($this->suite));
        $this->assertSame(2_000_000, (int) $reservation->fresh()->estimated_total_minor);
    }

    public function test_adding_a_room_that_is_already_taken_changes_nothing(): void
    {
        $reservation = $this->book([$this->room101]);
        // One suite is still free each night, but suite 201 itself is taken on the 13th.
        $this->book([$this->suite201], '2026-12-13', '2026-12-14');

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->suite->id,
            'room_id' => $this->suite201->id,
        ])->assertSessionHasErrors('rooms');

        $this->assertCount(1, $this->activeRooms($reservation));
        $this->assertSame(['2026-12-12' => 0, '2026-12-13' => 1], $this->booked($this->suite));
    }

    public function test_releasing_one_room_frees_its_inventory_and_reduces_the_total(): void
    {
        $reservation = $this->book([$this->room101, $this->room102]);
        $second = $this->activeRooms($reservation)->last();

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms/{$second->id}/release", [
            'reason' => 'Group shrank',
        ])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertCount(1, $this->activeRooms($reservation));
        $this->assertSame(['2026-12-12' => 1, '2026-12-13' => 1], $this->booked($this->deluxe));
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->where('reservation_room_id', $second->id)->count());
        $this->assertSame(2_000_000, (int) $reservation->fresh()->estimated_total_minor);
        $this->assertSame('confirmed', $reservation->fresh()->status);
        $this->assertSame('Group shrank', $this->lastAudit($reservation, 'reservation.room_released')->metadata['reason']);
    }

    public function test_the_last_room_cannot_be_released(): void
    {
        $reservation = $this->book([$this->room101]);
        $only = $this->activeRooms($reservation)->first();

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms/{$only->id}/release", ['reason' => 'x'])
            ->assertSessionHasErrors('rooms');

        $this->assertSame('active', $only->fresh()->status);
    }

    public function test_closed_reservations_cannot_gain_or_release_rooms(): void
    {
        $reservation = $this->book([$this->room101, $this->room102]);
        $reservation->forceFill(['status' => 'checked_out'])->save();
        $second = $this->activeRooms($reservation)->last();

        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms", ['room_type_id' => $this->suite->id])
            ->assertSessionHasErrors('rooms');
        $this->submit($this->frontDesk, "/reservations/{$reservation->id}/rooms/{$second->id}/release", ['reason' => 'x'])
            ->assertSessionHasErrors('rooms');

        $this->assertCount(2, $this->activeRooms($reservation));
    }

    public function test_detail_page_offers_room_types_available_for_the_whole_stay(): void
    {
        $this->withoutVite();
        $reservation = $this->book([$this->room101]);
        $this->book([$this->suite201, $this->suite202]);

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.can_add_rooms', true)
                ->where('actions.can_set_room_rate', false)
                ->where('add_room_options.0.room_type', 'Deluxe')
                ->where('add_room_options.0.available', 1)
                ->where('add_room_options.0.free_rooms.0.room_number', '102')
                ->where('add_room_options.1.room_type', 'Suite')
                ->where('add_room_options.1.available', 0));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $reservation = $this->book([$this->room101]);
        $this->book([$this->suite201, $this->suite202]); // both suites are taken
        $only = $this->activeRooms($reservation)->first();

        $post = fn (string $locale, string $uri, array $payload = []) => $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post('en', "/reservations/{$reservation->id}/rooms/{$only->id}/release", ['reason' => 'x'])
            ->assertSessionHasErrors(['rooms' => 'The last room of a reservation cannot be released. Cancel the reservation instead.']);
        $post('id', "/reservations/{$reservation->id}/rooms/{$only->id}/release", ['reason' => 'x'])
            ->assertSessionHasErrors(['rooms' => 'Kamar terakhir di reservasi tidak bisa dilepas. Batalkan reservasinya saja.']);
        $post('id', "/reservations/{$reservation->id}/rooms", ['room_type_id' => $this->suite->id])
            ->assertSessionHasErrors(['rooms' => 'Tidak ada kamar kosong untuk tipe ini pada 2026-12-12.']);

        $post('en', "/reservations/{$reservation->id}/rooms", ['room_type_id' => $this->deluxe->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Deluxe room added to reservation {$reservation->confirmation_code}.");
    }
}
