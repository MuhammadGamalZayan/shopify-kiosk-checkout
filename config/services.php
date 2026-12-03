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

    /*
    | Shopify app (Dev Dashboard). The client secret signs every
    | App Proxy request; it must only ever live in .env, never in the theme.
    */
    'shopify' => [
        'shop_domain' => env('SHOPIFY_SHOP_DOMAIN'),
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
        'api_version' => env('SHOPIFY_API_VERSION', '2026-10'),
        // Optional: a long-lived offline Admin token (from a one-time OAuth install).
        // When empty, a 24h token is requested with the client credentials grant.
        'admin_access_token' => env('SHOPIFY_ADMIN_ACCESS_TOKEN'),
        // Storefront API private token (Headless channel or the app's storefront access).
        // Used server-side only, to let Shopify price the cart with discounts. Never in the theme.
        'storefront_private_token' => env('SHOPIFY_STOREFRONT_PRIVATE_TOKEN'),
    ],

    /*
    | Paymob Accept — card machine (POS terminal) payments, made server-side only
    | so the API key never reaches a browser. The key lives in .env only and should be
    | rotated in the Paymob dashboard if it was ever exposed.
    */
    'paymob' => [
        'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
        'api_key' => env('PAYMOB_API_KEY'),
    ],

    /*
    | Community Ads SMS gateway (SOAP 1.2). URL, account and sender come from .env.
    | SMS is skipped when the username is empty (e.g. on a developer machine).
    */
    'sms' => [
        // The gateway's public endpoint (also when SMS_SOAP_URL is left empty in .env).
        'url' => env('SMS_SOAP_URL') ?: 'https://app.community-ads.com/SendSMSService/SMSSender.asmx',
        'username' => env('SMS_USERNAME'),
        'password' => env('SMS_PASSWORD'),
        'sender' => env('SMS_SENDER'),
        'language' => env('SMS_LANGUAGE', 'E'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
