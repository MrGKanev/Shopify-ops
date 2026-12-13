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
            'webhook_url' => env('SLACK_NOTIFICATION_WEBHOOK_URL'),
        ],
    ],

    'discord' => [
        'notifications' => [
            'webhook_url' => env('DISCORD_NOTIFICATION_WEBHOOK_URL'),
        ],
    ],

    'metrics' => [
        'token' => env('METRICS_SCRAPE_TOKEN'),
    ],

    'shopify' => [
        'catalog_archive_stores' => env('SHOPIFY_CATALOG_ARCHIVE_STORES', ''),
        'store' => env('SHOPIFY_STORE'),
        'access_token' => env('SHOPIFY_ACCESS_TOKEN'),
    ],

    'shipstation' => [
        'api_key' => env('SS_API_KEY'),
        'api_secret' => env('SS_API_SECRET'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
        'allowed_domains' => env('GOOGLE_ALLOWED_DOMAINS', ''),
        'login_only' => env('GOOGLE_LOGIN_ONLY', false),
    ],

];
