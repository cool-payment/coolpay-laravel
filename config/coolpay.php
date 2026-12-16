<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Keys
    |--------------------------------------------------------------------------
    |
    | The secret key (cp_test_sk_... for sandbox, cp_live_sk_... for live) and the
    | callback secret of the same mode (cp_test_whsec_... or cp_live_whsec_...)
    | from the CoolPay Dashboard, Integrasi. Keep them in .env only.
    |
    | callback_secret_other_mode (optional, recommended): the callback secret of
    | the other mode. Sandbox and live share one callback URL and one ordered
    | delivery queue, so a callback of the mode you are not using must be
    | answered 200 (ignored), not 401: a refused callback is retried for about an
    | hour and holds every later one. With this secret such callbacks verify and
    | are ignored without firing events.
    |
    */

    'secret_key' => env('COOLPAY_SECRET_KEY'),

    'callback_secret' => env('COOLPAY_CALLBACK_SECRET'),

    'callback_secret_other_mode' => env('COOLPAY_CALLBACK_SECRET_OTHER_MODE'),

    /*
    | Optional and informational: your merchant code (MRC-...). A verified
    | callback whose merchant_code differs is logged as a warning and still
    | applied: the signature already proves it was sent for your secret, and
    | a typo here must never drop a payment. coolpay:check prints it.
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
