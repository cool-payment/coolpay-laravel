# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses
[Semantic Versioning](https://semver.org/).

## [1.0.1] - 2026-12-20

### Changed

- The Composer package is now `cool-payment/coolpay-laravel` and requires `cool-payment/coolpay-php`, after the
  GitHub organization. The code is the same as 1.0.0; the old name `coolpay-id/coolpay-laravel` was never
  published.

## [1.0.0] - 2026-12-19

### Added

- Support for Laravel 12 and 13 on PHP 8.2 or newer (Laravel 13 needs PHP 8.3). Applications on older
  Laravel versions can use coolpay-id/coolpay-php directly.

- `CoolPayServiceProvider` with package auto-discovery and a publishable `config/coolpay.php`
  (`COOLPAY_SECRET_KEY`, `COOLPAY_CALLBACK_SECRET`, `COOLPAY_CALLBACK_SECRET_OTHER_MODE`,
  `COOLPAY_MERCHANT_CODE`, `COOLPAY_API_BASE`,
  `COOLPAY_JS_BASE`, timeouts, retries, and the callback route settings).
- `CoolPay\Client` bound as a singleton (alias `coolpay`) and the `CoolPay` facade; requests carry
  the User-Agent `CoolPay-Laravel/1.0.0 (Laravel x; PHP y)`.
- Callback route `POST /coolpay/callback` outside the `web` group: verifies the signature on the raw
  body against the callback secret and the optional other mode's secret (401 when none verifies,
  400 for a malformed body), dispatches `PaymentSucceeded`, `PaymentFailed`, or `PaymentExpired`
  (all extending `CallbackReceived`), and answers 200. Verified callbacks that must not touch an
  order are logged and answered 200 without events: the mode the app is not using (sandbox and live
  share one callback URL and queue; a live payment ignored in sandbox is logged as a warning naming
  its reference) and a `sandbox` flag that disagrees with the signing secret. A `merchant_code` that
  differs from `COOLPAY_MERCHANT_CODE` is only logged: the event still fires. A malformed optional
  other-mode secret is logged and left out, so payments of the active mode still verify; a malformed
  primary secret answers 500. A repeated callback for the same (reference, status) is suppressed
  through the cache, and `PaymentFailed`/`PaymentExpired` are not fired for a reference already seen
  PAID. A (reference, status) counts as handled only after every listener returned: a listener that
  throws answers 500, a request that dies inside a listener leaves only a 60-second busy mark (a
  second delivery meanwhile answers 503), and CoolPay's retry fires the listeners again, so listeners
  must be idempotent. The route
  makes no HTTP call and takes no lock (CoolPay drops a delivery after 10 seconds); the README asks for
  `ShouldQueue` listeners for slow work and treats failed/expired as per bill, not per order.
- `coolpay.signature` middleware for applications with their own callback route, with the same
  signature and mode checks.
- `CoolPay\Laravel\CheckoutSessions::forOrder()`: keeps one checkout session per order and reuses it
  while at least 20 minutes remain, otherwise creates a new one with the idempotency key
  `<prefix>-<order>-<amount>-<attempt>` (CoolPay replays a key's answer for 24 hours). Stored `amount` and
  `attempt` may be digit strings, a stored attempt is kept even when the rest is unusable, and the attempt
  moves on (up to 5 keys per call) when CoolPay refuses a key used with another body or replays an
  expired session. `sessions` keeps every session of the order (bills of a replaced session stay
  payable until its own end), and `allEnded()` tells when all of them have ended. While the
  configured key is a test key, an order with a live session never counts as ended (a test key cannot
  read it); a sandbox session under a live key still ends by its clock.
- Blade `@coolpayScripts` (from `COOLPAY_JS_BASE`, which must be https except on localhost; an invalid value
  is logged and replaced by `https://coolpay.id`) and the anonymous component `<x-coolpay::pay-button>` that opens the
  CoolPay popup and goes to `success-url` after the buyer closes it.
- `php artisan coolpay:check`, which lists the payment methods without printing the key, and warns
  when a callback secret does not fit the key's mode or the other mode's secret is missing, and shows the
  popup origin.
