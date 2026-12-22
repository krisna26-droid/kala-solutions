<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\BookingPolicy;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.1b: a rate plan can carry its own booking policy, so the same room sells as Flexible and as a
 * cheaper Non-refundable plan. The booking engine quotes each plan with its own terms and deposit,
 * and a booking keeps the terms of the plan it was sold on. A plan without a policy follows the
 * property default.
 */
class RatePlanPolicyTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'plan-policy-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $flexiblePlan;

    private RatePlan $prepaidPlan;

    private BookingPolicy $flexible;

    private BookingPolicy $nonRefundable;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Plans', 'slug' => 'kala-plans-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('PLN');
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        foreach (['V01', 'V02'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id, 'room_number' => $number, 'is_active' => true,
            ]);
        }

        $this->flexible = $this->policy('Flexible', true, [
            'free_cancellation_days' => 3, 'cancellation_penalty_type' => 'first_night',
            'deposit_type' => 'percent', 'deposit_percent' => 30,
        ]);
        $this->nonRefundable = $this->policy('Non-refundable', false, [
            'free_cancellation_days' => null, 'cancellation_penalty_type' => 'full_stay', 'deposit_type' => 'full_stay',
        ]);

        $this->flexiblePlan = $this->plan('FLEX', 'Flexible rate', 1_000_000);
        $this->prepaidPlan = $this->plan('NRF', 'Pay now and save', 900_000, $this->nonRefundable);

        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_plan_key',
            'webhook_token_encrypted' => 'plan-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_plan_001', 'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_plan_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
            ], 200),
        ]);
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id, 'name' => "Kala {$prefix}", 'code' => $prefix . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
    }

    /** @param array<string, mixed> $terms */
    private function policy(string $name, bool $default, array $terms, ?Property $property = null): BookingPolicy
    {
        $property ??= $this->property;

        return BookingPolicy::withoutGlobalScopes()->create($terms + [
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'name' => $name,
            'no_show_penalty_type' => 'full_stay', 'is_default' => $default,
        ]);
    }

    private function plan(string $code, string $name, int $rate, ?BookingPolicy $policy = null): RatePlan
    {
        return RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => $code, 'name' => $name, 'meal_plan' => 'RO', 'base_rate_minor' => $rate,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
            'booking_policy_id' => $policy?->id,
        ]);
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function checkout(RatePlan $plan): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $plan->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'made@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planForm(RatePlan $plan, array $overrides = []): array
    {
        return $overrides + [
            'name' => $plan->name, 'meal_plan' => 'RO', 'base_rate_minor' => (int) $plan->base_rate_minor,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0,
        ];
    }

    private function linkedPolicy(RatePlan $plan): ?int
    {
        $id = RatePlan::withoutGlobalScopes()->whereKey($plan->id)->value('booking_policy_id');

        return $id === null ? null : (int) $id;
    }

    public function test_the_rates_team_links_a_policy_to_a_plan(): void
    {
        $this->signedIn('manager')->post("/rates/plans/{$this->flexiblePlan->id}", $this->planForm($this->flexiblePlan, ['booking_policy_id' => $this->nonRefundable->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->nonRefundable->id, $this->linkedPolicy($this->flexiblePlan));

        // Saving the plan without the field leaves the link alone; an empty choice goes back to the default.
        $this->signedIn('manager')->post("/rates/plans/{$this->flexiblePlan->id}", $this->planForm($this->flexiblePlan))->assertSessionHasNoErrors();
        $this->assertSame($this->nonRefundable->id, $this->linkedPolicy($this->flexiblePlan));
        $this->signedIn('manager')->post("/rates/plans/{$this->flexiblePlan->id}", $this->planForm($this->flexiblePlan, ['booking_policy_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull($this->linkedPolicy($this->flexiblePlan));

        // A new plan can be created with its policy.
        $this->signedIn('owner')->post('/rates/plans', [
            'room_type_id' => $this->roomType->id, 'code' => 'NRF2', 'name' => 'Advance purchase', 'meal_plan' => 'RO',
            'base_rate_minor' => 850_000, 'base_occupancy' => 2, 'extra_person_rate_minor' => 0,
            'booking_policy_id' => $this->nonRefundable->id,
        ])->assertSessionHasNoErrors();
        $created = RatePlan::withoutGlobalScopes()->where('property_id', $this->property->id)->where('code', 'NRF2')->firstOrFail();
        $this->assertSame($this->nonRefundable->id, $this->linkedPolicy($created));

        $this->signedIn('manager')->get('/rates')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('bookingPolicies', 2)
                ->where('bookingPolicies.0.name', 'Flexible')
                ->where('bookingPolicies.0.is_default', true)
                ->where('ratePlans', fn ($plans) => collect($plans)->firstWhere('code', 'NRF')['booking_policy_id'] === $this->nonRefundable->id));
    }

    public function test_a_policy_of_another_property_cannot_be_linked(): void
    {
        $foreign = $this->policy('Foreign', true, ['free_cancellation_days' => 1, 'cancellation_penalty_type' => 'none', 'deposit_type' => 'none'], $this->makeProperty('FRN'));

        $this->signedIn('manager')->post("/rates/plans/{$this->flexiblePlan->id}", $this->planForm($this->flexiblePlan, ['booking_policy_id' => $foreign->id]))
            ->assertSessionHasErrors('booking_policy_id');
        $this->signedIn('owner')->post('/rates/plans', [
            'room_type_id' => $this->roomType->id, 'code' => 'BAD', 'name' => 'Bad', 'meal_plan' => 'RO',
            'base_rate_minor' => 850_000, 'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'booking_policy_id' => $foreign->id,
        ])->assertSessionHasErrors('booking_policy_id');

        $this->assertNull($this->linkedPolicy($this->flexiblePlan));
        $this->assertFalse(RatePlan::withoutGlobalScopes()->where('code', 'BAD')->exists());
    }

    public function test_the_booking_page_quotes_each_plan_with_its_own_terms(): void
    {
        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('policy.name', 'Flexible')
                ->where('offers.0.plans.0.code', 'NRF')
                ->where('offers.0.plans.0.total_minor', 1_800_000)
                ->where('offers.0.plans.0.policy.name', 'Non-refundable')
                ->where('offers.0.plans.0.policy.free_cancellation_days', null)
                ->where('offers.0.plans.0.deposit_due_minor', 1_800_000)
                ->where('offers.0.plans.1.code', 'FLEX')
                ->where('offers.0.plans.1.total_minor', 2_000_000)
                ->where('offers.0.plans.1.policy.name', 'Flexible')
                ->where('offers.0.plans.1.deposit_due_minor', 600_000));
    }

    public function test_a_booking_keeps_the_terms_of_the_plan_it_was_sold_on(): void
    {
        $prepaid = $this->checkout($this->prepaidPlan);
        $this->assertSame($this->nonRefundable->id, (int) $prepaid->booking_policy_id);
        $this->assertSame('Non-refundable', $prepaid->policy_snapshot['name']);
        $this->assertNull($prepaid->policy_snapshot['free_cancellation_days']);
        Http::assertSent(fn ($request) => $request['amount'] === 1_800_000);

        $flexible = $this->checkout($this->flexiblePlan);
        $this->assertSame($this->flexible->id, (int) $flexible->booking_policy_id);
        $this->assertSame('Flexible', $flexible->policy_snapshot['name']);
        Http::assertSent(fn ($request) => $request['amount'] === 600_000);

        // Later changes to the plan's policy do not reach the booking already made.
        DB::table('booking_policies')->where('id', $this->nonRefundable->id)->update(['name' => 'Renamed']);
        $this->assertSame('Non-refundable', Reservation::withoutGlobalScopes()->findOrFail($prepaid->id)->policy_snapshot['name']);
    }

    public function test_a_booking_remembers_the_rate_plan_it_was_sold_on(): void
    {
        $prepaid = $this->checkout($this->prepaidPlan);
        $flexible = $this->checkout($this->flexiblePlan);

        $this->assertSame($this->prepaidPlan->id, (int) DB::table('reservation_rooms')->where('reservation_id', $prepaid->id)->value('rate_plan_id'));
        $this->assertSame($this->flexiblePlan->id, (int) DB::table('reservation_rooms')->where('reservation_id', $flexible->id)->value('rate_plan_id'));
    }
}
