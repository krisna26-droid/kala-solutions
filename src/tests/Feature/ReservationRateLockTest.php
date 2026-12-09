<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DailyRate;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\ManualNightAuditService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Each booked night keeps the price it was sold at (reservation_room_rates). Night Audit posts that
 * price, so later rate changes or a free upgrade never change what the guest owes.
 */
class ReservationRateLockTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'rate-lock-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    private Room $room101;

    private Room $suite201;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Rates Group', 'slug' => 'kala-rates-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed',
            'code' => 'AMD' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->createType('DLX', 'Deluxe', 1_000_000);
        $this->suite = $this->createType('STE', 'Ocean Suite', 2_500_000);
        $this->room101 = $this->createRoom($this->deluxe, '101');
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

    /** @param  array<string, int>|null  $nightlyRates */
    private function book(string $checkIn, string $checkOut, ?array $nightlyRates = null): Reservation
    {
        return $this->asTenant(function () use ($checkIn, $checkOut, $nightlyRates): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => Str::random(5)]);
            $request = ['room_type_id' => $this->deluxe->id, 'room_id' => $this->room101->id];
            if ($nightlyRates !== null) {
                $request['nightly_rates'] = $nightlyRates;
            }

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [$request],
            );
        });
    }

    private function roomStay(Reservation $reservation): ReservationRoom
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    /** @return array<string, int> */
    private function lockedRates(Reservation $reservation): array
    {
        return ReservationRoomRate::withoutGlobalScopes()
            ->where('reservation_room_id', $this->roomStay($reservation)->id)
            ->orderBy('stay_date')
            ->get()
            ->mapWithKeys(fn (ReservationRoomRate $rate): array => [$rate->stay_date->toDateString() => (int) $rate->rate_minor])
            ->all();
    }

    private function setDailyRate(RoomType $type, string $date, int $rate): void
    {
        DailyRate::withoutGlobalScopes()
            ->where('property_id', $this->property->id)
            ->where('room_type_id', $type->id)
            ->where('stay_date', $date)
            ->update(['rate_minor' => $rate]);
    }

    private function submit(string $uri, array $payload)
    {
        return $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** Puts the guest in house and runs Night Audit for the property's business date. */
    private function nightAuditRoomCharge(Reservation $reservation): int
    {
        $reservation->forceFill(['status' => 'checked_in'])->save();
        $this->asTenant(fn () => app(ManualNightAuditService::class)->run($this->property->fresh()));

        return (int) FolioEntry::withoutGlobalScopes()
            ->where('entry_type', 'room_charge')
            ->where('reservation_room_id', $this->roomStay($reservation)->id)
            ->where('business_date', '2026-12-10')
            ->sum('amount_minor');
    }

    public function test_booking_locks_each_night_at_the_price_it_was_sold(): void
    {
        $reservation = $this->book('2026-12-10', '2026-12-12');

        $this->assertSame(['2026-12-10' => 1_000_000, '2026-12-11' => 1_000_000], $this->lockedRates($reservation));

        $this->setDailyRate($this->deluxe, '2026-12-10', 1_800_000);

        $this->assertSame(1_000_000, $this->nightAuditRoomCharge($reservation));
    }

    public function test_custom_nightly_rates_are_kept_and_make_up_the_total(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14', ['2026-12-12' => 750_000, '2026-12-13' => 800_000]);

        $this->assertSame(['2026-12-12' => 750_000, '2026-12-13' => 800_000], $this->lockedRates($reservation));
        $this->assertSame(1_550_000, (int) $reservation->estimated_total_minor);
    }

    public function test_free_upgrade_keeps_charging_the_agreed_price(): void
    {
        $reservation = $this->book('2026-12-10', '2026-12-12');

        $this->submit("/reservations/{$reservation->id}/rooms/{$this->roomStay($reservation)->id}/move", [
            'target_room_id' => $this->suite201->id,
            'rate_policy' => 'keep',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-10' => 1_000_000, '2026-12-11' => 1_000_000], $this->lockedRates($reservation));
        $this->assertSame(1_000_000, $this->nightAuditRoomCharge($reservation));
    }

    public function test_paid_upgrade_relocks_at_the_new_room_type_prices(): void
    {
        $reservation = $this->book('2026-12-10', '2026-12-12');

        $this->submit("/reservations/{$reservation->id}/rooms/{$this->roomStay($reservation)->id}/move", [
            'target_room_id' => $this->suite201->id,
            'rate_policy' => 'reprice',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-10' => 2_500_000, '2026-12-11' => 2_500_000], $this->lockedRates($reservation));
        $this->assertSame(5_000_000, (int) $reservation->fresh()->estimated_total_minor);
    }

    public function test_extending_keeps_sold_nights_and_prices_only_the_new_night(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-14');
        $this->setDailyRate($this->deluxe, '2026-12-12', 1_500_000);
        $this->setDailyRate($this->deluxe, '2026-12-14', 1_200_000);

        $this->submit("/reservations/{$reservation->id}/dates", [
            'check_in_date' => '2026-12-12',
            'check_out_date' => '2026-12-15',
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['2026-12-12' => 1_000_000, '2026-12-13' => 1_000_000, '2026-12-14' => 1_200_000],
            $this->lockedRates($reservation),
        );
        $this->assertSame(3_200_000, (int) $reservation->fresh()->estimated_total_minor);
    }

    public function test_shortening_drops_the_released_nights(): void
    {
        $reservation = $this->book('2026-12-12', '2026-12-15');

        $this->submit("/reservations/{$reservation->id}/dates", [
            'check_in_date' => '2026-12-12',
            'check_out_date' => '2026-12-13',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-12' => 1_000_000], $this->lockedRates($reservation));
        $this->assertSame(1_000_000, (int) $reservation->fresh()->estimated_total_minor);
    }

    public function test_stays_booked_before_rate_locking_fall_back_to_the_daily_rate(): void
    {
        $reservation = $this->book('2026-12-10', '2026-12-12');
        ReservationRoomRate::withoutGlobalScopes()->where('reservation_room_id', $this->roomStay($reservation)->id)->delete();
        $this->setDailyRate($this->deluxe, '2026-12-10', 1_300_000);

        $this->assertSame(1_300_000, $this->nightAuditRoomCharge($reservation));
    }

    public function test_booking_engine_locks_the_rate_plan_price(): void
    {
        Mail::fake();
        RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'code' => 'BB',
            'name' => 'Bed & Breakfast',
            'meal_plan' => 'BB',
            'base_rate_minor' => 1_200_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        $planId = RatePlan::withoutGlobalScopes()->where('property_id', $this->property->id)->value('id');

        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->deluxe->id,
                'rate_plan_id' => $planId,
                'check_in_date' => '2026-12-12',
                'check_out_date' => '2026-12-14',
                'adults' => 2,
                'first_name' => 'Putu',
                'last_name' => 'Guest',
                'email' => 'putu@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect();

        $reservation = Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->firstOrFail();
        $this->assertSame(['2026-12-12' => 1_200_000, '2026-12-13' => 1_200_000], $this->lockedRates($reservation));
    }

    public function test_detail_page_lists_the_nightly_prices(): void
    {
        $this->withoutVite();
        $reservation = $this->book('2026-12-12', '2026-12-14', ['2026-12-12' => 750_000, '2026-12-13' => 800_000]);

        $this->actingAs($this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('rooms.0.nightly_rates', 2)
                ->where('rooms.0.nightly_rates.0.date', '2026-12-12')
                ->where('rooms.0.nightly_rates.0.rate_minor', 750_000)
                ->where('rooms.0.nightly_rates.1.rate_minor', 800_000));
    }
}
