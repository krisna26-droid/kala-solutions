<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

/**
 * 2FA is mandatory for platform admins: tests acting as one must enroll them first.
 */
trait EnablesTwoFactor
{
    /** Enrolls the user directly and returns the TOTP secret. */
    protected function enableTwoFactor(User $user): string
    {
        $secret = app(Google2FA::class)->generateSecretKey(32);

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => null,
        ])->save();

        return $secret;
    }

    protected function currentTotp(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }
}
