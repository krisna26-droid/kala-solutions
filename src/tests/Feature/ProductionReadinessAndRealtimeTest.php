<?php

namespace Tests\Feature;

use App\Broadcasting\TapeChartChannelAuthorizer;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductionReadinessAndRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private function createTenantPropertyAndUser(string $label): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => "Tenant {$label}",
            'slug' => 'tenant-' . strtolower($label) . '-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Property {$label}",
            'code' => strtoupper(substr($label, 0, 3)) . '-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);

        $cols = Schema::getColumnListing('users');
        $userData = array_intersect_key([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'uuid' => (string) Str::uuid(),
            'name' => "Manager {$label}",
            'email' => strtolower($label) . '.' . Str::random(5) . '@kala.test',
            'password' => Hash::make('password'),
            'role' => 'manager',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], array_flip($cols));

        $userId = DB::table('users')->insertGetId($userData);
        $user = User::withoutGlobalScopes()->findOrFail($userId);

        return [$tenant, $property, $user];
    }

    public function test_health_check_endpoint_reports_database_and_redis_ok(): void
    {
        $response = $this->getJson('/health/kala');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.redis', 'ok');
    }

    public function test_reverb_private_tape_chart_channel_enforces_strict_tenant_isolation(): void
    {
        [$tenantA, $propertyA, $userA] = $this->createTenantPropertyAndUser('Alpha');
        [$tenantB, $propertyB, $userB] = $this->createTenantPropertyAndUser('Beta');

        $authorizer = new TapeChartChannelAuthorizer();

        // Same tenant & valid property -> allowed
        $this->assertTrue($authorizer($userA, $tenantA->id, $propertyA->id));

        // Cross-tenant access -> denied (fail-closed)
        $this->assertFalse($authorizer($userA, $tenantB->id, $propertyB->id));
        $this->assertFalse($authorizer($userB, $tenantA->id, $propertyA->id));

        // Spoofed property belonging to another tenant -> denied
        $this->assertFalse($authorizer($userA, $tenantA->id, $propertyB->id));
    }

    public function test_uu_pdp_passport_auto_purge_job_is_registered_in_scheduler(): void
    {
        $schedule = app(Schedule::class);
        $descriptions = collect($schedule->events())
            ->map(fn ($event) => $event->description ?? $event->command ?? '')
            ->all();

        $found = collect($descriptions)->contains(
            fn (string $desc) => str_contains($desc, 'kala:purge-expired-documents')
        );

        $this->assertTrue($found, 'Expected daily UU PDP auto-purge schedule (kala:purge-expired-documents) to be registered.');
    }
}
