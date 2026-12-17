<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.1a: a property keeps several named booking policies (for example Flexible and Non-refundable),
 * one of them the default. The owner adds, edits and picks the default; bookings already made keep
 * the terms copied onto them.
 */
class BookingPolicyCatalogTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Terms', 'slug' => 'kala-terms-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('TRM');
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

    private function signedIn(string $role = 'owner'): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** @param array<string, mixed> $overrides */
    private function existing(string $name, bool $default, ?Property $property = null, array $overrides = []): BookingPolicy
    {
        $property ??= $this->property;

        return BookingPolicy::withoutGlobalScopes()->create($overrides + [
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'name' => $name,
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night',
            'deposit_type' => 'none',
            'is_default' => $default,
        ]);
    }

    /** @return array<string, mixed> */
    private function nonRefundable(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Non-refundable',
            'description' => 'Harga terbaik, dibayar penuh saat booking.',
            'free_cancellation_days' => null,
            'cancellation_penalty_type' => 'full_stay',
            'no_show_penalty_type' => 'full_stay',
            'deposit_type' => 'full_stay',
        ];
    }

    /** @return \Illuminate\Support\Collection<int, BookingPolicy> */
    private function policies(): \Illuminate\Support\Collection
    {
        return BookingPolicy::withoutGlobalScopes()->where('property_id', $this->property->id)->orderBy('id')->get();
    }

    public function test_the_owner_adds_a_second_policy_next_to_the_default(): void
    {
        $flexible = $this->existing('Flexible', true);

        $this->signedIn()->post('/settings/booking-policies', $this->nonRefundable())->assertRedirect()->assertSessionHasNoErrors();

        $policies = $this->policies();
        $this->assertCount(2, $policies);
        $added = $policies->last();
        $this->assertSame('Non-refundable', $added->name);
        $this->assertNull($added->free_cancellation_days);
        $this->assertSame('full_stay', $added->deposit_type);
        $this->assertFalse($added->is_default);
        $this->assertTrue($flexible->fresh()->is_default);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'settings.booking_policy_created')->where('auditable_id', $added->id)->exists());
    }

    public function test_the_first_policy_of_a_property_becomes_its_default(): void
    {
        $this->signedIn()->post('/settings/booking-policies', $this->nonRefundable(['name' => 'Standar']))->assertSessionHasNoErrors();

        $this->assertTrue($this->policies()->sole()->is_default);
    }

    public function test_a_policy_is_edited_without_touching_the_others(): void
    {
        $flexible = $this->existing('Flexible', true);
        $promo = $this->existing('Promo', false);

        $this->signedIn()->post("/settings/booking-policies/{$promo->id}", $this->nonRefundable(['name' => 'Promo non-refundable']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Promo non-refundable', $promo->fresh()->name);
        $this->assertSame('full_stay', $promo->fresh()->deposit_type);
        $this->assertSame('Flexible', $flexible->fresh()->name);
        $this->assertSame(3, $flexible->fresh()->free_cancellation_days);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'settings.booking_policy_updated')->where('auditable_id', $promo->id)->exists());
    }

    public function test_the_owner_picks_another_default_and_only_one_stays_default(): void
    {
        $flexible = $this->existing('Flexible', true);
        $strict = $this->existing('Strict', false);

        $this->signedIn()->post("/settings/booking-policies/{$strict->id}/default")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($strict->fresh()->is_default);
        $this->assertFalse($flexible->fresh()->is_default);
        $this->assertSame($strict->id, BookingPolicy::withoutGlobalScopes()->where('property_id', $this->property->id)->where('is_default', true)->sole()->id);
        // New bookings read the default through the tenant-scoped model.
        $this->assertSame($strict->id, app(TenantContext::class)->runAs($this->tenant, fn () => BookingPolicy::defaultFor($this->property))?->id);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'settings.booking_policy_default_changed')->where('auditable_id', $strict->id)->exists());
    }

    public function test_names_are_unique_per_property_and_terms_are_checked(): void
    {
        $this->existing('Flexible', true);
        $promo = $this->existing('Promo', false);
        $this->existing('Promo', true, $this->makeProperty('OTH')); // the same name elsewhere is fine

        $this->signedIn()->post('/settings/booking-policies', $this->nonRefundable(['name' => 'flexible']))->assertSessionHasErrors('name');
        $this->signedIn()->post("/settings/booking-policies/{$promo->id}", $this->nonRefundable(['name' => 'Flexible']))->assertSessionHasErrors('name');
        $this->signedIn()->post("/settings/booking-policies/{$promo->id}", $this->nonRefundable(['name' => 'Promo']))->assertSessionHasNoErrors();
        $this->signedIn()->post('/settings/booking-policies', $this->nonRefundable(['name' => 'Bad', 'deposit_type' => 'percent']))->assertSessionHasErrors('deposit_percent');
        $this->signedIn()->post('/settings/booking-policies', $this->nonRefundable(['name' => 'Bad', 'cancellation_penalty_type' => 'all']))->assertSessionHasErrors('cancellation_penalty_type');

        $this->assertCount(2, $this->policies());
    }

    public function test_policies_of_another_property_and_other_roles_are_refused(): void
    {
        $this->existing('Flexible', true);
        $foreign = $this->existing('Foreign', false, $this->makeProperty('FRN'));

        $this->signedIn()->post("/settings/booking-policies/{$foreign->id}", $this->nonRefundable())->assertNotFound();
        $this->signedIn()->post("/settings/booking-policies/{$foreign->id}/default")->assertNotFound();
        $this->assertFalse($foreign->fresh()->is_default);

        $this->signedIn('manager')->post('/settings/booking-policies', $this->nonRefundable())->assertForbidden();
        $this->signedIn('front_desk')->post('/settings/booking-policies', $this->nonRefundable())->assertForbidden();
        $this->assertCount(1, $this->policies());
    }

    public function test_settings_lists_every_policy_with_the_default_first(): void
    {
        $this->existing('Zeta', false);
        $this->existing('Flexible', true);
        $this->existing('Alpha', false);

        $this->signedIn()->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('bookingPolicies', 3)
                ->where('bookingPolicies.0.name', 'Flexible')
                ->where('bookingPolicies.0.is_default', true)
                ->where('bookingPolicies.1.name', 'Alpha')
                ->where('bookingPolicies.2.name', 'Zeta')
                ->has('bookingPolicies.0.id')
                ->where('bookingPolicy.name', 'Flexible'));
    }
}
