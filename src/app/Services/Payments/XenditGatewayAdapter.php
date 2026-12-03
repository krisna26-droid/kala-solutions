<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use Illuminate\Support\Str;

class XenditGatewayAdapter implements PaymentGatewayInterface
{
    public function provider(): string
    {
        return 'xendit';
    }

    public function createPaymentLink(PaymentTransaction $transaction, array $customer = []): array
    {
        $invoiceId = 'xnd_inv_' . Str::lower(Str::random(16));

        return [
            'provider_payment_id' => $invoiceId,
            'checkout_url' => "https://checkout.xendit.co/web/{$invoiceId}",
            'expires_at' => now()->addHours(24),
        ];
    }

    public function verifyWebhookSignature(string $rawPayload, array $headers): bool
    {
        $expectedToken = (string) config('services.xendit.webhook_token', 'kala-xendit-dev-token');
        $normalized = array_change_key_case($headers, CASE_LOWER);
        $receivedToken = (string) ($normalized['x-callback-token'] ?? '');

        return $expectedToken !== '' && hash_equals($expectedToken, $receivedToken);
    }
}
