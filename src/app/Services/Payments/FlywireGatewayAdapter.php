<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\PropertyPaymentGateway;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class FlywireGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return 'flywire';
    }

    public function createPaymentLink(PaymentTransaction $transaction, array $customer = []): array
    {
        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $transaction->property_id)
            ->where('provider', 'flywire')
            ->where('is_active', true)
            ->first();

        $mode = $gateway?->mode;
        $apiKey = trim((string) ($gateway?->secret_key_encrypted ?: config('services.flywire.api_key', '')));

        // Safe simulation fallback if property explicitly uses simulated mode or no API key is configured
        if ($mode === 'simulated' || $apiKey === '') {
            $paymentId = 'FW-' . Str::upper(Str::random(12));

            return [
                'provider_payment_id' => $paymentId,
                'checkout_url' => LocalCheckout::enabled() ? LocalCheckout::urlFor($transaction) : "https://pay.flywire.com/checkout/{$paymentId}",
                'expires_at' => now()->addHours(48),
            ];
        }

        $baseUrl = rtrim((string) ($gateway?->base_url ?: config('services.flywire.base_url', 'https://payment-api.flywire.com')), '/');
        $portalCode = (string) config('services.flywire.portal_code', '');

        $nameParts = preg_split('/\s+/', trim((string) ($customer['name'] ?? 'Guest')), 2);
        $firstName = $nameParts[0] ?? 'Guest';
        $lastName = $nameParts[1] ?? 'Traveler';

        $payload = array_filter([
            'recipient_id' => $portalCode !== '' ? $portalCode : null,
            'external_reference' => $transaction->external_reference,
            'amount' => (int) $transaction->amount_minor,
            'currency' => strtoupper($transaction->currency ?: 'USD'),
            'payer' => array_filter([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $customer['email'] ?? null,
            ]),
        ], static fn ($v) => $v !== null && $v !== '');

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(15)
            ->post("{$baseUrl}/payments/v1/payment_requests", $payload);

        if ($response->failed()) {
            $message = (string) ($response->json('message') ?? $response->body());
            throw new DomainException("Flywire payment request failed ({$response->status()}): {$message}");
        }

        $data = $response->json();
        $paymentId = (string) ($data['id'] ?? $data['payment_id'] ?? '');
        $checkoutUrl = (string) ($data['checkout_url'] ?? $data['url'] ?? '');

        if ($paymentId === '' || $checkoutUrl === '') {
            throw new DomainException('Flywire API returned an incomplete payment request response.');
        }

        return [
            'provider_payment_id' => $paymentId,
            'checkout_url' => $checkoutUrl,
            'expires_at' => ! empty($data['expires_at'])
                ? Carbon::parse($data['expires_at'])
                : now()->addHours(48),
        ];
    }

    /**
     * Flywire has no API here to withdraw a payment request, so a live one must be closed in the
     * Flywire portal; the caller reports it to staff. Simulated requests have nothing to close.
     */
    public function expirePaymentLink(PaymentTransaction $transaction): void
    {
        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $transaction->property_id)
            ->where('provider', 'flywire')
            ->where('is_active', true)
            ->first();

        $apiKey = trim((string) ($gateway?->secret_key_encrypted ?: config('services.flywire.api_key', '')));

        if ($gateway?->mode === 'simulated' || $apiKey === '') {
            return;
        }

        throw new DomainException("Flywire payment request {$transaction->external_reference} must be cancelled in the Flywire portal.");
    }

    public function verifyWebhookSignature(string $rawPayload, array $headers): bool
    {
        return $this->verifyWebhookSignatureWithSecret($rawPayload, $headers, null);
    }

    public function verifyWebhookSignatureWithSecret(string $rawPayload, array $headers, ?string $overrideSecret): bool
    {
        $secret = ($overrideSecret !== null && $overrideSecret !== '')
            ? $overrideSecret
            : (string) config('services.flywire.webhook_secret', '');

        $normalized = array_change_key_case($headers, CASE_LOWER);
        $receivedSig = (string) ($normalized['x-flywire-signature'] ?? '');

        if ($secret === '' || $receivedSig === '') {
            return false;
        }

        $computed = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($computed, $receivedSig);
    }
}
