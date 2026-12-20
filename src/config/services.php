<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],


    'xendit' => [
        'secret_key' => env('XENDIT_SECRET_KEY', ''),
        'base_url' => env('XENDIT_BASE_URL', 'https://api.xendit.co'),
        // No default on purpose: webhooks fail closed when no token is configured.
        'webhook_token' => env('XENDIT_WEBHOOK_TOKEN'),
        'success_redirect_url' => env('XENDIT_SUCCESS_REDIRECT_URL'),
        'failure_redirect_url' => env('XENDIT_FAILURE_REDIRECT_URL'),
    ],

    // Local demos and QA only: simulated payment links open a local checkout page. Ignored in production.
    'payments' => [
        'local_checkout' => (bool) env('PAYMENTS_LOCAL_CHECKOUT', false),
    ],

    'flywire' => [
        'api_key' => env('FLYWIRE_API_KEY', ''),
        'base_url' => env('FLYWIRE_BASE_URL', 'https://payment-api.flywire.com'),
        'portal_code' => env('FLYWIRE_PORTAL_CODE', ''),
        // No default on purpose: webhooks fail closed when no secret is configured.
        'webhook_secret' => env('FLYWIRE_WEBHOOK_SECRET'),
    ],

];
