<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;

interface PaymentGatewayInterface
{
    public function provider(): string;

    /**
     * @param  array<string, mixed>  $customer
     * @return array{provider_payment_id: string, checkout_url: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function createPaymentLink(PaymentTransaction $transaction, array $customer = []): array;

    /**
     * @param  array<string, string>  $headers
     */
    public function verifyWebhookSignature(string $rawPayload, array $headers): bool;
}
