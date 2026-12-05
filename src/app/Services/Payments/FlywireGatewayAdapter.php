<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use Illuminate\Support\Str;

class FlywireGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return 'flywire';
    }

    public function createPaymentLink(PaymentTransaction $transaction, array $customer = []): array
    {
        $paymentId = 'FW-' . Str::upper(Str::random(12));

        return [
            'provider_payment_id' => $paymentId,
            'checkout_url' => "https://pay.flywire.com/checkout/{$paymentId}",
            'expires_at' => now()->addHours(48),
        ];
    }

    public function verifyWebhookSignature(string $rawPayload, array $headers): bool
    {
        $secret = (string) config('services.flywire.webhook_secret', 'kala-flywire-dev-secret');
        $normalized = array_change_key_case($headers, CASE_LOWER);
        $receivedSig = (string) ($normalized['x-flywire-signature'] ?? '');

        if ($secret === '' || $receivedSig === '') {
            return false;
        }

        $computed = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($computed, $receivedSig);
    }

    public function verifyWebhookSignatureWithSecret(string $rawPayload, array $headers, ?string $overrideSecret): bool
    {
        if ($overrideSecret === null || $overrideSecret === '') {
            return $this->verifyWebhookSignature($rawPayload, $headers);
        }

        $normalized = array_change_key_case($headers, CASE_LOWER);
        $received = (string) ($normalized['x-flywire-signature'] ?? '');
        $expected = hash_hmac('sha256', $rawPayload, $overrideSecret);

        return $received !== '' && hash_equals($expected, $received);
    }
}
