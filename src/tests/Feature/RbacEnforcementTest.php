<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Security\RbacSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RbacEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_enforce_strict_access_to_rates_and_settings(): void
    {
        RbacSetupService::sync();

        $tenant = Tenant::create(['name' => 'Kala RBAC Hotel', 'slug' => 'kala-rbac']);
        Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala RBAC Villa',
            'code' => 'KRB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);

        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        $owner->assignRole('owner');

        $frontDesk = User::factory()->create(['tenant_id' => $tenant->id]);
        $frontDesk->assignRole('front_desk');

        $housekeeping = User::factory()->create(['tenant_id' => $tenant->id]);
        $housekeeping->assignRole('housekeeping');

        // Owner: full access
        $this->actingAs($owner)->get('/rates')->assertOk();
        $this->actingAs($owner)->get('/settings')->assertOk();

        // Front Desk: blocked from /rates and /settings
        $this->actingAs($frontDesk)->get('/rates')->assertForbidden();
        $this->actingAs($frontDesk)->get('/settings')->assertForbidden();
        $this->actingAs($frontDesk)->get('/dashboard')->assertOk();

        // Housekeeping: blocked from /rates and /settings, allowed on /housekeeping
        $this->actingAs($housekeeping)->get('/rates')->assertForbidden();
        $this->actingAs($housekeeping)->get('/settings')->assertForbidden();
        $this->actingAs($housekeeping)->get('/housekeeping')->assertOk();
    }
}
