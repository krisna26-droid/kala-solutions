<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\CardHoldService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Xendit Payments API v3 webhooks ({event, business_id, created, data}) drive card holds:
 * authorization, expiry, captures/refunds done outside our API calls, and refund outcomes.
 */
class XenditPaymentsWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'ubud-v3-webhook-token';

    private const PAYMENT_ID = 'py-7c1e2f3a-1111-4c5d-9e8f-000000000001';

    private const PAYMENT_REQUEST_ID = 'pr-7c1e2f3a-1111-4c5d-9e8f-000000000001';

    private const REFUND_ID = 'rfd-7c1e2f3a-1111-4c5d-9e8f-000000000001';

    private Property $property;

    private Folio $folio;

    private User $staff;

    private CardHoldService $holds;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Webhook Group',
            'slug' => 'kala-wh-' . Str::random(5),
        ]);
        $this->property = $this->createPropertyWithGateway($tenant, 'Ubud', self::TOKEN);
        $this->folio = $this->createFolio($this->property, 2_000_000);

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $tenant->id,
            'name' => 'Finance',
            'email' => 'finance.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        Http::fake([
            'api.xendit.co/sessions' => Http::response([
                'payment_session_id' => 'ps-wh-0001',
                'status' => 'ACTIVE',
                'payment_link_url' => 'https://xen.to/wh0001',
                'expires_at' => now()->addMinutes(30)->toIso8601String(),
            ], 201),
            'api.xendit.co/v3/payments/*/capture' => Http::response(['payment_id' => self::PAYMENT_ID, 'status' => 'SUCCEEDED']),
            'api.xendit.co/refunds' => Http::response(['id' => self::REFUND_ID, 'status' => 'PENDING']),
        ]);

        $this->holds = app(CardHoldService::class);
    }

    private function createPropertyWithGateway(Tenant $tenant, string $label, string $token): Property
    {
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Kala {$label}",
            'code' => strtoupper(substr($label, 0, 3)) . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'provider' => 'xendit',
            'mode' => 'sandbox',
            'secret_key_encrypted' => 'xnd_development_' . Str::lower($label),
            'webhook_token_encrypted' => $token,
            'is_active' => true,
        ]);

        return $property;
    }

    private function createFolio(Property $property, int $chargeMinor): Folio
    {
        $guest = Guest::create(['tenant_id' => $property->tenant_id, 'first_name' => 'Made', 'last_name' => 'Guest']);
        $code = 'RES-' . Str::upper(Str::random(6));
        $reservation = Reservation::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'confirmation_code' => $code,
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => $chargeMinor,
            'source' => 'direct',
        ]);
        $folio = Folio::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);
        FolioEntry::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-10',
            'entry_type' => 'room_charge',
            'description' => 'Room Charge',
            'amount_minor' => $chargeMinor,
            'currency_code' => 'IDR',
        ]);

        return $folio;
    }

    private function folioBalance(): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folio->id)->sum('amount_minor');
    }

    /** @param  array<string, mixed>  $data */
    private function sendEvent(string $event, array $data, string $token = self::TOKEN, ?Property $property = null): TestResponse
    {
        $code = ($property ?? $this->property)->code;

        return $this->postJson("/webhooks/payments/xendit/{$code}", [
            'event' => $event,
            'business_id' => '62440e322008e87fb29c1fd0',
            // Fixed: Xendit retries resend an identical body, which is what makes event ids stable.
            'created' => '2026-12-10T03:00:00.000Z',
            'data' => $data,
        ], ['X-Callback-Token' => $token]);
    }

    private function pendingHold(int $amountMinor = 1_000_000): PaymentTransaction
    {
        return $this->holds->requestHold($this->folio, $amountMinor, 'deposit', ['name' => 'Made Guest']);
    }

    private function sessionCompleted(PaymentTransaction $tx): TestResponse
    {
        return $this->sendEvent('payment_session.completed', [
            'payment_session_id' => $tx->provider_session_id,
            'reference_id' => $tx->external_reference,
            'status' => 'COMPLETED',
            'capture_method' => 'MANUAL',
            'amount' => (int) $tx->amount_minor,
            'currency' => 'IDR',
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
        ]);
    }

    private function authorizedHold(int $amountMinor = 1_000_000): PaymentTransaction
    {
        $tx = $this->pendingHold($amountMinor);
        $this->sessionCompleted($tx)->assertOk();

        return $tx->fresh();
    }

    public function test_session_completed_marks_the_hold_authorized_without_touching_the_folio(): void
    {
        $tx = $this->pendingHold();

        $this->sessionCompleted($tx)->assertOk()->assertJsonPath('status', PaymentTransaction::STATUS_AUTHORIZED);

        $tx->refresh();
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $tx->status);
        $this->assertSame(self::PAYMENT_ID, $tx->provider_payment_id);
        $this->assertSame(self::PAYMENT_REQUEST_ID, $tx->provider_payment_request_id);
        $this->assertSame(1_000_000, $tx->authorized_amount_minor);
        $this->assertNotNull($tx->authorization_expires_at);
        $this->assertSame(2_000_000, $this->folioBalance());
    }

    public function test_replayed_event_is_processed_once(): void
    {
        $tx = $this->pendingHold();

        $this->sessionCompleted($tx)->assertOk()->assertJsonPath('idempotent_skip', false);
        $this->sessionCompleted($tx)->assertOk()->assertJsonPath('idempotent_skip', true);

        $this->assertSame(1, AuditLog::withoutGlobalScopes()
            ->where('action', 'payment.hold.authorized')
            ->where('auditable_id', $tx->id)
            ->count());
    }

    public function test_wrong_or_foreign_property_token_is_rejected(): void
    {
        $tx = $this->pendingHold();
        $otherProperty = $this->createPropertyWithGateway(Tenant::findOrFail($this->property->tenant_id), 'Sanur', 'sanur-v3-token');

        $this->sendEvent('payment_session.completed', [
            'payment_session_id' => $tx->provider_session_id,
            'reference_id' => $tx->external_reference,
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
        ], 'forged-token')->assertUnauthorized();

        // A valid token of another property must not unlock this property's transaction.
        $this->sendEvent('payment_session.completed', [
            'payment_session_id' => $tx->provider_session_id,
            'reference_id' => $tx->external_reference,
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
        ], 'sanur-v3-token', $otherProperty)->assertOk()->assertJsonPath('status', 'ignored');

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $tx->fresh()->status);
    }

    public function test_session_expired_marks_a_pending_hold_expired(): void
    {
        $tx = $this->pendingHold();

        $this->sendEvent('payment_session.expired', [
            'payment_session_id' => $tx->provider_session_id,
            'reference_id' => $tx->external_reference,
            'status' => 'EXPIRED',
        ])->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_EXPIRED, $tx->fresh()->status);
    }

    public function test_capture_webhook_reconciles_a_capture_our_api_call_did_not_record(): void
    {
        $tx = $this->authorizedHold();

        $this->sendEvent('payment.capture', [
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
            'reference_id' => $tx->external_reference,
            'status' => 'SUCCEEDED',
            'capture_method' => 'MANUAL',
            'request_amount' => 1_000_000,
            'currency' => 'IDR',
            'captures' => [['capture_id' => 'cpt-1', 'capture_amount' => 600_000, 'capture_timestamp' => now()->toIso8601String()]],
        ])->assertOk();

        $tx->refresh();
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $tx->status);
        $this->assertSame(600_000, $tx->captured_amount_minor);
        $this->assertSame(2_000_000 - 600_000, $this->folioBalance());

        $this->expectException(DomainException::class);
        $this->holds->capture($tx, 100_000, $this->staff->id);
    }

    public function test_capture_webhook_after_our_own_capture_does_not_post_twice(): void
    {
        $tx = $this->holds->capture($this->authorizedHold(), 600_000, $this->staff->id);

        $this->sendEvent('payment.capture', [
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
            'reference_id' => $tx->external_reference,
            'status' => 'SUCCEEDED',
            'captures' => [['capture_id' => 'cpt-1', 'capture_amount' => 600_000]],
        ])->assertOk();

        $this->assertSame(2_000_000 - 600_000, $this->folioBalance());
        $this->assertSame(1, FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folio->id)->where('entry_type', 'payment_online')->count());
    }

    public function test_payment_expiry_marks_an_authorized_hold_expired(): void
    {
        $tx = $this->authorizedHold();

        $this->sendEvent('payment.expiry', [
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
            'reference_id' => $tx->external_reference,
            'status' => 'EXPIRED',
        ])->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_EXPIRED, $tx->fresh()->status);
        $this->assertSame(2_000_000, $this->folioBalance());
    }

    public function test_refund_succeeded_webhook_completes_a_pending_refund(): void
    {
        $tx = $this->holds->capture($this->authorizedHold(), 800_000, $this->staff->id);
        $refund = $this->holds->refund($tx, 300_000, 'Early checkout', $this->staff->id);
        $this->assertSame(PaymentRefund::STATUS_PENDING, $refund->status);

        $this->sendEvent('refund.succeeded', [
            'refund_id' => self::REFUND_ID,
            'reference_id' => $refund->reference_id,
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
            'status' => 'SUCCEEDED',
            'amount' => 300_000,
            'currency' => 'IDR',
        ])->assertOk();

        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PARTIALLY_REFUNDED, $tx->fresh()->status);
        $this->assertSame(2_000_000 - 800_000 + 300_000, $this->folioBalance());
    }

    public function test_refund_failed_webhook_marks_the_refund_failed(): void
    {
        $tx = $this->holds->capture($this->authorizedHold(), 800_000, $this->staff->id);
        $refund = $this->holds->refund($tx, 300_000, 'Early checkout', $this->staff->id);

        $this->sendEvent('refund.failed', [
            'refund_id' => self::REFUND_ID,
            'reference_id' => $refund->reference_id,
            'payment_id' => self::PAYMENT_ID,
            'status' => 'FAILED',
            'failure_code' => 'ACCOUNT_ACCESS_BLOCKED',
            'amount' => 300_000,
            'currency' => 'IDR',
        ])->assertOk();

        $refund->refresh();
        $this->assertSame(PaymentRefund::STATUS_FAILED, $refund->status);
        $this->assertSame('ACCOUNT_ACCESS_BLOCKED', $refund->failure_code);
        $this->assertSame(2_000_000 - 800_000, $this->folioBalance());
    }

    public function test_refund_made_in_the_xendit_dashboard_is_recorded_and_posted(): void
    {
        $tx = $this->holds->capture($this->authorizedHold(), 800_000, $this->staff->id);

        $this->sendEvent('refund.succeeded', [
            'refund_id' => 'rfd-dashboard-0001',
            'reference_id' => 'dashboard-refund-ref',
            'payment_id' => self::PAYMENT_ID,
            'payment_request_id' => self::PAYMENT_REQUEST_ID,
            'status' => 'SUCCEEDED',
            'amount' => 100_000,
            'currency' => 'IDR',
            'reason' => 'REQUESTED_BY_CUSTOMER',
        ])->assertOk();

        $refund = PaymentRefund::query()->where('provider_refund_id', 'rfd-dashboard-0001')->first();
        $this->assertNotNull($refund);
        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame($tx->id, $refund->payment_transaction_id);
        $this->assertSame(2_000_000 - 800_000 + 100_000, $this->folioBalance());
    }

    public function test_external_refund_above_refundable_amount_is_flagged_not_posted(): void
    {
        $tx = $this->holds->capture($this->authorizedHold(), 800_000, $this->staff->id);

        $this->sendEvent('refund.succeeded', [
            'refund_id' => 'rfd-dashboard-0002',
            'payment_id' => self::PAYMENT_ID,
            'status' => 'SUCCEEDED',
            'amount' => 900_000,
            'currency' => 'IDR',
        ])->assertOk()->assertJsonPath('status', 'needs_review');

        $this->assertSame(2_000_000 - 800_000, $this->folioBalance());
        $this->assertSame(0, PaymentRefund::query()->count());
        $this->assertTrue(($tx->fresh()->metadata['needs_review'] ?? null) !== null);
    }

    public function test_unknown_payment_with_valid_token_is_acknowledged(): void
    {
        $this->sendEvent('payment.capture', [
            'payment_id' => 'py-not-ours',
            'payment_request_id' => 'pr-not-ours',
            'reference_id' => 'SOME-OTHER-APP-REF',
            'status' => 'SUCCEEDED',
        ])->assertOk()->assertJsonPath('status', 'ignored');
    }
}
