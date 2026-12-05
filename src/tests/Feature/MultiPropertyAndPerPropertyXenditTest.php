<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Security\RbacSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MultiPropertyAndPerPropertyXenditTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_branch_property_switch_context_and_block_cross_tenant_switch(): void
    {
        RbacSetupService::sync();

        $tenantA = Tenant::create(['name' => 'Bali Group A', 'slug' => 'bali-group-a']);
        $propA = Property::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Puri Sanur Villa',
            'code' => 'PSV',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $rtA = RoomType::create([
            'tenant_id' => $tenantA->id,
            'property_id' => $propA->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
        ]);
        Room::create([
            'tenant_id' => $tenantA->id,
            'property_id' => $propA->id,
            'room_type_id' => $rtA->id,
            'room_number' => '101',
        ]);

        // Unrelated tenant B property
        $tenantB = Tenant::create(['name' => 'Other Tenant B', 'slug' => 'other-tenant-b']);
        $propB = Property::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Secret Villa B',
            'code' => 'SVB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        $owner = User::factory()->create(['tenant_id' => $tenantA->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenantA->id);
        $owner->assignRole('owner');

        $token = 'mp-csrf-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        // 1. Create branch property UBD under Tenant A (auto-selected in session)
        $this->actingAs($owner)
            ->withSession(['_token' => $token])
            ->post('/settings/properties', [
                '_token' => $token,
                'name' => 'Surya Ubud Suites',
                'code' => 'UBD',
                'timezone' => 'Asia/Makassar',
                'currency_code' => 'IDR',
                'night_audit_hour' => 2,
            ], $headers)
            ->assertRedirect();

        $branch = Property::withoutGlobalScopes()->where('code', 'UBD')->firstOrFail();

        // 2. Dashboard reflects newly selected branch (0 rooms, isolated from PSV's room 101)
        $this->actingAs($owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('activeProperty.code', 'UBD')
                ->where('kpis.total_rooms', 0)
                ->has('properties', 2)
            );

        // Verify Tape Chart, Analytics, and Channels also follow active branch UBD
        $this->actingAs($owner)
            ->get('/tape-chart')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('property.code', 'UBD')
                ->where('matrix.room_count', 0)
            );

        $this->actingAs($owner)
            ->get('/reports/analytics')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.property_name', 'Surya Ubud Suites')
            );

        $this->actingAs($owner)
            ->get('/channels')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('property.code', 'UBD')
            );
        // 3. Switch back to PSV -> sees 1 room
        $this->actingAs($owner)
            ->withSession(['_token' => $token])
            ->post('/properties/switch', [
                '_token' => $token,
                'property_id' => $propA->id,
            ], $headers)
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('activeProperty.code', 'PSV')
                ->where('kpis.total_rooms', 1)
            );

        // 4. Attempting to switch to Tenant B's property fails closed (404)
        $this->actingAs($owner)
            ->withSession(['_token' => $token])
            ->post('/properties/switch', [
                '_token' => $token,
                'property_id' => $propB->id,
            ], $headers)
            ->assertNotFound();

        $this->assertNotSame($propA->id, $branch->id);
    }

    public function test_per_property_encrypted_xendit_credentials_call_real_api_and_verify_scoped_webhook(): void
    {
        RbacSetupService::sync();

        $tenant = Tenant::create(['name' => 'Kala Resort Group', 'slug' => 'kala-resort-group']);
        $propSanur = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'KSN',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $propUbud = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'KUB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $owner->assignRole('owner');

        $token = 'pg-csrf-token';

        // 1. Save Xendit sandbox credentials specifically for KSN
        $this->actingAs($owner)
            ->withSession(['_token' => $token, 'active_property_id' => $propSanur->id])
            ->post('/settings/payment-gateways', [
                '_token' => $token,
                'provider' => 'xendit',
                'mode' => 'sandbox',
                'base_url' => 'https://api.xendit.co',
                'secret_key' => 'xnd_development_sanur_secret_999',
                'webhook_token' => 'sanur-custom-callback-token',
                'is_active' => true,
            ], ['X-CSRF-TOKEN' => $token])
            ->assertRedirect();

        // Verify stored encrypted in raw DB (not plaintext)
        $rawRow = DB::table('property_payment_gateways')
            ->where('property_id', $propSanur->id)
            ->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame('xnd_development_sanur_secret_999', $rawRow->secret_key_encrypted);
        $this->assertNotSame('sanur-custom-callback-token', $rawRow->webhook_token_encrypted);

        // Verify raw secret is never leaked to Settings Inertia props
        $this->actingAs($owner)
            ->withSession(['active_property_id' => $propSanur->id])
            ->get('/settings')
            ->assertOk()
            ->assertDontSee('xnd_development_sanur_secret_999')
            ->assertDontSee('sanur-custom-callback-token')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paymentGateways.0.has_secret_key', true)
                ->where('paymentGateways.0.has_webhook_token', true)
            );

        // 2. Creating invoice for KSN calls real Xendit /v2/invoices with KSN's key
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => '6751abc123def456',
                'external_id' => 'KSN-REAL-001',
                'invoice_url' => 'https://checkout-staging.xendit.co/web/6751abc123def456',
                'expiry_date' => '2026-12-06T12:00:00.000Z',
                'status' => 'PENDING',
            ], 200),
        ]);

        $pgService = app(PaymentGatewayService::class);
        $txSanur = $pgService->createInvoice(
            property: $propSanur,
            provider: 'xendit',
            amountMinor: 2_100_000,
            currency: 'IDR',
            folioId: null,
            customer: ['name' => 'Made Surya', 'email' => 'made@example.com']
        );

        Http::assertSent(fn ($req) => $req->url() === 'https://api.xendit.co/v2/invoices'
            && $req->hasHeader('Authorization', 'Basic ' . base64_encode('xnd_development_sanur_secret_999:'))
            && $req['amount'] === 2_100_000
        );
        $this->assertSame('https://checkout-staging.xendit.co/web/6751abc123def456', $txSanur->checkout_url);

        // 3. Creating invoice for KUB (no custom key) stays isolated in simulation without calling KSN's key
        $txUbud = $pgService->createInvoice($propUbud, 'xendit', 900_000, 'IDR');
        $this->assertStringStartsWith('https://checkout.xendit.co/web/xnd_inv_', (string) $txUbud->checkout_url);

        // 4. Scoped webhook rejects wrong token (401) and accepts KSN's custom token with real Xendit payload (200)
        $webhookPayload = [
            'id' => '6751abc123def456',
            'external_id' => $txSanur->external_reference,
            'status' => 'PAID',
            'paid_amount' => 2_100_000,
        ];

        $this->postJson('/webhooks/payments/xendit/KSN', $webhookPayload, [
            'X-Callback-Token' => 'kala-xendit-dev-token', // global dev token must fail for KSN
        ])->assertUnauthorized();

        $this->postJson('/webhooks/payments/xendit/KSN', $webhookPayload, [
            'X-Callback-Token' => 'sanur-custom-callback-token',
            'X-Webhook-Event-Id' => 'evt-sanur-paid-01',
        ])->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('idempotent_skip', false);

        // Cross-property replay to KUB endpoint must also fail closed
        $this->postJson('/webhooks/payments/xendit/KUB', $webhookPayload, [
            'X-Callback-Token' => 'sanur-custom-callback-token',
        ])->assertUnauthorized();
    }
}
