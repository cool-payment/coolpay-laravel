<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Console;

use CoolPay\Client;
use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\CoolPayException;
use CoolPay\Laravel\CoolPayServiceProvider;
use CoolPay\Webhook;
use Illuminate\Console\Command;

/**
 * `php artisan coolpay:check`: calls GET /v1/payment-methods with the configured key and prints the
 * mode and the number of payment methods. Warns when a callback secret does not fit the key's mode and
 * when COOLPAY_JS_BASE is not a usable https URL. Keys and secrets themselves are never printed.
 */
final class CheckCommand extends Command
{
    /** @var string */
    protected $signature = 'coolpay:check';

    /** @var string */
    protected $description = 'Check the CoolPay key and connection by listing the active payment methods';

    public function handle(): int
    {
        try {
            $client = $this->laravel->make(Client::class);
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('Mode      : ' . $client->mode());
        $this->line('API       : ' . $client->getBaseUrl());
        $warnings = [];
        $jsBase = config('coolpay.js_base');
        if ($jsBase !== null && $jsBase !== '' && CoolPayServiceProvider::validJsBase($jsBase) === null) {
            $this->line('Popup JS  : ' . CoolPayServiceProvider::DEFAULT_JS_BASE . ' (COOLPAY_JS_BASE is not valid)');
            $warnings[] = 'COOLPAY_JS_BASE must be an https URL (plain http only for localhost, 127.0.0.1, and ::1) without user info, '
                . 'query, or fragment. The popup script is loaded from ' . CoolPayServiceProvider::DEFAULT_JS_BASE . ' until it is fixed.';
        } else {
            $this->line('Popup JS  : ' . CoolPayServiceProvider::jsBase());
        }
        $warnings = array_merge($warnings, $this->callbackSecrets($client->mode()));
        $merchantCode = config('coolpay.merchant_code');
        if (is_string($merchantCode) && trim($merchantCode) !== '') {
            $this->line('Merchant  : ' . trim($merchantCode) . ' (informational: a callback with another code is logged, never dropped)');
        }
        if (config('coolpay.callback.enabled', true)) {
            $this->line('Route     : POST ' . url((string) config('coolpay.callback.path', '/coolpay/callback')));
        }
        foreach ($warnings as $warning) {
            $this->components->warn($warning);
        }

        try {
            $result = $client->paymentMethods->all();
        } catch (AuthenticationException $e) {
            $this->components->error('The secret key was refused (401). Check COOLPAY_SECRET_KEY.' . self::requestId($e));

            return self::FAILURE;
        } catch (ApiErrorException $e) {
            $this->components->error('CoolPay answered HTTP ' . $e->getHttpStatus() . ' ' . ($e->getErrorCode() ?? '') . '.' . self::requestId($e));

            return self::FAILURE;
        } catch (CoolPayException $e) {
            $this->components->error('Could not reach CoolPay: ' . $e->getMessage());

            return self::FAILURE;
        }

        $methods = is_array($result['items'] ?? null) ? $result['items'] : [];
        $available = [];
        foreach ($methods as $method) {
            if (is_array($method) && is_string($method['code'] ?? null) && ($method['available'] ?? true) !== false) {
                $available[] = $method['code'];
            }
        }

        $this->line('Methods   : ' . count($methods) . ' (' . count($available) . ' available'
            . ($available === [] ? '' : ': ' . implode(', ', $available)) . ')');
        $this->components->info('CoolPay is reachable and the key works.');

        return self::SUCCESS;
    }

    /**
     * Prints the state of both callback secrets and returns the warnings about them.
     *
     * @return list<string>
     */
    private function callbackSecrets(string $keyMode): array
    {
        $warnings = [];
        $primary = config('coolpay.callback_secret');
        $primary = is_string($primary) ? trim($primary) : '';
        $primaryMode = $primary === '' ? null : Webhook::secretMode($primary);
        if ($primary === '') {
            $this->line('Callback  : COOLPAY_CALLBACK_SECRET is not set');
        } else {
            $this->line('Callback  : secret is set (' . ($primaryMode ?? 'unknown mode') . ')');
            if ($primaryMode === null) {
                $warnings[] = 'COOLPAY_CALLBACK_SECRET does not start with cp_test_whsec_ or cp_live_whsec_, or has whitespace inside: '
                    . 'every callback will be answered 500 until it is fixed.';
            } elseif ($primaryMode !== $keyMode) {
                $warnings[] = 'COOLPAY_CALLBACK_SECRET is a ' . $primaryMode . ' secret but COOLPAY_SECRET_KEY is a ' . $keyMode
                    . ' key: ' . $keyMode . ' callbacks will be refused. Use the ' . $keyMode . ' callback secret.';
            }
        }

        $other = config('coolpay.callback_secret_other_mode');
        $other = is_string($other) ? trim($other) : '';
        $otherMode = $other === '' ? null : Webhook::secretMode($other);
        if ($other === '') {
            $this->line('Other mode: not set (optional COOLPAY_CALLBACK_SECRET_OTHER_MODE)');
            $warnings[] = 'COOLPAY_CALLBACK_SECRET_OTHER_MODE is not set: callbacks of the other mode will be answered 401 and hold the '
                . 'callback queue for up to an hour. Set it to the ' . ($keyMode === Client::MODE_LIVE ? 'sandbox' : 'live') . ' callback secret.';
        } else {
            $this->line('Other mode: secret is set (' . ($otherMode ?? 'unknown mode') . ')');
            if ($otherMode === null) {
                $warnings[] = 'COOLPAY_CALLBACK_SECRET_OTHER_MODE does not start with cp_test_whsec_ or cp_live_whsec_, or has whitespace '
                    . 'inside: it is not used, so callbacks of the other mode will be answered 401 and hold the callback queue.';
            } elseif ($otherMode === $keyMode) {
                $warnings[] = 'COOLPAY_CALLBACK_SECRET_OTHER_MODE is a ' . $otherMode . ' secret, the same mode as the key. It should be the '
                    . ($keyMode === Client::MODE_LIVE ? 'sandbox' : 'live') . ' callback secret.';
            }
        }

        return $warnings;
    }

    private static function requestId(ApiErrorException $e): string
    {
        $id = $e->getRequestId();

        return $id === null ? '' : ' Request ID: ' . $id . '.';
    }
}
