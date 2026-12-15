<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Facades;

use CoolPay\Client;
use CoolPay\Service\CheckoutSessionService;
use CoolPay\Service\PaymentLinkService;
use CoolPay\Service\PaymentMethodService;
use CoolPay\Service\TransactionService;
use Illuminate\Support\Facades\Facade;

/**
 * The CoolPay client from the container.
 *
 *     CoolPay::checkoutSessions()->create([...], ['idempotency_key' => 'order-1-75000']);
 *
 * @method static string mode()
 * @method static string getBaseUrl()
 * @method static string getUserAgent()
 * @method static array request(string $method, string $path, ?array $query = null, ?array $body = null, array $opts = [])
 *
 * @see Client
 */
final class CoolPay extends Facade
{
    public static function checkoutSessions(): CheckoutSessionService
    {
        return self::client()->checkoutSessions;
    }

    public static function transactions(): TransactionService
    {
        return self::client()->transactions;
    }

    public static function paymentLinks(): PaymentLinkService
    {
        return self::client()->paymentLinks;
    }

    public static function paymentMethods(): PaymentMethodService
    {
        return self::client()->paymentMethods;
    }

    private static function client(): Client
    {
        /** @var Client */
        return self::getFacadeRoot();
    }

    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
