<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BookingConflictException;
use App\Models\AuditLog;
use App\Models\DailyRate;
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
 * C1.2a: change the dates of a stay. Inventory, room blocks and the price must follow the
 * new nights exactly, and a change that cannot be honoured must leave nothing half-done.
 */
class ReservationDateChangeTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private Room $room101;

    private Room $room102;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Dates Group', 'slug' => 'kala-dates-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'ULU-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->room101 = $this->createRoom('101');
        $this->room102 = $this->createRoom('102');

        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        // Saturday night is priced higher.
        DailyRate::withoutGlobalScopes()
            ->where('property_id', $this->property->id)
            ->where('room_type_id', $this->deluxe->id)
            ->where('stay_date', '2026-12-20')
            ->update(['rate_minor' => 2_000_000]);

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->staff, 'front_desk');
    }

    private function createRoom(string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => $number,
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(string $checkIn, string $checkOut, ?Room $room): Reservation
    {
        return $this->asTenant(function () use ($checkIn, $checkOut, $room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ni', 'last_name' => 'Luh ' . Str::random(4)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $this->deluxe->id, 'room_id' => $room?->id]],
            );
        });
    }

    private function changeDates(Reservation $reservation, string $checkIn, string $checkOut): Reservation
    {
        return $this->asTenant(fn () => app(ReservationBookingService::class)->changeDates(
            $reservation->fresh(),
            CarbonImmutable::parse($checkIn),
            CarbonImmutable::parse($checkOut),
        ));
    }

    /** @return array<string, int> */
    private function bookedCounts(string $from, string $to): array
    {
        return RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->deluxe->id)
            ->whereBetween('stay_date', [$from, $to])
            ->orderBy('stay_date')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->stay_date->toDateString() => (int) $row->booked_count])
            ->all();
    }

    /** @return list<string> */
    private function blockedNights(Reservation $reservation): array
    {
        $roomIds = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return RoomNight::withoutGlobalScopes()
            ->whereIn('reservation_room_id', $roomIds)
            ->orderBy('stay_date')
            ->get()
            ->map(fn ($night) => CarbonImmutable::parse($night->stay_date)->toDateString())
            ->all();
    }

    private function postDates(Reservation $reservation, array $payload)
    {
        return $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/dates", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_shifting_a_stay_moves_inventory_and_room_blocks_and_reprices_it(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->assertSame(2_000_000, (int) $reservation->estimated_total_minor);

        $changed = $this->changeDates($reservation, '2026-12-19', '2026-12-21');

        $this->assertSame('2026-12-19', $changed->check_in_date->toDateString());
        $this->assertSame('2026-12-21', $changed->check_out_date->toDateString());
        $this->assertSame(1_000_000 + 2_000_000, (int) $changed->estimated_total_minor);

        $roomStay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->first();
        $this->assertSame('2026-12-19', $roomStay->check_in_date->toDateString());
        $this->assertSame('2026-12-21', $roomStay->check_out_date->toDateString());

        $this->assertSame(['2026-12-19', '2026-12-20'], $this->blockedNights($reservation));

        $counts = $this->bookedCounts('2026-12-12', '2026-12-21');
        $this->assertSame(0, $counts['2026-12-12']);
        $this->assertSame(0, $counts['2026-12-13']);
        $this->assertSame(1, $counts['2026-12-19']);
        $this->assertSame(1, $counts['2026-12-20']);
    }

    public function test_shortening_a_stay_releases_the_dropped_nights(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-15', null);

        $changed = $this->changeDates($reservation, '2026-12-12', '2026-12-13');

        $this->assertSame(1_000_000, (int) $changed->estimated_total_minor);
        $counts = $this->bookedCounts('2026-12-12', '2026-12-14');
        $this->assertSame(['2026-12-12' => 1, '2026-12-13' => 0, '2026-12-14' => 0], $counts);
    }

    public function test_extending_into_a_sold_out_night_changes_nothing(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-14', '2026-12-15', $this->room102);
        $this->book('2026-12-14', '2026-12-15', null); // 2 of 2 deluxe rooms sold on the 14th

        try {
            $this->changeDates($reservation, '2026-12-12', '2026-12-15');
            $this->fail('Extending into a sold-out night must be rejected.');
        } catch (BookingConflictException) {
        }

        $fresh = $reservation->fresh();
        $this->assertSame('2026-12-14', $fresh->check_out_date->toDateString());
        $this->assertSame(2_000_000, (int) $fresh->estimated_total_minor);
        $this->assertSame(['2026-12-12', '2026-12-13'], $this->blockedNights($reservation));
        $this->assertSame(['2026-12-12' => 1, '2026-12-13' => 1, '2026-12-14' => 2], $this->bookedCounts('2026-12-12', '2026-12-14'));
    }

    public function test_moving_onto_nights_where_the_assigned_room_is_taken_changes_nothing(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-19', '2026-12-20', $this->room101);

        try {
            $this->changeDates($reservation, '2026-12-19', '2026-12-21');
            $this->fail('The assigned room is already blocked on the 19th.');
        } catch (BookingConflictException) {
        }

        $this->assertSame('2026-12-12', $reservation->fresh()->check_in_date->toDateString());
        $this->assertSame(['2026-12-12', '2026-12-13'], $this->blockedNights($reservation));
        $this->assertSame(['2026-12-12' => 1, '2026-12-13' => 1], $this->bookedCounts('2026-12-12', '2026-12-13'));
        $this->assertSame(1, $this->bookedCounts('2026-12-19', '2026-12-19')['2026-12-19']);
    }

    public function test_staff_can_change_dates_and_the_change_is_audited(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);

        $this->postDates($reservation, ['check_in_date' => '2026-12-13', 'check_out_date' => '2026-12-16'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-13', $reservation->fresh()->check_in_date->toDateString());

        $log = AuditLog::withoutGlobalScopes()
            ->where('action', 'reservation.dates_changed')
            ->where('auditable_id', $reservation->id)
            ->first();
        $this->assertNotNull($log);
        $this->assertSame($this->staff->id, $log->actor_id);
        $this->assertSame(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-14'], $log->metadata['from']);
        $this->assertSame(['check_in_date' => '2026-12-13', 'check_out_date' => '2026-12-16'], $log->metadata['to']);
    }

    public function test_conflicts_come_back_as_a_form_error(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-19', '2026-12-20', $this->room101);

        $this->postDates($reservation, ['check_in_date' => '2026-12-19', 'check_out_date' => '2026-12-21'])
            ->assertSessionHasErrors('dates');
    }

    public function test_arrival_cannot_move_before_the_business_date(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', null);

        $this->postDates($reservation, ['check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-14'])
            ->assertSessionHasErrors('dates');

        $this->assertSame('2026-12-12', $reservation->fresh()->check_in_date->toDateString());
    }

    public function test_in_house_guest_can_only_change_the_departure(): void
    {
        $reservation = $this->book('2026-12-10', '2026-12-12', $this->room101);
        $reservation->forceFill(['status' => 'checked_in'])->save();

        $this->postDates($reservation, ['check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12'])
            ->assertSessionHasErrors('dates');

        $this->postDates($reservation, ['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-13', $reservation->fresh()->check_out_date->toDateString());
    }

    public function test_closed_reservations_cannot_change_dates(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', null);
        $reservation->forceFill(['status' => 'cancelled'])->save();

        $this->postDates($reservation, ['check_in_date' => '2026-12-13', 'check_out_date' => '2026-12-15'])
            ->assertSessionHasErrors('dates');
    }

    public function test_check_out_must_be_after_check_in(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', null);

        $this->postDates($reservation, ['check_in_date' => '2026-12-14', 'check_out_date' => '2026-12-14'])
            ->assertSessionHasErrors('check_out_date');
    }

    public function test_detail_page_offers_the_date_change_only_while_it_is_allowed(): void
    {
        $this->withoutVite();
        $reservation = $this->book('2026-12-12', '2026-12-14', null);
        $view = fn () => $this->actingAs($this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}");

        $view()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions.can_change_dates', true)
            ->where('actions.can_change_check_in', true)
            ->where('business_date', '2026-12-10'));

        $reservation->forceFill(['status' => 'checked_in'])->save();
        $view()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actions.can_change_dates', true)
            ->where('actions.can_change_check_in', false));

        $reservation->forceFill(['status' => 'checked_out'])->save();
        $view()->assertInertia(fn (AssertableInertia $page) => $page->where('actions.can_change_dates', false));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', $this->room101);
        $this->book('2026-12-19', '2026-12-20', $this->room101);
        $this->book('2026-12-14', '2026-12-15', $this->room102);
        $this->book('2026-12-14', '2026-12-15', null); // 2 of 2 deluxe rooms sold on the 14th

        $post = fn (array $payload, string $locale) => $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post("/reservations/{$reservation->id}/dates", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-15'], 'en')
            ->assertSessionHasErrors(['dates' => 'No room of this type is free on 2026-12-14.']);
        $post(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-15'], 'id')
            ->assertSessionHasErrors(['dates' => 'Tidak ada kamar kosong untuk tipe ini pada 2026-12-14.']);
        $post(['check_in_date' => '2026-12-19', 'check_out_date' => '2026-12-21'], 'en')
            ->assertSessionHasErrors(['dates' => 'The room is already occupied or out of order on one or more of these nights.']);
        $post(['check_in_date' => '2026-12-19', 'check_out_date' => '2026-12-21'], 'id')
            ->assertSessionHasErrors(['dates' => 'Kamar sudah terisi atau sedang out of order pada salah satu malam ini.']);
        $post(['check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-13'], 'en')
            ->assertSessionHasErrors(['dates' => 'Check-in cannot be before the business date 2026-12-10.']);

        $post(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-13'], 'en')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Reservation {$reservation->confirmation_code} now runs from 2026-12-12 to 2026-12-13.");
    }
}
