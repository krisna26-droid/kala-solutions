<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\PaymentTransaction;

/**
 * Local demos and QA without gateway keys: a simulated payment link points at a local checkout
 * page where the payment can be settled or left to expire. Only when PAYMENTS_LOCAL_CHECKOUT is on,
 * and never in production, whatever the setting says.
 */
final class LocalCheckout
{
    public static function enabled(): bool
    {
        return (bool) config('services.payments.local_checkout', false) && ! app()->isProduction();
    }

    public static function urlFor(PaymentTransaction $transaction): string
    {
        return url('/payments/simulated/' . rawurlencode($transaction->external_reference));
    }

    /** True only for a link the local checkout itself made, while it is enabled. */
    public static function owns(PaymentTransaction $transaction): bool
    {
        return self::enabled() && hash_equals(self::urlFor($transaction), (string) $transaction->checkout_url);
    }
}
