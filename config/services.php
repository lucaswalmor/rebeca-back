<?php

return [

    'admin_seed' => [
        'enabled' => env('RUN_ADMIN_USER_SEEDER', false),
        'email' => env('ADMIN_SEED_EMAIL'),
        'password' => env('ADMIN_SEED_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'infinitepay' => [
        'handle' => env('INFINITEPAY_HANDLE', 'rehantunes06'),
        'frontend_url' => env('FRONTEND_URL', 'https://www.becalima007.com.br'),
        'webhook_url' => env(
            'INFINITEPAY_WEBHOOK_URL',
            'https://api.becalima007.com.br/api/webhooks/infinitepay'
        ),
        'links_url' => env('INFINITEPAY_LINKS_URL', 'https://api.checkout.infinitepay.io/links'),
        'payment_check_url' => env('INFINITEPAY_PAYMENT_CHECK_URL', 'https://api.checkout.infinitepay.io/payment_check'),
    ],

    'livekit' => [
        'url' => env('LIVEKIT_URL', ''),
        'api_url' => env('LIVEKIT_API_URL', ''),
        'api_key' => env('LIVEKIT_API_KEY', ''),
        'api_secret' => env('LIVEKIT_API_SECRET', ''),
    ],

];
