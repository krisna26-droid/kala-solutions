<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Channels\ChannelManagerService;
use App\Services\Pricing\RateRestrictionService;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C3.2: derived rate plans. Every plan had its own fixed price, so a non-refundable rate 10% under
 * BAR, or a breakfast rate at BAR plus a supplement, had to be re-typed and kept in step by hand
 * for every price change and every seasonal override. A plan can now be priced from another plan
 * of the same room type, by a percentage or a fixed amount, night by night, and by default follows
 * that plan's restrictions too. The booking engine and the channel push use the derived price.
 */
class DerivedRatePlanTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'derived-rates-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    private RatePlan $bar;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Derived Co', 'slug' => 'kala-derived-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'DR' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->deluxe = $this->type('DLX', 'Deluxe');
        $this->suite = $this->type('STE', 'Suite');
        $this->bar = $this->fixedPlan($this->deluxe, 'BAR', 1_000_000);

        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->owner = $this->grantRole($user, 'owner');
    }

    private function type(string $code, string $name): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => $name,
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
    }

    private function fixedPlan(RoomType $type, string $code, int $rate): RatePlan
    {
        return RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'code' => $code,
            'name' => "{$code} plan",
            'meal_plan' => 'RO',
            'base_rate_minor' => $rate,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
    }

    private function send(string $uri, array $payload)
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** Creates a plan priced from $parent through the Rates page. */
    private function derive(string $code, ?RatePlan $parent = null, string $type = 'percent', string|int $value = -10, bool $inherit = true, ?RoomType $roomType = null)
    {
        return $this->send('/rates/plans', [
            'room_type_id' => ($roomType ?? $this->deluxe)->id,
            'code' => $code,
            'name' => "{$code} plan",
            'meal_plan' => 'RO',
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'parent_rate_plan_id' => ($parent ?? $this->bar)->id,
            'derived_type' => $type,
            'derived_value' => $value,
            'inherit_restrictions' => $inherit ? 1 : 0,
        ]);
    }

    private function plan(string $code): RatePlan
    {
        return RatePlan::withoutGlobalScopes()->where('property_id', $this->property->id)->where('code', $code)->firstOrFail();
    }

    private function restrict(RatePlan $plan, string $date, array $attributes): void
    {
        RateRestriction::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'rate_plan_id' => $plan->id,
            'stay_date' => $date,
            'min_los' => 1,
        ] + $attributes);
    }

    /** @return array<string, mixed> */
    private function quote(RatePlan $plan, string $checkIn = '2026-12-10', string $checkOut = '2026-12-12'): array
    {
        return app(TenantContext::class)->runAs($this->tenant, fn (): array => app(RateRestrictionService::class)
            ->quoteStay($plan->fresh(), $checkIn, $checkOut, 2));
    }

    /** @return list<int> */
    private function nightlyRates(array $quote): array
    {
        return array_map(fn (array $night): int => (int) $night['room_rate_minor'], $quote['nightly_breakdown']);
    }

    public function test_a_plan_can_be_priced_as_a_percentage_of_another(): void
    {
        $this->derive('NRF', value: '-10')->assertSessionHasNoErrors()->assertSessionHas('success');

        $nrf = $this->plan('NRF');
        $this->assertSame((int) $this->bar->id, (int) $nrf->parent_rate_plan_id);
        $this->assertSame('percent', $nrf->derived_type);
        $this->assertSame(-1000, (int) $nrf->derived_value);
        $this->assertTrue((bool) $nrf->inherit_restrictions);
        $this->assertSame(900_000, (int) $nrf->base_rate_minor);
    }

    public function test_derived_prices_follow_the_parents_seasonal_prices_night_by_night(): void
    {
        $this->derive('NRF', value: '-10')->assertSessionHasNoErrors();
        $nrf = $this->plan('NRF');
        $this->restrict($this->bar, '2026-12-10', ['rate_override_minor' => 1_500_000]);

        $quote = $this->quote($nrf);
        $this->assertSame([1_350_000, 900_000], $this->nightlyRates($quote));
        $this->assertSame(2_250_000, (int) $quote['total_minor']);

        // A price set on the derived plan itself for a night wins over the derivation.
        $this->restrict($nrf, '2026-12-11', ['rate_override_minor' => 800_000]);
        $this->assertSame([1_350_000, 800_000], $this->nightlyRates($this->quote($nrf)));
    }

    public function test_a_plan_can_add_a_fixed_supplement(): void
    {
        $this->derive('BB', type: 'amount', value: 150_000)->assertSessionHasNoErrors();
        $bb = $this->plan('BB');

        $this->assertSame('amount', $bb->derived_type);
        $this->assertSame(150_000, (int) $bb->derived_value);
        $this->assertSame([1_150_000, 1_150_000], $this->nightlyRates($this->quote($bb)));
    }

    public function test_derived_plans_follow_the_parents_restrictions_unless_told_not_to(): void
    {
        $this->derive('NRF')->assertSessionHasNoErrors();
        $this->derive('OWN', inherit: false)->assertSessionHasNoErrors();
        $this->restrict($this->bar, '2026-12-10', ['stop_sell' => true]);

        try {
            $this->quote($this->plan('NRF'));
            $this->fail('A derived plan must follow its parent\'s stop-sell.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Stop-Sell', $e->getMessage());
        }

        $this->assertSame([900_000, 900_000], $this->nightlyRates($this->quote($this->plan('OWN'))));

        // Its own rule for that night replaces the parent's.
        $this->restrict($this->plan('NRF'), '2026-12-10', ['stop_sell' => false]);
        $this->assertSame([900_000, 900_000], $this->nightlyRates($this->quote($this->plan('NRF'))));
    }

    public function test_changing_the_parent_price_moves_its_derived_plans(): void
    {
        $this->derive('NRF')->assertSessionHasNoErrors();

        $this->send("/rates/plans/{$this->bar->id}", [
            'name' => 'Best Available Rate',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_200_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1_080_000, (int) $this->plan('NRF')->base_rate_minor);
        $this->assertSame([1_080_000, 1_080_000], $this->nightlyRates($this->quote($this->plan('NRF'))));
    }

    public function test_invalid_derivations_are_refused(): void
    {
        $suiteBar = $this->fixedPlan($this->suite, 'BAR-STE', 2_000_000);

        // Another room type's plan, a plan that is itself derived, an impossible percentage.
        $this->derive('X1', parent: $suiteBar)->assertSessionHasErrors('parent_rate_plan_id');
        $this->derive('NRF')->assertSessionHasNoErrors();
        $this->derive('X2', parent: $this->plan('NRF'))->assertSessionHasErrors('parent_rate_plan_id');
        $this->derive('X3', value: '-150')->assertSessionHasErrors('derived_value');
        $this->derive('X4', type: 'bogus')->assertSessionHasErrors('derived_type');

        // A plan others derive from cannot itself become derived, and a plan cannot derive from itself.
        $this->send("/rates/plans/{$this->bar->id}", [
            'name' => 'BAR', 'meal_plan' => 'RO', 'base_occupancy' => 2, 'extra_person_rate_minor' => 0,
            'parent_rate_plan_id' => $this->plan('NRF')->id, 'derived_type' => 'percent', 'derived_value' => '5',
        ])->assertSessionHasErrors('parent_rate_plan_id');
        $this->send("/rates/plans/{$this->plan('NRF')->id}", [
            'name' => 'NRF', 'meal_plan' => 'RO', 'base_occupancy' => 2, 'extra_person_rate_minor' => 0,
            'parent_rate_plan_id' => $this->plan('NRF')->id, 'derived_type' => 'percent', 'derived_value' => '5',
        ])->assertSessionHasErrors('parent_rate_plan_id');

        $this->assertSame(0, RatePlan::withoutGlobalScopes()->whereIn('code', ['X1', 'X2', 'X3', 'X4'])->count());
        $this->assertNull($this->bar->fresh()->parent_rate_plan_id);
    }

    public function test_channels_receive_the_derived_price_and_restrictions(): void
    {
        $this->derive('NRF')->assertSessionHasNoErrors();
        $nrf = $this->plan('NRF');
        $this->restrict($this->bar, '2026-12-10', ['rate_override_minor' => 1_500_000]);
        $this->restrict($this->bar, '2026-12-11', ['stop_sell' => true]);

        Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => '101',
        ]);
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'channel_code' => 'agoda',
            'name' => 'Agoda',
            'is_active' => true,
        ]);
        ChannelRoomMapping::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'channel_connection_id' => $connection->id,
            'room_type_id' => $this->deluxe->id,
            'rate_plan_id' => $nrf->id,
            'external_room_id' => 'AG-DLX',
            'external_rate_id' => 'AG-NRF',
            'is_active' => true,
        ]);

        $updates = collect(app(TenantContext::class)->runAs($this->tenant, fn () => app(ChannelManagerService::class)
            ->buildAriPayload($this->property, $connection, '2026-12-10', 2)))->keyBy('stay_date');

        $this->assertSame(1_350_000, (int) $updates['2026-12-10']['rate_minor']);
        $this->assertFalse((bool) $updates['2026-12-10']['stop_sell']);
        $this->assertSame(900_000, (int) $updates['2026-12-11']['rate_minor']);
        $this->assertTrue((bool) $updates['2026-12-11']['stop_sell']);
    }

    public function test_rates_page_shows_how_each_plan_is_priced(): void
    {
        $this->derive('NRF', value: '-12.5', inherit: false)->assertSessionHasNoErrors();

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/rates')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Rates/Index')
                ->where('ratePlans.0.code', 'BAR')
                ->where('ratePlans.0.parent_rate_plan_id', null)
                ->where('ratePlans.0.derived_children_count', 1)
                ->where('ratePlans.1.code', 'NRF')
                ->where('ratePlans.1.parent_rate_plan_id', $this->bar->id)
                ->where('ratePlans.1.parent_code', 'BAR')
                ->where('ratePlans.1.derived_type', 'percent')
                ->where('ratePlans.1.derived_value', -12.5)
                ->where('ratePlans.1.inherit_restrictions', false)
                ->where('ratePlans.1.base_rate_minor', 875_000));
    }
}
