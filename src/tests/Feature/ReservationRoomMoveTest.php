<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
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
 * C1.2b: move a booked room from the reservation page, within or across room types,
 * keeping the agreed price (upgrade) or repricing to the new room type.
 */
class ReservationRoomMoveTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    private Room $room101;

    private Room $room102;

    private Room $suite201;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Move Group', 'slug' => 'kala-move-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Jimbaran',
            'code' => 'JIM-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->createType('DLX', 'Deluxe', 1_000_000);
        $this->suite = $this->createType('STE', 'Ocean Suite', 2_500_000);
        $this->room101 = $this->createRoom($this->deluxe, '101');
        $this->room102 = $this->createRoom($this->deluxe, '102');
        $this->suite201 = $this->createRoom($this->suite, '201');

        $this->asTenant(function (): void {
            $horizon = app(InventoryHorizonService::class);
            $horizon->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2);
            $horizon->generateHorizonForRoomType($this->suite, CarbonImmutable::parse('2026-12-01'), 2);
        });

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->staff, 'front_desk');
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

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(string $checkIn, string $checkOut, Room $room): Reservation
    {
        return $this->asTenant(function () use ($checkIn, $checkOut, $room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Gede', 'last_name' => Str::random(5)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
            );
        });
    }

    private function roomStay(Reservation $reservation): ReservationRoom
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    private function move(Reservation $reservation, ReservationRoom $roomStay, Room $target, string $ratePolicy = 'keep')
    {
        return $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/rooms/{$roomStay->id}/move", [
                '_token' => self::TOKEN,
                'target_room_id' => $target->id,
                'rate_policy' => $ratePolicy,
            ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function booked(RoomType $type, string $date): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $type->id)
            ->where('stay_date', $date)
            ->value('booked_count');
    }

    /** @return list<int> */
    private function blockedRoomIds(ReservationRoom $roomStay): array
    {
        return RoomNight::withoutGlobalScopes()
            ->where('reservation_room_id', $roomStay->id)
            ->pluck('room_id')
            ->unique()
            ->values()
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function test_moving_to_a_free_room_of_the_same_type_keeps_the_price_and_is_audited(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $stay = $this->roomStay($reservation);

        $this->move($reservation, $stay, $this->room102)->assertSessionHasNoErrors();

        $stay->refresh();
        $this->assertSame($this->room102->id, (int) $stay->room_id);
        $this->assertSame([$this->room102->id], $this->blockedRoomIds($stay));
        $this->assertSame(2_000_000, (int) $reservation->fresh()->estimated_total_minor);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'reservation.room_moved')->where('auditable_id', $reservation->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('101', $log->metadata['from']['room_number']);
        $this->assertSame('102', $log->metadata['to']['room_number']);
        $this->assertSame('keep', $log->metadata['rate_policy']);
    }

    public function test_upgrade_to_another_room_type_moves_inventory_and_keeps_the_agreed_price(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);

        $this->move($reservation, $this->roomStay($reservation), $this->suite201, 'keep')->assertSessionHasNoErrors();

        $stay = $this->roomStay($reservation);
        $this->assertSame($this->suite->id, (int) $stay->room_type_id);
        $this->assertSame(0, $this->booked($this->deluxe, '2026-12-12'));
        $this->assertSame(1, $this->booked($this->suite, '2026-12-12'));
        $this->assertSame(2_000_000, (int) $reservation->fresh()->estimated_total_minor);
    }

    public function test_paid_move_to_another_room_type_reprices_from_its_daily_rates(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);

        $this->move($reservation, $this->roomStay($reservation), $this->suite201, 'reprice')->assertSessionHasNoErrors();

        $this->assertSame(5_000_000, (int) $reservation->fresh()->estimated_total_minor);
        $log = AuditLog::withoutGlobalScopes()->where('action', 'reservation.room_moved')->where('auditable_id', $reservation->id)->first();
        // MySQL JSON columns do not keep key order, so compare values, not array order.
        $this->assertSame(2_000_000, $log->metadata['estimated_total_minor']['from']);
        $this->assertSame(5_000_000, $log->metadata['estimated_total_minor']['to']);
    }

    public function test_occupied_target_room_is_rejected_without_changes(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-13', '2026-12-15', $this->room102);
        $stay = $this->roomStay($reservation);

        $this->move($reservation, $stay, $this->room102)->assertSessionHasErrors('room');

        $this->assertSame($this->room101->id, (int) $stay->fresh()->room_id);
        $this->assertSame([$this->room101->id], $this->blockedRoomIds($stay));
    }

    public function test_room_of_another_reservation_cannot_be_moved_through_this_one(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $other = $this->book('2026-12-20', '2026-12-22', $this->room102);

        $this->move($reservation, $this->roomStay($other), $this->suite201)->assertNotFound();

        $this->assertSame($this->room102->id, (int) $this->roomStay($other)->room_id);
    }

    public function test_in_house_guest_can_change_room_only_on_the_arrival_day(): void
    {
        $arrivingToday = $this->book('2026-12-10', '2026-12-12', $this->room101);
        $arrivingToday->forceFill(['status' => 'checked_in'])->save();
        $this->move($arrivingToday, $this->roomStay($arrivingToday), $this->room102)->assertSessionHasNoErrors();
        $this->assertSame($this->room102->id, (int) $this->roomStay($arrivingToday)->room_id);

        $midStay = $this->book('2026-12-08', '2026-12-13', $this->suite201);
        $midStay->forceFill(['status' => 'checked_in'])->save();
        $this->move($midStay, $this->roomStay($midStay), $this->room101)->assertSessionHasErrors('room');
        $this->assertSame($this->suite201->id, (int) $this->roomStay($midStay)->room_id);
    }

    public function test_closed_reservations_cannot_move_rooms(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $reservation->forceFill(['status' => 'cancelled'])->save();

        $this->move($reservation, $this->roomStay($reservation), $this->room102)->assertSessionHasErrors('room');
    }

    public function test_rate_policy_must_be_keep_or_reprice(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);

        $this->move($reservation, $this->roomStay($reservation), $this->room102, 'free')->assertSessionHasErrors('rate_policy');
    }

    public function test_detail_page_lists_only_rooms_free_for_the_whole_stay(): void
    {
        $this->withoutVite();
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-13', '2026-12-14', $this->room102); // 102 busy on one of the nights

        $this->actingAs($this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.can_move_rooms', true)
                ->has('rooms.0.move_candidates', 1)
                ->where('rooms.0.move_candidates.0.id', $this->suite201->id)
                ->where('rooms.0.move_candidates.0.room_number', '201')
                ->where('rooms.0.move_candidates.0.room_type', 'Ocean Suite')
                ->where('rooms.0.move_candidates.0.same_type', false));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-13', '2026-12-15', $this->room102);
        $stay = $this->roomStay($reservation);

        $move = fn (Room $target, string $locale) => $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post("/reservations/{$reservation->id}/rooms/{$stay->id}/move", [
                '_token' => self::TOKEN, 'target_room_id' => $target->id, 'rate_policy' => 'keep',
            ], ['X-CSRF-TOKEN' => self::TOKEN]);

        $move($this->room102, 'en')
            ->assertSessionHasErrors(['room' => 'Room 102 is already occupied or out of order on one or more nights of this stay.']);
        $move($this->room102, 'id')
            ->assertSessionHasErrors(['room' => 'Kamar 102 sudah terisi atau sedang out of order pada salah satu malam menginap ini.']);

        $move($this->suite201, 'en')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Reservation {$reservation->confirmation_code} moved to room 201.");
    }
}
