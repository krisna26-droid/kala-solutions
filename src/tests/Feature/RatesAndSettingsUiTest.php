<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class RatesAndSettingsUiTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_staff_can_manage_rates_inventory_and_property_settings(): void
    {
        $tenant = Tenant::create(['name' => 'Kala Pilot', 'slug' => 'kala-pilot']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Puri Sanur Pilot Villa',
            'code' => 'PSV',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));

        $token = 'kala-s7-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        // 1. View Rates & Settings pages
        $this->actingAs($user)->get('/rates')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Rates/Index'));
        $this->actingAs($user)->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/Index'));

        // 2. Create Room Type & Room
        $this->actingAs($user)->withSession(['_token' => $token])->post('/rates/room-types', [
            '_token' => $token,
            'code' => 'STE',
            'name' => 'Ocean Suite',
            'max_occupancy' => 4,
            'base_rate_minor' => 2500000,
        ], $headers)->assertRedirect();

        $roomType = RoomType::withoutGlobalScopes()->where('code', 'STE')->firstOrFail();

        $this->actingAs($user)->withSession(['_token' => $token])->post('/rates/rooms', [
            '_token' => $token,
            'room_type_id' => $roomType->id,
            'room_number' => '401',
            'floor' => '4',
        ], $headers)->assertRedirect();

        // 3. Create Rate Plan & Restriction
        $this->actingAs($user)->withSession(['_token' => $token])->post('/rates/plans', [
            '_token' => $token,
            'room_type_id' => $roomType->id,
            'code' => 'BAR-BB',
            'name' => 'Best Available Breakfast',
            'meal_plan' => 'BB',
            'base_rate_minor' => 2700000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 400000,
        ], $headers)->assertRedirect();

        $ratePlan = RatePlan::withoutGlobalScopes()->where('code', 'BAR-BB')->firstOrFail();

        $this->actingAs($user)->withSession(['_token' => $token])->post('/rates/restrictions', [
            '_token' => $token,
            'rate_plan_id' => $ratePlan->id,
            'start_date' => '2026-12-24',
            'end_date' => '2026-12-25',
            'rate_override_minor' => 3500000,
            'min_los' => 2,
            'stop_sell' => false,
        ], $headers)->assertRedirect();

        // 4. Update Property & Create Staff
        $this->actingAs($user)->withSession(['_token' => $token])->post('/settings/property', [
            '_token' => $token,
            'name' => 'Puri Sanur Luxury Resort',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'night_audit_hour' => 3,
        ], $headers)->assertRedirect();

        $this->actingAs($user)->withSession(['_token' => $token])->post('/settings/staff', [
            '_token' => $token,
            'name' => 'Made Reception',
            'email' => 'made@purisanur.test',
            'password' => 'SecretPass123',
            'role' => 'front_desk',
        ], $headers)->assertRedirect();

        $this->assertDatabaseHas('properties', ['id' => $property->id, 'name' => 'Puri Sanur Luxury Resort']);
        $this->assertDatabaseHas('users', ['email' => 'made@purisanur.test', 'tenant_id' => $tenant->id]);
    }
}
