<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Online bookings used to post every night's room charge (and taxes) to the folio the moment the
 * guest booked. A cancelled booking then still owed the whole stay plus the fee, and a stay moved
 * or shortened by staff kept charges for nights it no longer had. Room nights now post at Night
 * Audit as for every other booking; what the guest owes before arrival is worked out from the
 * locked nightly prices. The engine also refuses stays in the past or longer than 30 nights.
 */
class BookingEngineChargesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'engine-charges-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $ratePlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Engine Co', 'slug' => 'kala-engine-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Amed',
            'code' => 'AMD' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'BCH',
            'name' => 'Beach Bungalow',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        foreach (['B01', 'B02'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id,
                'room_number' => $number,
                'is_active' => true,
            ]);
        }
        $this->ratePlan = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'code' => 'BAR',
            'name' => 'Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        // Service 10% then PB1 10% on top: one night of 1,000,000 costs 1,210,000.
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'SVC', 'name' => 'Service', 'rate_bps' => 1000, 'calculation_order' => 1]);
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => 'PB1', 'name' => 'PB1', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function policy(array $overrides = []): void
    {
        BookingPolicy::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'name' => 'Amed Standard',
            'description' => 'Free cancellation until 7 days before arrival.',
            'free_cancellation_days' => 7,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night',
            'deposit_type' => 'none',
            'is_default' => true,
        ], $overrides));
    }

    private function book(string $checkIn = '2026-12-10', string $checkOut = '2026-12-12')
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'rate_plan_id' => $this->ratePlan->id,
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut,
                'adults' => 2,
                'first_name' => 'Gede',
                'last_name' => 'Online',
                'email' => 'gede@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function booked(): Reservation
    {
        $this->book()->assertSessionHasNoErrors();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function owner(): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, 'owner');
    }

    private function asOwner(User $owner, string $uri, array $payload)
    {
        return $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function folioBalance(Reservation $reservation): int
    {
        $folioIds = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return (int) FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folioIds)->sum('amount_minor');
    }

    public function test_booking_posts_no_room_charges_and_records_the_total_with_taxes(): void
    {
        $this->policy();
        $reservation = $this->booked();

        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->count());
        $this->assertSame(2_420_000, (int) $reservation->estimated_total_minor);

        $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('booking.charges_minor', 2_000_000)
                ->where('booking.taxes_minor', 420_000)
                ->where('booking.total_minor', 2_420_000)
                ->where('booking.balance_minor', 2_420_000)
                ->where('booking.is_paid', false));

        // Viewing the confirmation never creates a folio.
        $this->assertSame(0, Folio::withoutGlobalScopes()->count());
    }

    public function test_a_cancelled_online_booking_owes_only_the_fee(): void
    {
        $this->policy();
        $reservation = $this->booked();

        $this->asOwner($this->owner(), "/reservations/{$reservation->id}/cancel", ['reason' => 'Guest cancelled by email'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        // The first night as booked online (1,210,000 with taxes) is the fee; not the whole stay plus the fee.
        $this->assertSame(1_210_000, $this->folioBalance($reservation));
    }

    public function test_a_shortened_online_booking_owes_only_its_remaining_nights(): void
    {
        $this->policy();
        $reservation = $this->booked();

        $this->asOwner($this->owner(), "/reservations/{$reservation->id}/dates", ['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->folioBalance($reservation));
        $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('booking.total_minor', 1_210_000)
                ->where('booking.balance_minor', 1_210_000));
    }

    public function test_a_prepaid_folio_reopens_once_its_nights_are_posted(): void
    {
        $this->policy();
        $reservation = $this->booked();
        $folios = app(FolioService::class);

        app(TenantContext::class)->runAs($this->tenant, function () use ($reservation, $folios): void {
            $folio = $folios->getOrCreatePrimaryFolio($reservation);
            // A 30% deposit paid online before arrival leaves the folio in credit (and settled).
            $folios->recordOnlinePayment($folio, 'xendit', 'DEP-ENGINE-1', 726_000, '2026-12-05', 991);
            $this->assertSame('settled', $folio->fresh()->status);

            $room = $reservation->reservationRooms()->firstOrFail();
            $folios->postRoomNightWithTaxes($folio->fresh(), $room, '2026-12-10', 1_000_000);

            $this->assertSame(484_000, $folio->fresh()->balanceMinor());
            $this->assertSame('open', $folio->fresh()->status);
        });
    }

    public function test_the_engine_refuses_stays_in_the_past_or_too_long(): void
    {
        $this->policy();

        $this->book('2026-12-03', '2026-12-06')->assertSessionHasErrors('check_in_date');
        $this->book('2026-12-10', '2027-01-10')->assertSessionHasErrors('check_out_date');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
    }

    public function test_search_never_offers_dates_before_the_business_date(): void
    {
        $this->get("/book/{$this->property->code}?check_in=2026-11-20&check_out=2026-11-22&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('search.check_in', '2026-12-05')
                ->where('search.check_out', '2026-12-07'));
    }
}
