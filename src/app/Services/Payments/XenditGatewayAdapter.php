<?php

namespace App\Services\Payments;

use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\PropertyPaymentGateway;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class XenditGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return 'xendit';
    }

    public function createPaymentLink(PaymentTransaction $transaction, array $customer = []): array
    {
        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $transaction->property_id)
            ->where('provider', 'xendit')
            ->where('is_active', true)
            ->first();

        $mode = $gateway?->mode;
        $secretKey = trim((string) ($gateway?->secret_key_encrypted ?: config('services.xendit.secret_key', '')));

        // Safe simulation mode if property explicitly uses simulated mode or no API secret is set
        if ($mode === 'simulated' || $secretKey === '') {
            $invoiceId = 'xnd_inv_' . Str::lower(Str::random(16));

            return [
                'provider_payment_id' => $invoiceId,
                'checkout_url' => LocalCheckout::enabled() ? LocalCheckout::urlFor($transaction) : "https://checkout.xendit.co/web/{$invoiceId}",
                'expires_at' => now()->addHours(24),
            ];
        }

        $baseUrl = rtrim((string) ($gateway?->base_url ?: config('services.xendit.base_url', 'https://api.xendit.co')), '/');

        $payload = array_filter([
            'external_id' => $transaction->external_reference,
            'amount' => (int) $transaction->amount_minor,
            'currency' => strtoupper($transaction->currency ?: 'IDR'),
            'description' => "Folio Payment {$transaction->external_reference}",
            'invoice_duration' => 86400,
            'payer_email' => $customer['email'] ?? null,
            'customer' => ! empty($customer['name']) ? array_filter([
                'given_names' => $customer['name'],
                'email' => $customer['email'] ?? null,
            ]) : null,
            'success_redirect_url' => config('services.xendit.success_redirect_url'),
            'failure_redirect_url' => config('services.xendit.failure_redirect_url'),
        ], static fn ($v) => $v !== null && $v !== '');

        $response = Http::withBasicAuth($secretKey, '')
            ->acceptJson()
            ->timeout(15)
            ->post("{$baseUrl}/v2/invoices", $payload);

        if ($response->failed()) {
            $message = (string) ($response->json('message') ?? $response->body());
            throw new DomainException("Xendit invoice creation failed ({$response->status()}): {$message}");
        }

        $data = $response->json();
        if (empty($data['id']) || empty($data['invoice_url'])) {
            throw new DomainException('Xendit API returned an incomplete invoice response.');
        }

        return [
            'provider_payment_id' => (string) $data['id'],
            'checkout_url' => (string) $data['invoice_url'],
            'expires_at' => ! empty($data['expiry_date'])
                ? Carbon::parse($data['expiry_date'])
                : now()->addHours(24),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Card holds (Payment Sessions + Payments API v3, manual capture)
    |--------------------------------------------------------------------------
    | Each method returns a simulated response when the property's gateway is explicitly
    | "simulated" (or, outside production, when no credentials exist). In production a
    | missing credential is an error: a fake hold must never look like a real one.
    */

    private const PAYMENTS_API_VERSION = '2024-11-11';

    /**
     * @param  array<string, mixed>  $customer
     * @return array{session_id: string, checkout_url: string, expires_at: Carbon}
     */
    /** Expires the invoice at Xendit (legacy Invoice API), the counterpart of createPaymentLink. */
    public function expirePaymentLink(PaymentTransaction $transaction): void
    {
        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $transaction->property_id)
            ->where('provider', 'xendit')
            ->where('is_active', true)
            ->first();

        $secretKey = trim((string) ($gateway?->secret_key_encrypted ?: config('services.xendit.secret_key', '')));

        // Same rule as createPaymentLink: a simulated link never existed at Xendit.
        if ($gateway?->mode === 'simulated' || $secretKey === '') {
            return;
        }

        $invoiceId = trim((string) $transaction->provider_payment_id);
        if ($invoiceId === '') {
            throw new DomainException("Xendit invoice id is missing for {$transaction->external_reference}.");
        }

        $this->send(
            [
                'secret' => $secretKey,
                'base_url' => rtrim((string) ($gateway?->base_url ?: config('services.xendit.base_url', 'https://api.xendit.co')), '/'),
            ],
            'post',
            '/invoices/' . rawurlencode($invoiceId) . '/expire!',
            [],
            'Xendit expire invoice',
            null,
            false,
        );
    }

    public function createHoldSession(PaymentTransaction $transaction, array $customer = []): array
    {
        $credentials = $this->holdCredentials($transaction);

        if ($credentials === null) {
            $sessionId = 'ps-sim-' . Str::lower(Str::random(20));

            return [
                'session_id' => $sessionId,
                'checkout_url' => "https://checkout-staging.xendit.co/sessions/{$sessionId}",
                'expires_at' => now()->addMinutes(30),
            ];
        }

        $payload = array_filter([
            'reference_id' => $transaction->external_reference,
            'session_type' => 'PAY',
            'mode' => 'PAYMENT_LINK',
            'capture_method' => 'MANUAL',
            'amount' => (int) $transaction->amount_minor,
            'currency' => strtoupper((string) $transaction->currency),
            'country' => 'ID',
            'allowed_payment_channels' => ['CARDS'],
            'description' => 'Card hold ' . $transaction->external_reference,
            'customer' => ! empty($customer['name']) ? array_filter([
                'reference_id' => $transaction->external_reference,
                'type' => 'INDIVIDUAL',
                'email' => $customer['email'] ?? null,
                'individual_detail' => ['given_names' => (string) $customer['name']],
            ]) : null,
            'success_return_url' => config('services.xendit.success_redirect_url'),
            'cancel_return_url' => config('services.xendit.failure_redirect_url'),
            'metadata' => ['kala_reference' => $transaction->external_reference, 'purpose' => (string) $transaction->purpose],
        ], static fn ($v) => $v !== null && $v !== '');

        $data = $this->send($credentials, 'post', '/sessions', $payload, 'Xendit card hold session', null, false);

        if (empty($data['payment_session_id']) || empty($data['payment_link_url'])) {
            throw new DomainException('Xendit returned an incomplete payment session response.');
        }

        return [
            'session_id' => (string) $data['payment_session_id'],
            'checkout_url' => (string) $data['payment_link_url'],
            'expires_at' => ! empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : now()->addMinutes(30),
        ];
    }

    /** @return array{status: string} */
    public function captureAuthorization(PaymentTransaction $transaction, int $amountMinor): array
    {
        $credentials = $this->holdCredentials($transaction);

        if ($credentials === null) {
            return ['status' => 'SUCCEEDED'];
        }

        $paymentId = $this->paymentId($transaction);
        $data = $this->send(
            $credentials,
            'post',
            "/v3/payments/{$paymentId}/capture",
            ['capture_amount' => $amountMinor],
            'Xendit capture',
            'capture-' . $transaction->external_reference,
        );

        $status = strtoupper((string) ($data['status'] ?? ''));

        if (in_array($status, ['FAILED', 'CANCELED', 'EXPIRED'], true)) {
            throw new DomainException("Xendit capture was not successful (status {$status}).");
        }

        return ['status' => $status !== '' ? $status : 'SUCCEEDED'];
    }

    /** @return array{status: string} */
    public function cancelAuthorization(PaymentTransaction $transaction): array
    {
        $credentials = $this->holdCredentials($transaction);

        if ($credentials === null) {
            return ['status' => 'CANCELED'];
        }

        $paymentId = $this->paymentId($transaction);
        $data = $this->send($credentials, 'post', "/v3/payments/{$paymentId}/cancel", [], 'Xendit cancel authorization', 'cancel-' . $transaction->external_reference);

        return ['status' => strtoupper((string) ($data['status'] ?? 'CANCELED'))];
    }

    /** @return array{provider_refund_id: string, status: string} */
    public function createRefund(PaymentTransaction $transaction, PaymentRefund $refund): array
    {
        $credentials = $this->holdCredentials($transaction);

        if ($credentials === null) {
            return ['provider_refund_id' => 'rfd-sim-' . Str::lower(Str::random(20)), 'status' => 'SUCCEEDED'];
        }

        if (blank($transaction->provider_payment_request_id)) {
            throw new DomainException('Refunds are only supported for payments made through Xendit Payments API v3.');
        }

        $data = $this->send($credentials, 'post', '/refunds', [
            'reference_id' => $refund->reference_id,
            'payment_request_id' => $transaction->provider_payment_request_id,
            'currency' => strtoupper((string) $refund->currency),
            'amount' => (int) $refund->amount_minor,
            'reason' => 'REQUESTED_BY_CUSTOMER',
            'metadata' => ['kala_reason' => Str::limit($refund->reason, 450, '')],
        ], 'Xendit refund', $refund->reference_id, false);

        if (empty($data['id'])) {
            throw new DomainException('Xendit returned an incomplete refund response.');
        }

        return [
            'provider_refund_id' => (string) $data['id'],
            'status' => strtoupper((string) ($data['status'] ?? 'PENDING')),
        ];
    }

    /** @return array{secret: string, base_url: string}|null null = simulated */
    private function holdCredentials(PaymentTransaction $transaction): ?array
    {
        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $transaction->property_id)
            ->where('provider', 'xendit')
            ->where('is_active', true)
            ->first();

        if ($gateway?->mode === 'simulated') {
            return null;
        }

        $secret = trim((string) ($gateway?->secret_key_encrypted ?: config('services.xendit.secret_key', '')));

        if ($secret === '') {
            if (app()->environment('production')) {
                throw new DomainException('Xendit is not configured for this property.');
            }

            return null;
        }

        return [
            'secret' => $secret,
            'base_url' => rtrim((string) ($gateway?->base_url ?: config('services.xendit.base_url', 'https://api.xendit.co')), '/'),
        ];
    }

    private function paymentId(PaymentTransaction $transaction): string
    {
        $paymentId = (string) $transaction->provider_payment_id;

        if (! str_starts_with($paymentId, 'py-')) {
            throw new DomainException('This transaction has no authorized Xendit payment to act on.');
        }

        return $paymentId;
    }

    /**
     * @param  array{secret: string, base_url: string}  $credentials
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(array $credentials, string $method, string $path, array $payload, string $operation, ?string $idempotencyKey, bool $paymentsApi = true): array
    {
        $headers = $paymentsApi ? ['api-version' => self::PAYMENTS_API_VERSION] : [];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-key'] = $idempotencyKey;
        }

        $request = Http::withBasicAuth($credentials['secret'], '')
            ->acceptJson()
            ->withHeaders($headers)
            ->timeout(20);

        $response = $payload === []
            ? $request->send(strtoupper($method), $credentials['base_url'] . $path)
            : $request->{$method}($credentials['base_url'] . $path, $payload);

        if ($response->failed()) {
            $code = (string) ($response->json('error_code') ?? '');
            $message = (string) ($response->json('message') ?? $response->body());
            throw new DomainException(trim("{$operation} failed ({$response->status()}) {$code}: {$message}"));
        }

        return (array) $response->json();
    }

    public function verifyWebhookSignature(string $rawPayload, array $headers): bool
    {
        return $this->verifyWebhookSignatureWithSecret($rawPayload, $headers, null);
    }

    public function verifyWebhookSignatureWithSecret(string $rawPayload, array $headers, ?string $overrideToken): bool
    {
        $expectedToken = ($overrideToken !== null && $overrideToken !== '')
            ? $overrideToken
            : (string) config('services.xendit.webhook_token', '');

        $normalized = array_change_key_case($headers, CASE_LOWER);
        $receivedToken = (string) ($normalized['x-callback-token'] ?? '');

        return $expectedToken !== '' && hash_equals($expectedToken, $receivedToken);
    }
}
