<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Keys
    |--------------------------------------------------------------------------
    |
    | The secret key (cp_test_sk_... for sandbox, cp_live_sk_... for live) and the
    | callback secret (cp_test_whsec_... or cp_live_whsec_...) from the CoolPay
    | Dashboard, Integrasi. Keep both in .env only.
    |
    */

    'secret_key' => env('COOLPAY_SECRET_KEY'),

    'callback_secret' => env('COOLPAY_CALLBACK_SECRET'),

    /*
    | Optional: when set, a callback whose merchant_code differs is refused.
    */

    'merchant_code' => env('COOLPAY_MERCHANT_CODE'),

    /*
    |--------------------------------------------------------------------------
    | Endpoints and HTTP
    |--------------------------------------------------------------------------
    |
    | api_base: the Merchant API (sandbox and live share it; the key decides).
    | js_base: where the popup script /v1/coolpay.js is loaded from.
    |
    */

    'api_base' => env('COOLPAY_API_BASE', 'https://api.coolpay.id'),

    'js_base' => env('COOLPAY_JS_BASE', 'https://coolpay.id'),

    'timeout' => env('COOLPAY_TIMEOUT', 30),

    'connect_timeout' => env('COOLPAY_CONNECT_TIMEOUT', 10),

    'max_retries' => env('COOLPAY_MAX_RETRIES', 2),

    /*
    |--------------------------------------------------------------------------
    | Callback route
    |--------------------------------------------------------------------------
    |
    | The package registers POST {path} outside the "web" middleware group, so it
    | needs no CSRF token. Set this URL as the callback URL in the Dashboard.
    |
    | dedupe_ttl: seconds a (reference, status) pair is remembered, so a repeated
    | callback does not fire the listeners twice. cache_store: null for the default.
    |
    */

    'callback' => [
        'enabled' => env('COOLPAY_CALLBACK_ENABLED', true),
        'path' => env('COOLPAY_CALLBACK_PATH', '/coolpay/callback'),
        'middleware' => [],
        'dedupe_ttl' => env('COOLPAY_CALLBACK_DEDUPE_TTL', 604800),
        'cache_store' => env('COOLPAY_CACHE_STORE'),
    ],

];
