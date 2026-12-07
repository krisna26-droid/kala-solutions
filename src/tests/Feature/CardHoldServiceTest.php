<?php

declare(strict_types=1);

namespace Tests\Feature;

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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Card holds (pre-authorization) via Xendit Payment Sessions with manual capture:
 * hold -> authorized -> capture (partial allowed) / release, and refunds of captured funds.
 */
class CardHoldServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PAYMENT_ID = 'py-1402feb0-bb79-47ae-9d1e-e69394d3949c';

    private const PAYMENT_REQUEST_ID = 'pr-1102feb0-bb79-47ae-9d1e-e69394d3949c';

    private Property $property;

    private Folio $folio;

    private User $staff;

    private CardHoldService $holds;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Hold Group',
            'slug' => 'kala-hold-' . Str::random(5),
        ]);
        $this->property = $this->createProperty($tenant, 'Ubud');
        $this->folio = $this->createFolio($this->property, 2_000_000);

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $tenant->id,
            'name' => 'Finance',
            'email' => 'finance.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        $this->holds = app(CardHoldService::class);
    }

    private function createProperty(Tenant $tenant, string $label): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Kala {$label}",
            'code' => strtoupper(substr($label, 0, 3)) . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function createFolio(Property $property, int $chargeMinor): Folio
    {
        $guest = Guest::create(['tenant_id' => $property->tenant_id, 'first_name' => 'Ayu', 'last_name' => 'Guest']);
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

    private function useSandboxGateway(): void
    {
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->property->tenant_id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => 'sandbox',
            'secret_key_encrypted' => 'xnd_development_hold_secret',
            'webhook_token_encrypted' => 'hold-webhook-token',
            'is_active' => true,
        ]);
    }

    private function fakeXendit(array $overrides = []): void
    {
        Http::fake(array_merge([
            'api.xendit.co/sessions' => Http::response([
                'payment_session_id' => 'ps-690a1efdb6b78faccd6295b3',
                'status' => 'ACTIVE',
                'payment_link_url' => 'https://xen.to/hold123',
                'expires_at' => '2026-12-10T10:30:00Z',
            ], 201),
            'api.xendit.co/v3/payments/*/capture' => Http::response([
                'payment_id' => self::PAYMENT_ID,
                'status' => 'SUCCEEDED',
                'captures' => [['capture_id' => 'cpt-1', 'capture_amount' => 750000]],
            ]),
            'api.xendit.co/v3/payments/*/cancel' => Http::response([
                'payment_id' => self::PAYMENT_ID,
                'status' => 'CANCELED',
            ]),
            'api.xendit.co/refunds' => Http::response([
                'id' => 'rfd-50d758bc-e352-46fc-aa5d-82b69d2fe35a',
                'status' => 'PENDING',
            ]),
        ], $overrides));
    }

    private function folioBalance(): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folio->id)->sum('amount_minor');
    }

    private function authorizedHold(int $amountMinor = 1_000_000): PaymentTransaction
    {
        $tx = $this->holds->requestHold($this->folio, $amountMinor, 'deposit', ['name' => 'Ayu Guest', 'email' => 'ayu@kala.test']);

        return $this->holds->markAuthorized($tx, self::PAYMENT_ID, self::PAYMENT_REQUEST_ID, $amountMinor);
    }

    public function test_request_hold_creates_manual_capture_card_session(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();

        $tx = $this->holds->requestHold($this->folio, 1_000_000, 'deposit', ['name' => 'Ayu Guest', 'email' => 'ayu@kala.test']);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $tx->status);
        $this->assertSame('manual', $tx->capture_method);
        $this->assertSame('deposit', $tx->purpose);
        $this->assertSame('ps-690a1efdb6b78faccd6295b3', $tx->provider_session_id);
        $this->assertSame('https://xen.to/hold123', $tx->checkout_url);
        $this->assertSame($this->folio->id, $tx->folio_id);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.xendit.co/sessions'
            && $request['capture_method'] === 'MANUAL'
            && $request['session_type'] === 'PAY'
            && $request['mode'] === 'PAYMENT_LINK'
            && $request['allowed_payment_channels'] === ['CARDS']
            && (int) $request['amount'] === 1_000_000
            && $request['currency'] === 'IDR'
            && $request['country'] === 'ID'
            && $request['reference_id'] === $tx->external_reference
            && $request->hasHeader('Authorization'));
    }

    public function test_authorization_records_amount_and_seven_day_expiry_without_touching_folio(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $before = $this->folioBalance();

        $tx = $this->authorizedHold();

        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $tx->status);
        $this->assertSame(1_000_000, $tx->authorized_amount_minor);
        $this->assertSame(self::PAYMENT_ID, $tx->provider_payment_id);
        $this->assertSame(self::PAYMENT_REQUEST_ID, $tx->provider_payment_request_id);
        $this->assertTrue($tx->authorization_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertSame($before, $this->folioBalance());
    }

    public function test_partial_capture_posts_only_captured_amount_to_folio(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->authorizedHold();

        $tx = $this->holds->capture($tx, 750_000, $this->staff->id);

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $tx->status);
        $this->assertSame(750_000, $tx->captured_amount_minor);
        $this->assertNotNull($tx->captured_at);
        $this->assertSame(2_000_000 - 750_000, $this->folioBalance());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.xendit.co/v3/payments/' . self::PAYMENT_ID . '/capture'
            && (int) $request['capture_amount'] === 750_000
            && $request->hasHeader('Idempotency-key'));
    }

    public function test_hold_cannot_be_captured_twice(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->authorizedHold();
        $this->holds->capture($tx, 500_000, $this->staff->id);

        try {
            $this->holds->capture($tx->fresh(), 500_000, $this->staff->id);
            $this->fail('Second capture must be rejected.');
        } catch (DomainException) {
        }

        $this->assertSame(2_000_000 - 500_000, $this->folioBalance());
        Http::assertSentCount(2); // session + one capture
    }

    public function test_capture_above_authorized_amount_is_rejected_before_calling_xendit(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->authorizedHold(1_000_000);

        $this->expectException(DomainException::class);

        try {
            $this->holds->capture($tx, 1_000_001, $this->staff->id);
        } finally {
            Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/capture'));
            $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $tx->fresh()->status);
        }
    }

    public function test_expired_authorization_cannot_be_captured(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->authorizedHold();

        $this->travel(8)->days();

        $this->expectException(DomainException::class);
        $this->holds->capture($tx->fresh(), 500_000, $this->staff->id);
    }

    public function test_failed_capture_keeps_hold_authorized_and_folio_untouched(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit([
            'api.xendit.co/v3/payments/*/capture' => Http::response(['error_code' => 'ISSUER_UNAVAILABLE', 'message' => 'Issuer unavailable'], 503),
        ]);
        $tx = $this->authorizedHold();

        try {
            $this->holds->capture($tx, 500_000, $this->staff->id);
            $this->fail('Capture must surface the Xendit failure.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $tx->fresh()->status);
        $this->assertSame(0, $tx->fresh()->captured_amount_minor);
        $this->assertSame(2_000_000, $this->folioBalance());
    }

    public function test_release_voids_authorization_without_folio_entries(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->authorizedHold();

        $tx = $this->holds->release($tx, $this->staff->id);

        $this->assertSame(PaymentTransaction::STATUS_CANCELED, $tx->status);
        $this->assertNotNull($tx->canceled_at);
        $this->assertSame(2_000_000, $this->folioBalance());
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.xendit.co/v3/payments/' . self::PAYMENT_ID . '/cancel');

        $this->expectException(DomainException::class);
        $this->holds->capture($tx, 100_000, $this->staff->id);
    }

    public function test_partial_refund_is_tracked_and_posted_to_folio_when_it_succeeds(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->holds->capture($this->authorizedHold(), 750_000, $this->staff->id);

        $refund = $this->holds->refund($tx, 250_000, 'Minibar charge disputed', $this->staff->id);

        $this->assertSame(PaymentRefund::STATUS_PENDING, $refund->status);
        $this->assertSame('rfd-50d758bc-e352-46fc-aa5d-82b69d2fe35a', $refund->provider_refund_id);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.xendit.co/refunds'
            && $request['payment_request_id'] === self::PAYMENT_REQUEST_ID
            && (int) $request['amount'] === 250_000
            && $request['currency'] === 'IDR'
            && $request['reason'] === 'REQUESTED_BY_CUSTOMER'
            && $request['reference_id'] === $refund->reference_id
            && $request->hasHeader('Idempotency-key'));

        // Money only leaves the folio once Xendit confirms the refund.
        $this->assertSame(2_000_000 - 750_000, $this->folioBalance());

        $this->holds->markRefundSucceeded($refund);
        $this->holds->markRefundSucceeded($refund->fresh()); // idempotent

        $tx->refresh();
        $this->assertSame(250_000, $tx->refunded_amount_minor);
        $this->assertSame(PaymentTransaction::STATUS_PARTIALLY_REFUNDED, $tx->status);
        $this->assertSame(2_000_000 - 750_000 + 250_000, $this->folioBalance());
        $this->assertSame(1, FolioEntry::withoutGlobalScopes()->where('folio_id', $this->folio->id)->where('entry_type', 'refund_online')->count());
    }

    public function test_refunds_cannot_exceed_captured_amount_including_pending_ones(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->holds->capture($this->authorizedHold(), 750_000, $this->staff->id);

        $this->holds->refund($tx, 500_000, 'Early departure', $this->staff->id);

        $this->expectException(DomainException::class);
        $this->holds->refund($tx->fresh(), 250_001, 'Second refund', $this->staff->id);
    }

    public function test_failed_refund_frees_the_amount_again(): void
    {
        $this->useSandboxGateway();
        $this->fakeXendit();
        $tx = $this->holds->capture($this->authorizedHold(), 750_000, $this->staff->id);

        $refund = $this->holds->refund($tx, 750_000, 'Full refund', $this->staff->id);
        $this->holds->markRefundFailed($refund, 'INSUFFICIENT_BALANCE');

        $this->assertSame(PaymentRefund::STATUS_FAILED, $refund->fresh()->status);
        $this->assertSame(2_000_000 - 750_000, $this->folioBalance());

        $retry = $this->holds->refund($tx->fresh(), 750_000, 'Retry full refund', $this->staff->id);
        $this->holds->markRefundSucceeded($retry);

        $this->assertSame(PaymentTransaction::STATUS_REFUNDED, $tx->fresh()->status);
        $this->assertSame(2_000_000, $this->folioBalance());
    }

    public function test_simulated_mode_runs_the_full_flow_without_http(): void
    {
        PropertyPaymentGateway::withoutGlobalScopes()->create([
            'tenant_id' => $this->property->tenant_id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => 'simulated',
            'is_active' => true,
        ]);
        Http::fake();

        $tx = $this->authorizedHold(1_000_000);
        $this->assertStringStartsWith('ps-sim-', (string) $tx->provider_session_id);

        $tx = $this->holds->capture($tx, 400_000, $this->staff->id);
        $refund = $this->holds->refund($tx, 100_000, 'Simulated refund', $this->staff->id);

        $this->assertSame(PaymentRefund::STATUS_SUCCEEDED, $refund->status);
        $this->assertSame(2_000_000 - 400_000 + 100_000, $this->folioBalance());
        Http::assertNothingSent();
    }

    public function test_hold_amount_must_be_positive_and_folio_must_be_open(): void
    {
        try {
            $this->holds->requestHold($this->folio, 0);
            $this->fail('Zero hold must be rejected.');
        } catch (DomainException) {
        }

        Folio::withoutGlobalScopes()->whereKey($this->folio->id)->update(['status' => 'closed']);

        $this->expectException(DomainException::class);
        $this->holds->requestHold($this->folio->fresh(), 100_000);
    }
}
