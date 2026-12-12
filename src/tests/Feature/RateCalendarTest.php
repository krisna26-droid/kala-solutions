<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Pricing\RateRestrictionService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C3.3: rate calendar with bulk updates. Prices and restrictions could only be set one plan and
 * one continuous date range at a time, overwriting everything on those dates, and nowhere showed
 * what a plan actually sells at on a given night. The calendar shows each plan's effective price
 * and restrictions per night (derived and inherited included) beside availability, and a bulk
 * update changes only the chosen fields, for several plans, on chosen weekdays of a range.
 */
class RateCalendarTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'rate-calendar-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RatePlan $bar;

    private RatePlan $nrf;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Calendar Co', 'slug' => 'kala-calendar-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'RC' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        foreach (['101', '102'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->bar = $this->plan('BAR', 1_000_000);
        $this->nrf = $this->plan('NRF', 900_000, ['parent_rate_plan_id' => $this->bar->id, 'derived_type' => 'percent', 'derived_value' => -1000, 'inherit_restrictions' => true]);

        $this->owner = $this->staff('owner');
    }

    private function plan(string $code, int $rate, array $extra = []): RatePlan
    {
        return RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'code' => $code,
            'name' => "{$code} plan",
            'meal_plan' => 'RO',
            'base_rate_minor' => $rate,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ] + $extra);
    }

    private function staff(string $role): User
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

    private function send(string $uri, array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function bulk(array $changes, ?array $plans = null, string $start = '2026-12-07', string $end = '2026-12-13', array $weekdays = [1, 2, 3, 4, 5, 6, 7], ?User $as = null)
    {
        return $this->send('/rates/calendar/bulk', [
            'rate_plan_ids' => $plans ?? [$this->bar->id],
            'start_date' => $start,
            'end_date' => $end,
            'weekdays' => $weekdays,
            'changes' => $changes,
        ], $as);
    }

    /** @return array<string, RateRestriction> */
    private function rows(RatePlan $plan): array
    {
        return RateRestriction::query()->where('rate_plan_id', $plan->id)->orderBy('stay_date')->get()
            ->keyBy(fn (RateRestriction $r) => $r->stay_date->toDateString())->all();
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

    public function test_calendar_shows_what_each_plan_sells_at_each_night(): void
    {
        $this->restrict($this->bar, '2026-12-06', ['rate_override_minor' => 1_500_000, 'stop_sell' => true]);

        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/rates/calendar?start=2026-12-05&days=7')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Rates/Calendar')
                ->where('start', '2026-12-05')
                ->has('dates', 7)
                ->where('dates.0.date', '2026-12-05')
                ->where('dates.0.weekday', 6)
                ->where('roomTypes.0.code', 'DLX')
                ->where('roomTypes.0.availability.0', 2)
                ->where('roomTypes.0.plans.0.code', 'BAR')
                ->where('roomTypes.0.plans.0.cells.0.rate_minor', 1_000_000)
                ->where('roomTypes.0.plans.0.cells.1.rate_minor', 1_500_000)
                ->where('roomTypes.0.plans.0.cells.1.stop_sell', true)
                ->where('roomTypes.0.plans.0.cells.1.own', true)
                ->where('roomTypes.0.plans.1.code', 'NRF')
                ->where('roomTypes.0.plans.1.parent_code', 'BAR')
                ->where('roomTypes.0.plans.1.cells.1.rate_minor', 1_350_000)
                ->where('roomTypes.0.plans.1.cells.1.stop_sell', true)
                ->where('roomTypes.0.plans.1.cells.1.own', false)
                ->where('roomTypes.0.plans.1.cells.1.inherited', true));
    }

    public function test_bulk_update_sets_a_weekend_price_for_several_plans(): void
    {
        // Fridays and Saturdays only, for BAR and NRF.
        $this->bulk(['rate_override_minor' => 1_800_000], [$this->bar->id, $this->nrf->id], weekdays: [5, 6])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        foreach ([$this->bar, $this->nrf] as $plan) {
            $rows = $this->rows($plan);
            $this->assertSame(['2026-12-11', '2026-12-12'], array_keys($rows));
            $this->assertSame(1_800_000, (int) $rows['2026-12-11']->rate_override_minor);
            $this->assertSame(1, (int) $rows['2026-12-11']->min_los);
            $this->assertFalse((bool) $rows['2026-12-11']->stop_sell);
        }

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'rates.bulk_updated')->firstOrFail();
        $this->assertSame(4, (int) $audit->metadata['cells']);
        $this->assertSame(['BAR', 'NRF'], $audit->metadata['plans']);
    }

    public function test_bulk_update_changes_only_the_chosen_fields(): void
    {
        $this->restrict($this->bar, '2026-12-08', ['rate_override_minor' => 1_500_000, 'stop_sell' => true]);

        $this->bulk(['min_los' => 2, 'closed_to_arrival' => true], start: '2026-12-08', end: '2026-12-08')->assertSessionHasNoErrors();

        $row = $this->rows($this->bar)['2026-12-08'];
        $this->assertSame(1_500_000, (int) $row->rate_override_minor);
        $this->assertTrue((bool) $row->stop_sell);
        $this->assertSame(2, (int) $row->min_los);
        $this->assertTrue((bool) $row->closed_to_arrival);
    }

    public function test_clearing_a_night_hands_a_derived_plan_back_to_its_parent(): void
    {
        $this->restrict($this->bar, '2026-12-08', ['stop_sell' => true]);
        $this->restrict($this->nrf, '2026-12-08', ['rate_override_minor' => 700_000]);

        // NRF's own row hides BAR's stop-sell: it still sells at its own price.
        $quote = $this->asTenant(fn () => app(RateRestrictionService::class)->quoteStay($this->nrf->fresh(), '2026-12-08', '2026-12-09', 2));
        $this->assertSame(700_000, (int) $quote['total_minor']);

        $this->bulk(['rate_override_minor' => null], [$this->nrf->id], '2026-12-08', '2026-12-08')->assertSessionHasNoErrors();

        // Back to defaults: the row is gone, so NRF follows BAR again.
        $this->assertSame([], $this->rows($this->nrf));
        $this->expectException(DomainException::class);
        $this->asTenant(fn () => app(RateRestrictionService::class)->quoteStay($this->nrf->fresh(), '2026-12-08', '2026-12-09', 2));
    }

    public function test_invalid_bulk_updates_are_refused_without_writing_anything(): void
    {
        $this->bulk(['min_los' => 3, 'max_los' => 2])->assertSessionHasErrors('changes.max_los');
        $this->bulk(['stop_sell' => true], weekdays: [])->assertSessionHasErrors('weekdays');
        $this->bulk(['stop_sell' => true], weekdays: [8])->assertSessionHasErrors('weekdays.0');
        $this->bulk([])->assertSessionHasErrors('changes');
        $this->bulk(['bogus' => 1])->assertSessionHasErrors('changes');
        $this->bulk(['stop_sell' => true], start: '2026-12-10', end: '2026-12-09')->assertSessionHasErrors('end_date');
        $this->bulk(['stop_sell' => true], start: '2026-12-05', end: '2028-01-01')->assertSessionHasErrors('end_date');

        // An existing max LOS of 2 makes a new min LOS of 3 impossible on that night.
        $this->restrict($this->bar, '2026-12-09', ['max_los' => 2]);
        $this->bulk(['min_los' => 3])->assertSessionHasErrors('changes.min_los');

        $this->assertCount(1, $this->rows($this->bar));
        $this->assertSame([], $this->rows($this->nrf));
    }

    public function test_plans_of_another_property_and_front_desk_are_refused(): void
    {
        $other = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Other',
            'code' => 'OT' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-05',
        ]);
        $otherType = RoomType::create(['tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'code' => 'STD', 'name' => 'Standard', 'max_occupancy' => 2, 'base_rate_minor' => 500_000]);
        $otherPlan = RatePlan::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $other->id, 'room_type_id' => $otherType->id,
            'code' => 'BAR', 'name' => 'BAR', 'meal_plan' => 'RO', 'base_rate_minor' => 500_000, 'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);

        $this->bulk(['stop_sell' => true], [$this->bar->id, $otherPlan->id])->assertSessionHasErrors('rate_plan_ids');
        $this->bulk(['stop_sell' => true], as: $this->staff('front_desk'))->assertForbidden();

        $this->assertSame([], $this->rows($this->bar));
        $this->assertSame([], $this->rows($otherPlan));
    }

    public function test_the_restrictions_form_no_longer_fails_without_a_minimum_stay(): void
    {
        $this->send('/rates/restrictions', [
            'rate_plan_id' => $this->bar->id,
            'start_date' => '2026-12-24',
            'end_date' => '2026-12-24',
            'stop_sell' => true,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $row = $this->rows($this->bar)['2026-12-24'];
        $this->assertSame(1, (int) $row->min_los);
        $this->assertTrue((bool) $row->stop_sell);
    }
}
