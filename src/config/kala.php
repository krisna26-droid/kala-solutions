<?php

declare(strict_types=1);

return [
    'blind_index_master_key' => env('BLIND_INDEX_MASTER_KEY', ''),
    'inventory_horizon_months' => 18,
    'default_locale' => 'id',

    // Abuse protection (see App\Providers\AppServiceProvider and Auth\LoginController).
    'rate_limits' => [
        'login_attempts_per_account' => (int) env('KALA_LOGIN_MAX_ATTEMPTS', 5),
        'login_lockout_seconds' => (int) env('KALA_LOGIN_LOCKOUT_SECONDS', 60),
        'login_per_ip_per_minute' => (int) env('KALA_LOGIN_PER_IP_PER_MINUTE', 30),
        'public_booking_per_minute' => (int) env('KALA_PUBLIC_BOOKING_PER_MINUTE', 60),
        'public_checkout_per_10_minutes' => (int) env('KALA_PUBLIC_CHECKOUT_PER_10_MINUTES', 5),
        'webhooks_per_minute' => (int) env('KALA_WEBHOOKS_PER_MINUTE', 300),
    ],

    // TOTP two-factor authentication (see App\Services\Auth\TwoFactorAuthenticationService).
    'two_factor' => [
        'required_for_platform_admins' => (bool) env('KALA_2FA_REQUIRED_FOR_ADMINS', true),
        'issuer' => env('KALA_2FA_ISSUER', 'Kala Solutions PMS'),
        // Accepted clock drift, in 30-second steps either side of "now".
        'window' => (int) env('KALA_2FA_WINDOW', 1),
        'recovery_codes' => 8,
        'max_attempts' => (int) env('KALA_2FA_MAX_ATTEMPTS', 5),
        'lockout_seconds' => (int) env('KALA_2FA_LOCKOUT_SECONDS', 300),
        // How long a password-verified login may wait for its second factor.
        'pending_login_ttl_seconds' => (int) env('KALA_2FA_PENDING_LOGIN_TTL', 300),
    ],
];
