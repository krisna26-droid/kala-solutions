<?php

namespace App\Services\Payments;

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
                'checkout_url' => "https://checkout.xendit.co/web/{$invoiceId}",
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

    public function verifyWebhookSignature(string $rawPayload, array $headers): bool
    {
        return $this->verifyWebhookSignatureWithSecret($rawPayload, $headers, null);
    }

    public function verifyWebhookSignatureWithSecret(string $rawPayload, array $headers, ?string $overrideToken): bool
    {
        $expectedToken = ($overrideToken !== null && $overrideToken !== '')
            ? $overrideToken
            : (string) config('services.xendit.webhook_token', 'kala-xendit-dev-token');

        $normalized = array_change_key_case($headers, CASE_LOWER);
        $receivedToken = (string) ($normalized['x-callback-token'] ?? '');

        return $expectedToken !== '' && hash_equals($expectedToken, $receivedToken);
    }
}
