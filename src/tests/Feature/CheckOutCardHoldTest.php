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
use App\Services\Finance\FolioService;
use App\Services\Payments\CardHoldService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * A card authorized at check-in has to be dealt with at check-out. Front desk could check the guest
 * out and close the folio while the card was still held, leaving the guest's money blocked for up
 * to seven days and the hold capturable onto a closed folio. Check-out now shows the open holds,
 * lets front desk charge the bill to the held card (never more than the folio owes) or release
 * it, and refuses to finish while an authorized hold is still open.
 */
class CheckOutCardHoldTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'check-out-hold-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Departure Co', 'slug' => 'kala-departure-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Jimbaran',
            'code' => 'COH' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => 'simulated',
            'is_active' => true,
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        foreach (['101', '102'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->frontDesk = $this->user('front_desk');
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

    /** A guest departing today whose master folio owes $charge. */
    private function departing(int $charge, string $roomNumber = '101'): Reservation
    {
        $room = $this->rooms[$roomNumber];
        $reservation = $this->asTenant(function () use ($charge, $room): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Depart', 'email' => 'wayan@guest.test']);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-08'),
                CarbonImmutable::parse('2026-12-10'),
                [['room_type_id' => $this->deluxe->id, 'room_id' => $room->id]],
            );
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            if ($charge > 0) {
                app(FolioService::class)->postAddonCharge($folio, 'Room charges', $charge, '2026-12-09', false);
            }

            return $reservation;
        });
        $reservation->forceFill(['status' => 'checked_in'])->save();

        return $reservation->fresh();
    }

    private function masterFolio(Reservation $reservation): Folio
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->firstOrFail();
    }

    private function balance(Folio $folio): int
    {
        return $this->asTenant(fn (): int => $folio->fresh()->balanceMinor());
    }

    /** The card authorized for incidentals at check-in. */
    private function authorizedHold(Reservation $reservation, int $amount = 1_000_000): PaymentTransaction
    {
        return $this->asTenant(function () use ($reservation, $amount): PaymentTransaction {
            $holds = app(CardHoldService::class);
            $tx = $holds->requestHold($this->masterFolio($reservation), $amount, 'incidentals', ['name' => 'Wayan Depart']);

            return $holds->markAuthorized($tx, 'py-' . Str::random(10), 'pr-' . Str::random(10), $amount);
        });
    }

    private function submit(string $uri, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function page(Reservation $reservation)
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-out")
            ->assertOk();
    }

    public function test_check_out_page_shows_the_held_card_and_how_much_it_may_pay(): void
    {
        $reservation = $this->departing(400_000);
        $hold = $this->authorizedHold($reservation);

        $this->page($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('FrontDesk/CheckOut')
            ->has('card_holds', 1)
            ->where('card_holds.0.id', $hold->id)
            ->where('card_holds.0.status', 'authorized')
            ->where('card_holds.0.authorized_amount_minor', 1_000_000)
            ->where('card_holds.0.max_capture_minor', 400_000)
            ->where('card_holds.0.can_capture', true)
            ->where('card_holds.0.expired', false));
    }

    public function test_front_desk_charges_the_bill_to_the_held_card_and_checks_out(): void
    {
        $reservation = $this->departing(400_000);
        $hold = $this->authorizedHold($reservation);
        $folio = $this->masterFolio($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out/card-holds/{$hold->id}/capture", ['amount_minor' => 400_000])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $hold->refresh();
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $hold->status);
        $this->assertSame(400_000, (int) $hold->captured_amount_minor);
        $this->assertSame(0, $this->balance($folio));

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_a_capture_never_exceeds_what_the_folio_owes_or_what_was_authorized(): void
    {
        $reservation = $this->departing(400_000);
        $hold = $this->authorizedHold($reservation, 300_000);

        $this->submit("/reservations/{$reservation->id}/check-out/card-holds/{$hold->id}/capture", ['amount_minor' => 350_000])
            ->assertSessionHasErrors('amount_minor');

        $big = $this->departingWithBigHold();
        $this->submit("/reservations/{$big['reservation']->id}/check-out/card-holds/{$big['hold']->id}/capture", ['amount_minor' => 500_000])
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $hold->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $big['hold']->fresh()->status);
    }

    /**
     * A second departing guest in room 102 whose card holds more than the folio owes.
     *
     * @return array{reservation: Reservation, hold: PaymentTransaction}
     */
    private function departingWithBigHold(): array
    {
        $reservation = $this->departing(400_000, '102');

        return ['reservation' => $reservation, 'hold' => $this->authorizedHold($reservation, 1_000_000)];
    }

    public function test_check_out_waits_until_the_held_card_is_released(): void
    {
        $reservation = $this->departing(0);
        $hold = $this->authorizedHold($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasErrors('status');
        $this->assertSame('checked_in', $reservation->fresh()->status);

        $this->submit("/reservations/{$reservation->id}/check-out/card-holds/{$hold->id}/release")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertSame(PaymentTransaction::STATUS_CANCELED, $hold->fresh()->status);

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_an_expired_authorization_does_not_hold_up_check_out(): void
    {
        $reservation = $this->departing(0);
        $hold = $this->authorizedHold($reservation);
        $hold->forceFill(['authorization_expires_at' => now()->subHour()])->save();

        $this->page($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('card_holds.0.expired', true)
            ->where('card_holds.0.can_capture', false));

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_holds_are_limited_to_this_stay_and_front_office_roles(): void
    {
        $reservation = $this->departing(400_000);
        $hold = $this->authorizedHold($reservation);
        $big = $this->departingWithBigHold();

        // Another stay's hold cannot be reached through this reservation.
        $this->submit("/reservations/{$reservation->id}/check-out/card-holds/{$big['hold']->id}/release")->assertNotFound();
        $this->submit("/reservations/{$reservation->id}/check-out/card-holds/{$hold->id}/release", [], $this->user('housekeeping'))->assertForbidden();

        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $hold->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $big['hold']->fresh()->status);
    }
}
