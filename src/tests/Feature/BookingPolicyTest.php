<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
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
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.5a: cancellation and no-show policy. Terms are copied onto each booking when it is made,
 * fees go to the guest folio, and only finance roles may waive them.
 */
class BookingPolicyTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private Room $room;

    private Room $otherRoom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Policy Group', 'slug' => 'kala-policy-' . Str::random(4)]);
        $this->property = $this->makeProperty('UBD');
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->room = $this->makeRoom($type, '101');
        $this->otherRoom = $this->makeRoom($type, '102');
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => "Kala {$prefix}",
            'code' => $prefix . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function makeRoom(RoomType $type, string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $type->property_id,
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

    /** @param  array<string, mixed>  $overrides */
    private function policy(array $overrides = []): BookingPolicy
    {
        return BookingPolicy::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'name' => 'Flexible 7 days',
            'description' => 'Free cancellation up to 7 days before arrival.',
            'free_cancellation_days' => 7,
            'cancellation_penalty_type' => 'first_night',
            'cancellation_penalty_percent' => null,
            'no_show_penalty_type' => 'full_stay',
            'no_show_penalty_percent' => null,
            'is_default' => true,
        ], $overrides));
    }

    private function book(string $checkIn = '2026-12-12', string $checkOut = '2026-12-14', ?Room $room = null): Reservation
    {
        $room ??= $this->room;

        return $this->asTenant(function () use ($checkIn, $checkOut, $room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Made', 'last_name' => Str::random(5)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
            );
        });
    }

    private function submit(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** @return \Illuminate\Support\Collection<int, FolioEntry> */
    private function feeEntries(Reservation $reservation)
    {
        return FolioEntry::withoutGlobalScopes()
            ->whereIn('entry_type', ['cancellation_fee', 'no_show_fee'])
            ->whereHas('folio', fn ($q) => $q->withoutGlobalScopes()->where('reservation_id', $reservation->id))
            ->get();
    }

    private function lastAudit(Reservation $reservation, string $action): ?AuditLog
    {
        return AuditLog::withoutGlobalScopes()->where('action', $action)->where('auditable_id', $reservation->id)->latest('id')->first();
    }

    public function test_owner_saves_the_default_policy_and_saving_again_updates_it(): void
    {
        $owner = $this->makeUser('owner');
        $payload = [
            'name' => 'Flexible 3 days',
            'description' => 'Free cancellation until 3 days before arrival.',
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'percent',
            'cancellation_penalty_percent' => 50,
            'no_show_penalty_type' => 'first_night',
            'no_show_penalty_percent' => null,
        ];

        $this->submit($owner, '/settings/booking-policy', $payload)->assertSessionHasNoErrors();
        $this->submit($owner, '/settings/booking-policy', ['name' => 'Flexible 5 days', 'free_cancellation_days' => 5] + $payload)->assertSessionHasNoErrors();

        $policies = BookingPolicy::withoutGlobalScopes()->where('property_id', $this->property->id)->get();
        $this->assertCount(1, $policies);
        $this->assertSame('Flexible 5 days', $policies->first()->name);
        $this->assertSame(5, (int) $policies->first()->free_cancellation_days);
        $this->assertSame(50, (int) $policies->first()->cancellation_penalty_percent);
        $this->assertTrue((bool) $policies->first()->is_default);
        $this->assertNotNull(AuditLog::withoutGlobalScopes()->where('action', 'settings.booking_policy_updated')->first());

        $this->withoutVite();
        $this->actingAs($owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('bookingPolicy.name', 'Flexible 5 days')
                ->where('bookingPolicy.cancellation_penalty_type', 'percent'));
    }

    public function test_percent_penalty_requires_a_percentage(): void
    {
        $this->submit($this->makeUser('owner'), '/settings/booking-policy', [
            'name' => 'Broken',
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'percent',
            'no_show_penalty_type' => 'none',
        ])->assertSessionHasErrors('cancellation_penalty_percent');

        $this->assertSame(0, BookingPolicy::withoutGlobalScopes()->count());
    }

    public function test_front_desk_cannot_change_the_policy(): void
    {
        $this->submit($this->makeUser('front_desk'), '/settings/booking-policy', [
            'name' => 'Sneaky',
            'free_cancellation_days' => 0,
            'cancellation_penalty_type' => 'none',
            'no_show_penalty_type' => 'none',
        ])->assertForbidden();
    }

    public function test_new_booking_keeps_the_terms_it_was_sold_with(): void
    {
        $policy = $this->policy();
        $reservation = $this->book();

        $this->assertSame($policy->id, (int) $reservation->booking_policy_id);
        $this->assertSame('Flexible 7 days', $reservation->policy_snapshot['name']);
        $this->assertSame(7, $reservation->policy_snapshot['free_cancellation_days']);

        $policy->forceFill(['free_cancellation_days' => 0, 'name' => 'Changed later'])->save();

        $this->assertSame(7, $reservation->fresh()->policy_snapshot['free_cancellation_days']);
    }

    public function test_channel_bookings_do_not_take_the_property_policy(): void
    {
        $this->policy();

        $reservation = $this->asTenant(function (): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ota', 'last_name' => 'Guest']);

            return app(ReservationBookingService::class)->createReservation(
                property: $this->property,
                primaryGuest: $guest,
                checkIn: CarbonImmutable::parse('2026-12-12'),
                checkOut: CarbonImmutable::parse('2026-12-14'),
                roomRequests: [['room_type_id' => $this->room->room_type_id, 'room_id' => $this->room->id]],
                source: 'booking_com',
                applyPropertyPolicy: false,
            );
        });

        $this->assertNull($reservation->booking_policy_id);
        $this->assertNull($reservation->policy_snapshot);
    }

    public function test_cancelling_inside_the_penalty_window_posts_the_first_night_to_the_folio(): void
    {
        $this->policy();
        $reservation = $this->book(); // 2 nights x 1.000.000, arrival in 2 days, free window is 7 days

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/cancel", ['reason' => 'Guest changed plans'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $fees = $this->feeEntries($reservation);
        $this->assertCount(1, $fees);
        $this->assertSame('cancellation_fee', $fees->first()->entry_type);
        $this->assertSame(1_000_000, (int) $fees->first()->amount_minor);

        $log = $this->lastAudit($reservation, 'reservation.cancelled');
        $this->assertSame(1_000_000, $log->metadata['fee_minor']);
        $this->assertFalse($log->metadata['fee_waived']);
    }

    public function test_cancelling_before_the_window_is_free(): void
    {
        $this->policy(['free_cancellation_days' => 2]);
        $reservation = $this->book(); // exactly 2 days before arrival: still free

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/cancel", ['reason' => 'Plans changed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertCount(0, $this->feeEntries($reservation));
        $this->assertSame(0, $this->lastAudit($reservation, 'reservation.cancelled')->metadata['fee_minor']);
    }

    public function test_non_refundable_percent_policy_charges_the_percentage(): void
    {
        $this->policy(['free_cancellation_days' => null, 'cancellation_penalty_type' => 'percent', 'cancellation_penalty_percent' => 25]);
        $reservation = $this->book('2026-12-20', '2026-12-24'); // 4 nights, far away but non-refundable

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/cancel", ['reason' => 'No longer travelling'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1_000_000, (int) $this->feeEntries($reservation)->sum('amount_minor'));
    }

    public function test_reservations_booked_before_any_policy_are_cancelled_without_fee(): void
    {
        $reservation = $this->book();
        $this->policy();

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/cancel", ['reason' => 'Plans changed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertCount(0, $this->feeEntries($reservation));
    }

    public function test_manager_can_waive_the_fee_with_a_reason(): void
    {
        $this->policy();
        $reservation = $this->book();
        $manager = $this->makeUser('manager');

        $this->submit($manager, "/reservations/{$reservation->id}/cancel", [
            'reason' => 'Flight cancelled',
            'waive_fee' => true,
        ])->assertSessionHasErrors('waive_reason');
        $this->assertSame('confirmed', $reservation->fresh()->status);

        $this->submit($manager, "/reservations/{$reservation->id}/cancel", [
            'reason' => 'Flight cancelled',
            'waive_fee' => true,
            'waive_reason' => 'Airline cancellation, proof received',
        ])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertCount(0, $this->feeEntries($reservation));
        $log = $this->lastAudit($reservation, 'reservation.cancelled');
        $this->assertTrue($log->metadata['fee_waived']);
        $this->assertSame(1_000_000, $log->metadata['waived_fee_minor']);
        $this->assertSame('Airline cancellation, proof received', $log->metadata['waive_reason']);
    }

    public function test_front_desk_cannot_waive_the_fee(): void
    {
        $this->policy();
        $reservation = $this->book();

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/cancel", [
            'reason' => 'Please',
            'waive_fee' => true,
            'waive_reason' => 'Asked nicely',
        ])->assertSessionHasErrors('fee');

        $this->assertSame('confirmed', $reservation->fresh()->status);
        $this->assertCount(0, $this->feeEntries($reservation));
    }

    public function test_no_show_posts_the_no_show_fee(): void
    {
        $this->policy();
        // A no-show is only marked once the arrival date has come.
        $reservation = $this->book('2026-12-10', '2026-12-12');

        $this->submit($this->makeUser('front_desk'), "/reservations/{$reservation->id}/no-show", ['reason' => 'Did not arrive'])
            ->assertSessionHasNoErrors();

        $this->assertSame('no_show', $reservation->fresh()->status);
        $fees = $this->feeEntries($reservation);
        $this->assertCount(1, $fees);
        $this->assertSame('no_show_fee', $fees->first()->entry_type);
        $this->assertSame(2_000_000, (int) $fees->first()->amount_minor);
    }

    public function test_night_audit_charges_the_no_show_fee(): void
    {
        $this->policy(['no_show_penalty_type' => 'first_night']);
        $reservation = $this->book('2026-12-10', '2026-12-12');

        $this->asTenant(fn () => app(ManualNightAuditService::class)->run($this->property->fresh()));

        $this->assertSame('no_show', $reservation->fresh()->status);
        $fees = $this->feeEntries($reservation);
        $this->assertCount(1, $fees);
        $this->assertSame(1_000_000, (int) $fees->first()->amount_minor);
        $this->assertNotNull($this->lastAudit($reservation, 'reservation.no_show'));
    }

    public function test_detail_page_shows_the_terms_and_the_fee_before_confirming(): void
    {
        $this->withoutVite();
        $this->policy();
        $reservation = $this->book();

        $this->actingAs($this->makeUser('front_desk'))
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('policy.name', 'Flexible 7 days')
                ->where('policy.free_cancellation_days', 7)
                ->where('fees.cancellation.amount_minor', 1_000_000)
                ->where('fees.cancellation.free', false)
                ->where('fees.no_show.amount_minor', 2_000_000)
                ->where('actions.can_waive_fee', false));
    }

    public function test_cancel_is_limited_to_the_active_property(): void
    {
        $branch = $this->makeProperty('SNR');
        $reservation = $this->book();

        $this->actingAs($this->makeUser('front_desk'))
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $branch->id])
            ->post("/reservations/{$reservation->id}/cancel", ['_token' => self::TOKEN, 'reason' => 'x'], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertNotFound();

        $this->assertSame('confirmed', $reservation->fresh()->status);
    }
}
