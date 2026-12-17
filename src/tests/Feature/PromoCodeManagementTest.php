<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.2a: promo codes for the booking engine, kept by staff who manage rates. A code gives a percentage
 * or a fixed amount off the stay and may be limited to a booking window, arrival dates, a minimum
 * stay, a number of uses and some rate plans. The code itself never changes once created.
 */
class PromoCodeManagementTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RatePlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Promo', 'slug' => 'kala-promo-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('PRM');
        $this->plan = $this->makePlan($this->property, 'BAR');
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id, 'name' => "Kala {$prefix}", 'code' => $prefix . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-10',
        ]);
    }

    private function makePlan(Property $property, string $code): RatePlan
    {
        $type = RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'code' => 'T' . Str::upper(Str::random(3)),
            'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);

        return RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'room_type_id' => $type->id,
            'code' => $code, 'name' => 'Best rate', 'meal_plan' => 'RO', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
    }

    private function signedIn(string $role = 'manager'): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** @return array<string, mixed> */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'code' => 'early20',
            'name' => 'Early bird 20%',
            'discount_type' => 'percent',
            'discount_value' => 20,
        ];
    }

    private function promo(string $code): PromoCode
    {
        return PromoCode::withoutGlobalScopes()->where('property_id', $this->property->id)->where('code', $code)->firstOrFail();
    }

    public function test_a_manager_creates_a_percentage_code(): void
    {
        $this->signedIn()->post('/promotions', $this->form())->assertRedirect()->assertSessionHasNoErrors();

        $promo = $this->promo('EARLY20');
        $this->assertSame('Early bird 20%', $promo->name);
        $this->assertSame('percent', $promo->discount_type);
        $this->assertSame(20, $promo->discount_value);
        $this->assertTrue($promo->is_active);
        $this->assertSame(0, $promo->times_used);
        $this->assertNull($promo->rate_plan_ids);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'promo_code.created')->where('auditable_id', $promo->id)->exists());
    }

    public function test_a_fixed_amount_code_carries_its_limits(): void
    {
        $this->signedIn()->post('/promotions', $this->form([
            'code' => 'LONGSTAY', 'name' => 'Long stay', 'discount_type' => 'amount', 'discount_value' => 500_000,
            'bookable_from' => '2026-12-10', 'bookable_until' => '2026-12-31',
            'stay_from' => '2027-01-05', 'stay_until' => '2027-03-31',
            'min_nights' => 5, 'max_uses' => 10, 'rate_plan_ids' => [$this->plan->id],
        ]))->assertSessionHasNoErrors();

        $promo = $this->promo('LONGSTAY');
        $this->assertSame(500_000, $promo->discount_value);
        $this->assertSame('2026-12-31', $promo->bookable_until->toDateString());
        $this->assertSame('2027-01-05', $promo->stay_from->toDateString());
        $this->assertSame(5, $promo->min_nights);
        $this->assertSame(10, $promo->max_uses);
        $this->assertSame([$this->plan->id], $promo->rate_plan_ids);
    }

    public function test_bad_codes_and_terms_are_refused(): void
    {
        $this->signedIn()->post('/promotions', $this->form())->assertSessionHasNoErrors();
        $foreignPlan = $this->makePlan($this->makeProperty('FRN'), 'FRN');

        $this->signedIn()->post('/promotions', $this->form(['code' => 'Early20']))->assertSessionHasErrors('code');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'NO SPACE']))->assertSessionHasErrors('code');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'PCT', 'discount_value' => 101]))->assertSessionHasErrors('discount_value');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'ZERO', 'discount_type' => 'amount', 'discount_value' => 0]))->assertSessionHasErrors('discount_value');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'WIN', 'bookable_from' => '2026-12-20', 'bookable_until' => '2026-12-01']))->assertSessionHasErrors('bookable_until');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'STAY', 'stay_from' => '2027-02-01', 'stay_until' => '2027-01-01']))->assertSessionHasErrors('stay_until');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'PLAN', 'rate_plan_ids' => [$foreignPlan->id]]))->assertSessionHasErrors('rate_plan_ids.0');
        $this->signedIn()->post('/promotions', $this->form(['code' => 'KIND', 'discount_type' => 'free']))->assertSessionHasErrors('discount_type');

        $this->assertSame(1, PromoCode::withoutGlobalScopes()->where('property_id', $this->property->id)->count());
    }

    public function test_a_code_is_edited_and_switched_off_but_its_code_and_uses_stay(): void
    {
        $this->signedIn()->post('/promotions', $this->form())->assertSessionHasNoErrors();
        $promo = $this->promo('EARLY20');
        DB::table('promo_codes')->where('id', $promo->id)->update(['times_used' => 3]);

        $this->signedIn()->post("/promotions/{$promo->id}", $this->form(['code' => 'CHANGED', 'name' => 'Early bird 25%', 'discount_value' => 25, 'max_uses' => 50]))
            ->assertSessionHasNoErrors();
        $fresh = $promo->fresh();
        $this->assertSame('EARLY20', $fresh->code);
        $this->assertSame('Early bird 25%', $fresh->name);
        $this->assertSame(25, $fresh->discount_value);
        $this->assertSame(50, $fresh->max_uses);
        $this->assertSame(3, $fresh->times_used);

        $this->signedIn()->post("/promotions/{$promo->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($promo->fresh()->is_active);
        $this->signedIn()->post("/promotions/{$promo->id}/toggle")->assertSessionHasNoErrors();
        $this->assertTrue($promo->fresh()->is_active);
        $this->assertSame(2, AuditLog::withoutGlobalScopes()->whereIn('action', ['promo_code.deactivated', 'promo_code.activated'])->count());
    }

    public function test_other_properties_and_roles_are_refused(): void
    {
        $foreign = PromoCode::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->makeProperty('OTH')->id,
            'code' => 'OTHER', 'name' => 'Other', 'discount_type' => 'percent', 'discount_value' => 10,
        ]);

        $this->signedIn()->post("/promotions/{$foreign->id}", $this->form())->assertNotFound();
        $this->signedIn()->post("/promotions/{$foreign->id}/toggle")->assertNotFound();
        $this->signedIn('front_desk')->get('/promotions')->assertForbidden();
        $this->signedIn('front_desk')->post('/promotions', $this->form())->assertForbidden();
        $this->signedIn('housekeeping')->post('/promotions', $this->form())->assertForbidden();
    }

    public function test_the_page_lists_codes_with_their_status(): void
    {
        $make = fn (string $code, array $extra = []) => PromoCode::withoutGlobalScopes()->create($extra + [
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => $code, 'name' => $code, 'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $make('LIVE');
        $make('ENDED', ['bookable_until' => '2026-12-09']);
        $make('SOON', ['bookable_from' => '2026-12-20']);
        $make('FULL', ['max_uses' => 2, 'times_used' => 2]);
        $make('OFF', ['is_active' => false]);

        $this->signedIn('finance')->get('/promotions')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Promotions/Index')
                ->has('promotions', 5)
                ->has('ratePlans', 1)
                ->where('promotions', fn ($rows) => collect($rows)->pluck('status', 'code')->all() === [
                    'ENDED' => 'expired', 'FULL' => 'used_up', 'LIVE' => 'active', 'OFF' => 'inactive', 'SOON' => 'scheduled',
                ]));
    }
}
