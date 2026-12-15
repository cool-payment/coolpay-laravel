<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Console;

use CoolPay\Client;
use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\AuthenticationException;
use CoolPay\Exception\CoolPayException;
use Illuminate\Console\Command;

/**
 * `php artisan coolpay:check`: calls GET /v1/payment-methods with the configured key and prints the
 * mode and the number of payment methods. The key itself is never printed.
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
        $callbackSecret = config('coolpay.callback_secret');
        $this->line('Callback  : ' . (is_string($callbackSecret) && $callbackSecret !== '' ? 'secret is set' : 'COOLPAY_CALLBACK_SECRET is not set'));
        if (config('coolpay.callback.enabled', true)) {
            $this->line('Route     : POST ' . url((string) config('coolpay.callback.path', '/coolpay/callback')));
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

    private static function requestId(ApiErrorException $e): string
    {
        $id = $e->getRequestId();

        return $id === null ? '' : ' Request ID: ' . $id . '.';
    }
}
