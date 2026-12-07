<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApoaReport;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\EnablesTwoFactor;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression for ADR-0003: platform-admin impersonation must be read-only.
 * Previously an impersonating admin could change any tenant data (bookings,
 * folios, gateway credentials, staff) and export guest PII.
 */
class ReadOnlyImpersonationTest extends TestCase
{
    use EnablesTwoFactor, GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Impersonated Group',
            'slug' => 'kala-imp-' . Str::random(5),
        ]);

        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lovina',
            'code' => 'KLV-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->admin = new User;
        $this->admin->forceFill([
            'tenant_id' => null,
            'name' => 'Platform Admin',
            'email' => 'admin.' . Str::random(5) . '@kala.test',
            'password' => Hash::make('password'),
            'is_platform_admin' => true,
        ])->save();
        $this->enableTwoFactor($this->admin);
    }

    private function asImpersonatingAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession([
            '_token' => self::TOKEN,
            'impersonating_tenant_id' => $this->tenant->id,
        ]);
    }

    private function postAsImpersonatingAdmin(string $uri, array $payload = [])
    {
        return $this->asImpersonatingAdmin()
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_impersonating_admin_can_still_read_tenant_pages(): void
    {
        $this->withoutVite();

        $this->asImpersonatingAdmin()->get('/dashboard')->assertOk();
        $this->asImpersonatingAdmin()->get('/settings')->assertOk();
    }

    public function test_impersonating_admin_cannot_change_property_settings(): void
    {
        $response = $this->postAsImpersonatingAdmin('/settings/property', [
            'name' => 'Hijacked Name',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'night_audit_hour' => 2,
        ]);

        $response->assertRedirect();
        $this->assertStringContainsString('read-only', (string) session('error'));
        $this->assertSame('Kala Lovina', $this->property->fresh()->name);
    }

    public function test_impersonating_admin_cannot_change_payment_gateway_credentials(): void
    {
        $this->postAsImpersonatingAdmin('/settings/payment-gateways', [
            'provider' => 'xendit',
            'mode' => 'live',
            'secret_key' => 'xnd_production_attacker',
            'webhook_token' => 'attacker-token',
        ]);

        $this->assertDatabaseMissing('property_payment_gateways', ['property_id' => $this->property->id]);
    }

    public function test_impersonating_admin_cannot_create_staff_or_room_types(): void
    {
        $this->postAsImpersonatingAdmin('/settings/staff', [
            'name' => 'Backdoor',
            'email' => 'backdoor@kala.test',
            'password' => 'Password123!',
            'role' => 'owner',
        ]);
        $this->postAsImpersonatingAdmin('/rates/room-types', [
            'code' => 'HACK',
            'name' => 'Injected Type',
            'max_occupancy' => 2,
            'base_rate_minor' => 1,
        ]);

        $this->assertFalse(User::where('email', 'backdoor@kala.test')->exists());
        $this->assertFalse(RoomType::withoutGlobalScopes()->where('code', 'HACK')->exists());
    }

    public function test_impersonating_admin_json_writes_get_403(): void
    {
        $this->asImpersonatingAdmin()
            ->postJson('/operations/payments', ['provider' => 'xendit', 'amount_minor' => 1000], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertForbidden();
    }

    public function test_impersonating_admin_cannot_export_guest_pii(): void
    {
        $report = ApoaReport::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'report_date' => '2026-12-10',
            'report_type' => 'APOA',
            'foreign_guest_count' => 1,
            'payload_snapshot' => [['full_name' => 'Jane Doe', 'passport_number' => 'X1234567']],
        ]);

        $this->asImpersonatingAdmin()->get("/compliance/apoa/{$report->id}/download")->assertForbidden();
    }

    public function test_stopping_impersonation_is_allowed_and_audited(): void
    {
        $this->postAsImpersonatingAdmin('/admin/stop-impersonating')->assertRedirect('/admin');

        $this->assertTrue(
            AuditLog::withoutGlobalScopes()
                ->where('tenant_id', $this->tenant->id)
                ->where('action', 'platform.impersonation.ended')
                ->where('impersonator_id', $this->admin->id)
                ->exists()
        );
    }

    public function test_logout_is_allowed_while_impersonating(): void
    {
        $this->postAsImpersonatingAdmin('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_tenant_owner_writes_are_unaffected(): void
    {
        $owner = new User;
        $owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(5) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($owner);

        $this->actingAs($owner)->withSession(['_token' => self::TOKEN])->post('/settings/property', [
            '_token' => self::TOKEN,
            'name' => 'Kala Lovina Renamed',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'night_audit_hour' => 2,
        ], ['X-CSRF-TOKEN' => self::TOKEN])->assertSessionHasNoErrors();

        $this->assertSame('Kala Lovina Renamed', $this->property->fresh()->name);
    }
}
