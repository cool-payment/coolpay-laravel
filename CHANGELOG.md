# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-16

### Added

- Support for Laravel 12 and 13 on PHP 8.2 or newer (Laravel 13 needs PHP 8.3). Applications on older
  Laravel versions can use coolpay-id/coolpay-php directly.

- `CoolPayServiceProvider` with package auto-discovery and a publishable `config/coolpay.php`
  (`COOLPAY_SECRET_KEY`, `COOLPAY_CALLBACK_SECRET`, `COOLPAY_MERCHANT_CODE`, `COOLPAY_API_BASE`,
  `COOLPAY_JS_BASE`, timeouts, retries, and the callback route settings).
- `CoolPay\Client` bound as a singleton (alias `coolpay`) and the `CoolPay` facade; requests carry
  the User-Agent `CoolPay-Laravel/1.0.0 (Laravel x; PHP y)`.
- Callback route `POST /coolpay/callback` outside the `web` group: verifies the signature on the raw
  body (401), refuses malformed bodies and a foreign `merchant_code` (400), dispatches
  `PaymentSucceeded`, `PaymentFailed`, or `PaymentExpired` (all extending `CallbackReceived`), and
  answers 200. A repeated callback for the same (reference, status) is suppressed through the cache;
  a listener that throws answers 500 and lets CoolPay's retry fire the listeners again.
- `coolpay.signature` middleware for applications with their own callback route.
- Blade `@coolpayScripts` and the anonymous component `<x-coolpay::pay-button>` that opens the
  CoolPay popup and goes to `success-url` after the buyer closes it.
- `php artisan coolpay:check`, which lists the payment methods without printing the key.
