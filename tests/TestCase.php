<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests;

use CoolPay\Http\TransportInterface;
use CoolPay\Laravel\CoolPayServiceProvider;
use CoolPay\Laravel\Facades\CoolPay;
use CoolPay\Laravel\Tests\Support\FakeTransport;
use CoolPay\Webhook;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** A fake sandbox key: well-formed, never valid anywhere. */
    protected const SECRET_KEY = 'cp_test_sk_FAKEFAKEFAKEFAKE0123456789';

    protected const CALLBACK_SECRET = 'cp_test_whsec_fake_callback_secret_for_tests';

    protected FakeTransport $transport;

    protected function getPackageProviders($app): array
    {
        return [CoolPayServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['CoolPay' => CoolPay::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('coolpay.secret_key', self::SECRET_KEY);
        $app['config']->set('coolpay.callback_secret', self::CALLBACK_SECRET);
        $app['config']->set('coolpay.api_base', 'https://api.example.test');
        $app['config']->set('cache.default', 'array');

        $this->transport = new FakeTransport();
        $app->instance(TransportInterface::class, $this->transport);
    }

    /**
     * A callback body like CoolPay sends.
     *
     * @param array<string, mixed> $overrides
     */
    protected function callbackBody(array $overrides = []): string
    {
        return (string) json_encode(array_merge([
            'event' => 'payment.succeeded',
            'reference' => 'TEST-0007',
            'merchant_code' => 'MRC-1000001',
            'merchant_ref' => 'ORDER-1',
            'amount' => 75000,
            'fee' => 0,
            'total_paid' => 75000,
            'method' => 'QRIS',
            'status' => 'PAID',
            'paid_at' => '2026-12-16T10:00:00+07:00',
            'sandbox' => true,
        ], $overrides), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Sends a raw callback request, as CoolPay does (no CSRF token, no cookies).
     */
    protected function sendCallback(string $body, ?string $signature = null, string $path = '/coolpay/callback'): \Illuminate\Testing\TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'CoolPay-Callback/1.0'];
        $signature ??= Webhook::computeSignature($body, self::CALLBACK_SECRET);
        if ($signature !== '') {
            $server['HTTP_X_COOLPAY_SIGNATURE'] = $signature;
        }

        return $this->call('POST', $path, [], [], [], $server, $body);
    }
}
