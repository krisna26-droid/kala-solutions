<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\Middleware\HydrateTenantContext;
use App\Models\Property;
use App\Models\Tenant;
use App\Security\BlindIndexService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_queries_are_fail_closed_and_strictly_isolated(): void
    {
        $tenantA = Tenant::create(['name' => 'Villa Sanur Group', 'slug' => 'villa-sanur']);
        $tenantB = Tenant::create(['name' => 'Ubud Retreat Group', 'slug' => 'ubud-retreat']);

        /** @var TenantContext $ctx */
        $ctx = app(TenantContext::class);

        // Fail-closed when no TenantContext is active
        $this->assertSame(0, Property::query()->count());

        $ctx->runAs($tenantA, function (): void {
            Property::create([
                'name' => 'Sanur Beach Villa',
                'code' => 'SBV',
                'current_business_date' => '2026-12-03',
            ]);
        });

        $ctx->runAs($tenantB, function (): void {
            Property::create([
                'name' => 'Ubud Jungle Suites',
                'code' => 'UJS',
                'current_business_date' => '2026-12-03',
            ]);
        });

        // Tenant A sees ONLY Tenant A properties
        $ctx->runAs($tenantA, function (): void {
            $props = Property::query()->pluck('code')->all();
            $this->assertSame(['SBV'], $props);
        });

        // Tenant B sees ONLY Tenant B properties
        $ctx->runAs($tenantB, function (): void {
            $props = Property::query()->pluck('code')->all();
            $this->assertSame(['UJS'], $props);
        });

        // Context cleared after runAs() -> fail-closed again
        $this->assertFalse($ctx->hasTenant());
        $this->assertSame(0, Property::query()->count());
    }

    public function test_queue_job_middleware_hydrates_and_clears_tenant_context(): void
    {
        $tenant = Tenant::create(['name' => 'Canggu Lofts', 'slug' => 'canggu-lofts']);
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function (): void {
            Property::create([
                'name' => 'Canggu Main',
                'code' => 'CNG',
                'current_business_date' => '2026-12-03',
            ]);
        });

        $job = new class($tenant->id) {
            public function __construct(public int $tenantId) {}
        };

        $seenCodes = [];
        (new HydrateTenantContext())->handle($job, function () use (&$seenCodes): void {
            $seenCodes = Property::query()->pluck('code')->all();
        });

        $this->assertSame(['CNG'], $seenCodes);
        $this->assertFalse($ctx->hasTenant());
    }

    public function test_blind_index_normalizes_and_isolates_across_tenants_and_countries(): void
    {
        $service = new BlindIndexService(str_repeat('k', 64));

        $h1 = $service->hashGuestDocument('tenant-a-uuid', 'passport', 'ID', ' ab-123 45 ');
        $h2 = $service->hashGuestDocument('tenant-a-uuid', 'PASSPORT', 'id', 'AB12345');
        $hDiffCountry = $service->hashGuestDocument('tenant-a-uuid', 'PASSPORT', 'AU', 'AB12345');
        $hDiffTenant = $service->hashGuestDocument('tenant-b-uuid', 'PASSPORT', 'ID', 'AB12345');

        $this->assertSame($h1, $h2);
        $this->assertNotSame($h1, $hDiffCountry);
        $this->assertNotSame($h1, $hDiffTenant);
    }

    public function test_cache_and_storage_paths_are_prefixed_by_tenant_uuid(): void
    {
        $tenant = Tenant::create(['name' => 'Nusa Dua Resort', 'slug' => 'nusa-dua']);
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function () use ($ctx, $tenant): void {
            $this->assertSame("tenants:{$tenant->uuid}:rates:2026-12", $ctx->cacheKey('rates:2026-12'));
            $this->assertSame("tenants/{$tenant->uuid}/passports/p1.enc", $ctx->storagePath('passports/p1.enc'));
        });
    }
}
