<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\EnablesTwoFactor;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    use EnablesTwoFactor, RefreshDatabase;

    public function test_non_admin_cannot_access_platform_admin_portal(): void
    {
        $tenant = Tenant::create(['name' => 'Regular Hotel', 'slug' => 'regular-hotel']);
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'is_platform_admin' => false]);

        $this->actingAs($staff)->get('/admin')->assertForbidden();
    }

    public function test_super_admin_can_onboard_suspend_and_impersonate_tenants(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->enableTwoFactor($admin);
        $token = 'kala-admin-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        // 1. View Super Admin portal
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/Index'));

        // 2. Onboard new tenant + property + owner
        $this->actingAs($admin)->withSession(['_token' => $token])->post('/admin/tenants', [
            '_token' => $token,
            'tenant_name' => 'Canggu Beach Group',
            'property_name' => 'Canggu Beach Resort',
            'property_code' => 'CBR',
            'owner_name' => 'Komang Owner',
            'owner_email' => 'owner@canggubeach.test',
            'owner_password' => 'SecurePass123',
        ], $headers)->assertRedirect();

        $tenant = Tenant::where('name', 'Canggu Beach Group')->firstOrFail();
        $owner = User::where('email', 'owner@canggubeach.test')->firstOrFail();

        // 3. Impersonate tenant and access tenant dashboard
        $this->actingAs($admin)->withSession(['_token' => $token])
            ->post("/admin/tenants/{$tenant->id}/impersonate", ['_token' => $token], $headers)
            ->assertRedirect('/dashboard');

        $this->actingAs($admin)->withSession(['impersonating_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Index')
                ->where('impersonation.active', true)
            );

        // 4. Stop impersonating
        $this->actingAs($admin)->withSession(['_token' => $token, 'impersonating_tenant_id' => $tenant->id])
            ->post('/admin/stop-impersonating', ['_token' => $token], $headers)
            ->assertRedirect('/admin');

        // 5. Suspend tenant -> regular owner must be blocked (403)
        $this->actingAs($admin)->withSession(['_token' => $token])
            ->post("/admin/tenants/{$tenant->id}/toggle-status", ['_token' => $token], $headers)
            ->assertRedirect();

        $this->assertSame('suspended', $tenant->fresh()->status);
        $this->actingAs($owner)->get('/dashboard')->assertForbidden();
    }

    public function test_tenant_list_counts_each_tenants_properties_and_staff(): void
    {
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->enableTwoFactor($admin);

        $tenant = Tenant::create(['name' => 'Kala QA', 'slug' => 'kala-qa']);
        Property::create(['tenant_id' => $tenant->id, 'name' => 'Kala QA Hotel', 'code' => 'KQA', 'current_business_date' => '2026-12-09']);
        User::factory()->create(['tenant_id' => $tenant->id, 'is_platform_admin' => false]);

        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Index')
                ->where('kpis.total_properties', 1)
                ->where('tenants.0.properties_count', 1)
                ->where('tenants.0.users_count', 1));
    }
}
