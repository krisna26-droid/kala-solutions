<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * C8.2b: a guest enters a promo code on the booking engine. Each plan is quoted with the discount
 * when the code applies to it, and the reason when it does not. The booking locks the discounted
 * nightly prices (so tax, the deposit, folios and reports follow), keeps a copy of the promo, and
 * uses the code up one time; a code that no longer applies is refused without booking anything.
 */
class PromoBookingEngineTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'promo-engine-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $flexiblePlan;

    private RatePlan $prepaidPlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Promo', 'slug' => 'kala-pe-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kala Promo', 'code' => 'PE' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        foreach (['P01', 'P02', 'P03'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id, 'room_number' => $number, 'is_active' => true,
            ]);
        }
        $this->flexiblePlan = $this->plan('FLEX', 'Flexible rate', 1_000_000);
        $this->prepaidPlan = $this->plan('NRF', 'Pay now and save', 900_000);

        $this->promo('EARLY20', 'percent', 20);
        $this->promo('FLAT150', 'amount', 150_000, ['min_nights' => 2, 'rate_plan_ids' => [$this->flexiblePlan->id]]);
        $this->promo('LIMITED', 'percent', 10, ['max_uses' => 1]);
        $this->promo('ENDED', 'percent', 50, ['bookable_until' => '2026-12-04']);
        $this->promo('WINTER', 'percent', 15, ['stay_from' => '2027-01-01', 'stay_until' => '2027-02-28']);

        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_promo_key',
            'webhook_token_encrypted' => 'promo-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_promo_001', 'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_promo_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
            ], 200),
        ]);
    }

    private function plan(string $code, string $name, int $rate): RatePlan
    {
        return RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => $code, 'name' => $name, 'meal_plan' => 'RO', 'base_rate_minor' => $rate,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $limits */
    private function promo(string $code, string $type, int $value, array $limits = []): PromoCode
    {
        return PromoCode::withoutGlobalScopes()->create($limits + [
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => $code, 'name' => "Promo {$code}", 'discount_type' => $type, 'discount_value' => $value,
        ]);
    }

    private function uses(string $code): int
    {
        return (int) DB::table('promo_codes')->where('property_id', $this->property->id)->where('code', $code)->value('times_used');
    }

    private function search(string $promo, string $in = '2026-12-10', string $out = '2026-12-12'): \Illuminate\Testing\TestResponse
    {
        return $this->get("/book/{$this->property->code}?check_in={$in}&check_out={$out}&adults=2&promo={$promo}")->assertOk();
    }

    private function checkout(RatePlan $plan, ?string $promo): \Illuminate\Testing\TestResponse
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", array_filter([
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $plan->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'made@guest.test',
                'promo_code' => $promo,
            ], fn ($v) => $v !== null), ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function reservations(): \Illuminate\Support\Collection
    {
        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->orderBy('id')->get();
    }

    public function test_a_percentage_code_discounts_every_plan(): void
    {
        $this->search('early20')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('promo.code', 'EARLY20')
            ->where('promo.status', 'applied')
            ->where('promo.reason', null)
            ->where('offers.0.plans.0.code', 'NRF')
            ->where('offers.0.plans.0.promo_applied', true)
            ->where('offers.0.plans.0.original_total_minor', 1_800_000)
            ->where('offers.0.plans.0.promo_discount_minor', 360_000)
            ->where('offers.0.plans.0.total_minor', 1_440_000)
            ->where('offers.0.plans.0.per_night_minor', 720_000)
            ->where('offers.0.plans.0.deposit_due_minor', 1_440_000)
            ->where('offers.0.plans.1.code', 'FLEX')
            ->where('offers.0.plans.1.total_minor', 1_600_000));
    }

    public function test_a_code_limited_to_a_plan_and_a_minimum_stay_says_why_it_does_not_apply(): void
    {
        $this->search('FLAT150', '2026-12-10', '2026-12-11')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('promo.status', 'invalid')
            ->where('promo.reason', 'min_nights')
            ->where('offers.0.plans.1.promo_applied', false)
            ->where('offers.0.plans.1.total_minor', 1_000_000));

        $this->search('FLAT150')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('promo.status', 'applied')
            ->where('offers.0.plans.0.code', 'NRF')
            ->where('offers.0.plans.0.promo_applied', false)
            ->where('offers.0.plans.0.promo_refusal', 'rate_plan')
            ->where('offers.0.plans.0.total_minor', 1_800_000)
            ->where('offers.0.plans.1.code', 'FLEX')
            ->where('offers.0.plans.1.promo_applied', true)
            ->where('offers.0.plans.1.promo_discount_minor', 150_000)
            ->where('offers.0.plans.1.total_minor', 1_850_000));
    }

    public function test_unknown_ended_and_out_of_season_codes_are_explained(): void
    {
        $this->search('NOPE')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('promo.code', 'NOPE')->where('promo.status', 'invalid')->where('promo.reason', 'not_found')
            ->where('offers.0.plans.0.total_minor', 1_800_000));
        $this->search('ENDED')->assertInertia(fn (AssertableInertia $page) => $page->where('promo.reason', 'expired'));
        $this->search('WINTER')->assertInertia(fn (AssertableInertia $page) => $page->where('promo.reason', 'stay_dates'));
        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('promo', null)->where('offers.0.plans.0.promo_applied', false));
    }

    public function test_a_booking_locks_the_discounted_prices_and_uses_the_code_once(): void
    {
        $this->checkout($this->prepaidPlan, 'early20')->assertRedirect()->assertSessionHasNoErrors();

        $reservation = $this->reservations()->sole();
        $this->assertSame('EARLY20', $reservation->promo_snapshot['code']);
        $this->assertSame(360_000, $reservation->promo_snapshot['discount_minor']);
        $this->assertSame(PromoCode::withoutGlobalScopes()->where('code', 'EARLY20')->value('id'), (int) $reservation->promo_code_id);
        $this->assertSame([720_000, 720_000], DB::table('reservation_room_rates')
            ->whereIn('reservation_room_id', DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->pluck('id'))
            ->orderBy('stay_date')->pluck('rate_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1_440_000, (int) $reservation->estimated_total_minor);
        Http::assertSent(fn ($request) => $request['amount'] === 1_440_000);
        $this->assertSame(1, $this->uses('EARLY20'));
    }

    public function test_a_used_up_code_is_refused_and_nothing_is_booked(): void
    {
        $this->checkout($this->flexiblePlan, 'LIMITED')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->uses('LIMITED'));

        $this->checkout($this->flexiblePlan, 'LIMITED')->assertSessionHasErrors('promo_code');
        $this->assertCount(1, $this->reservations());
        $this->assertSame(1, $this->uses('LIMITED'));
        $this->assertSame(1, DB::table('guests')->where('email', 'made@guest.test')->count()); // the refused try kept no guest
    }

    public function test_a_code_that_does_not_fit_the_plan_is_refused_without_booking(): void
    {
        $this->checkout($this->prepaidPlan, 'FLAT150')->assertSessionHasErrors('promo_code');
        $this->checkout($this->prepaidPlan, 'NOPE')->assertSessionHasErrors('promo_code');
        $this->checkout($this->prepaidPlan, 'ENDED')->assertSessionHasErrors('promo_code');

        $this->assertCount(0, $this->reservations());
        $this->assertSame(0, $this->uses('FLAT150'));
        $this->assertSame(0, $this->uses('ENDED'));
    }

    public function test_a_booking_without_a_code_is_unchanged(): void
    {
        $this->checkout($this->prepaidPlan, null)->assertSessionHasNoErrors();

        $reservation = $this->reservations()->sole();
        $this->assertNull($reservation->promo_code_id);
        $this->assertNull($reservation->promo_snapshot);
        $this->assertSame(1_800_000, (int) $reservation->estimated_total_minor);
    }

    public function test_the_guest_sees_the_code_they_used_on_their_booking(): void
    {
        $this->withoutVite();
        $this->checkout($this->prepaidPlan, 'early20')->assertSessionHasNoErrors();
        $promoted = $this->reservations()->sole();

        $this->get("/book/{$this->property->code}/confirmation/{$promoted->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('booking.promo.code', 'EARLY20')
                ->where('booking.promo.discount_minor', 360_000)
                ->has('booking.promo.name'));

        $this->checkout($this->prepaidPlan, null)->assertSessionHasNoErrors();
        $plain = $this->reservations()->last();

        $this->get("/book/{$this->property->code}/confirmation/{$plain->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('booking.promo', null));
    }
}
