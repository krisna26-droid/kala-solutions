<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Payments\CardHoldService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C2.4 at the desk: the guest's card is authorized for incidentals while they check in. Card holds
 * could only be asked for from the folio page, which front desk cannot open, so the arrival flow
 * had no way to secure a card. The check-in wizard now asks for the hold, shows the link to hand
 * to the guest and whether the card has been authorized. Capturing and releasing stay with finance.
 */
class CheckInCardHoldTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'check-in-hold-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Arrival Co', 'slug' => 'kala-arrival-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('CIH');
        $this->deluxe = $this->deluxeIn($this->property);
        $this->frontDesk = $this->user('front_desk');
    }

    private function property(string $prefix): Property
    {
        $property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Canggu ' . $prefix,
            'code' => $prefix . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        // Simulated Xendit: the hold flow runs without calling the network.
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'provider' => 'xendit',
            'mode' => 'simulated',
            'is_active' => true,
        ]);

        return $property;
    }

    private function deluxeIn(Property $property): RoomType
    {
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $type->id,
            'room_number' => '101',
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));

        return $type;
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

        return $this->grantRole($user, $role);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** Today's arrival without a folio yet. */
    private function arrival(?Property $property = null, ?RoomType $type = null): Reservation
    {
        $property ??= $this->property;
        $type ??= $this->deluxe;

        return $this->asTenant(function () use ($property, $type): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Kadek', 'last_name' => 'Arrival', 'email' => 'kadek@guest.test']);

            return app(ReservationBookingService::class)->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-12'),
                [['room_type_id' => $type->id]],
            );
        });
    }

    private function requestHold(Reservation $reservation, array $payload = ['amount_minor' => 500_000], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/check-in/card-hold", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function wizard(Reservation $reservation)
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-in")
            ->assertOk();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, PaymentTransaction> */
    private function holdsOf(Reservation $reservation)
    {
        $folioIds = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return PaymentTransaction::withoutGlobalScopes()->whereIn('folio_id', $folioIds)->where('capture_method', 'manual')->get();
    }

    public function test_front_desk_asks_for_an_incidentals_hold_during_check_in(): void
    {
        $reservation = $this->arrival();
        $this->assertSame(0, Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->count());

        $this->requestHold($reservation)->assertSessionHasNoErrors()->assertSessionHas('success');

        $holds = $this->holdsOf($reservation);
        $this->assertCount(1, $holds);
        $hold = $holds->first();
        $this->assertSame('incidentals', $hold->purpose);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $hold->status);
        $this->assertSame(500_000, (int) $hold->amount_minor);
        $this->assertNotEmpty($hold->checkout_url);
        $this->assertSame((int) $this->frontDesk->id, (int) ($hold->metadata['requested_by_user_id'] ?? 0));
        $this->assertSame('FOL-' . $reservation->confirmation_code, Folio::withoutGlobalScopes()->findOrFail($hold->folio_id)->folio_number);
    }

    public function test_the_wizard_shows_the_link_until_the_card_is_authorized(): void
    {
        $reservation = $this->arrival();

        $this->wizard($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('FrontDesk/CheckIn')
            ->where('payment.can_request_hold', true)
            ->has('payment.card_holds', 0));

        $this->requestHold($reservation, ['amount_minor' => 750_000]);
        $hold = $this->holdsOf($reservation)->first();

        $this->wizard($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payment.card_holds', 1)
            ->where('payment.card_holds.0.status', 'pending')
            ->where('payment.card_holds.0.purpose', 'incidentals')
            ->where('payment.card_holds.0.amount_minor', 750_000)
            ->where('payment.card_holds.0.checkout_url', $hold->checkout_url)
            ->where('payment.can_request_hold', false));

        $this->asTenant(fn () => app(CardHoldService::class)->markAuthorized($hold, 'py-' . Str::random(10), 'pr-' . Str::random(10), 750_000));

        $this->wizard($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payment.card_holds.0.status', 'authorized')
            ->where('payment.card_holds.0.authorized_amount_minor', 750_000)
            ->where('payment.card_holds.0.checkout_url', null)
            ->where('payment.can_request_hold', false));
    }

    public function test_a_second_hold_is_refused_while_one_is_open(): void
    {
        $reservation = $this->arrival();
        $this->requestHold($reservation)->assertSessionHasNoErrors();

        $this->requestHold($reservation)->assertSessionHasErrors('card_hold');
        $this->assertCount(1, $this->holdsOf($reservation));

        // Once the open link has lapsed a new one can be asked for.
        $this->holdsOf($reservation)->first()->forceFill(['status' => PaymentTransaction::STATUS_EXPIRED])->save();
        $this->requestHold($reservation)->assertSessionHasNoErrors();
        $this->assertCount(2, $this->holdsOf($reservation));
    }

    public function test_an_expired_authorization_does_not_block_a_new_hold(): void
    {
        $reservation = $this->arrival();
        $this->requestHold($reservation)->assertSessionHasNoErrors();
        $hold = $this->holdsOf($reservation)->first();
        $this->asTenant(fn () => app(CardHoldService::class)->markAuthorized($hold, 'py-' . Str::random(10), 'pr-' . Str::random(10), 500_000));

        // Xendit's expiry webhook never arrived: the row still says authorized, but the card is free again.
        $hold->refresh()->forceFill(['authorization_expires_at' => now()->subHour()])->save();

        $this->wizard($reservation)->assertInertia(fn (AssertableInertia $page) => $page->where('payment.can_request_hold', true));
        $this->requestHold($reservation)->assertSessionHasNoErrors();
        $this->assertCount(2, $this->holdsOf($reservation));
    }

    public function test_invalid_amounts_and_closed_stays_are_refused(): void
    {
        $reservation = $this->arrival();

        $this->requestHold($reservation, ['amount_minor' => 0])->assertSessionHasErrors('amount_minor');
        $this->requestHold($reservation, ['amount_minor' => 'abc'])->assertSessionHasErrors('amount_minor');

        $reservation->forceFill(['status' => 'cancelled'])->save();
        $this->requestHold($reservation)->assertSessionHasErrors('card_hold');

        $this->assertCount(0, $this->holdsOf($reservation));
    }

    public function test_holds_are_limited_to_the_active_property_and_front_office_roles(): void
    {
        $other = $this->property('OTH');
        $elsewhere = $this->arrival($other, $this->deluxeIn($other));
        $this->requestHold($elsewhere)->assertNotFound();
        $this->assertCount(0, $this->holdsOf($elsewhere));

        $reservation = $this->arrival();
        $this->requestHold($reservation, ['amount_minor' => 500_000], $this->user('housekeeping'))->assertForbidden();
        $this->assertCount(0, $this->holdsOf($reservation));
    }
}
