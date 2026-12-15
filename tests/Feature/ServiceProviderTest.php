<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Client;
use CoolPay\Laravel\CoolPayServiceProvider;
use CoolPay\Laravel\Facades\CoolPay;
use CoolPay\Laravel\Tests\TestCase;
use CoolPay\Service\CheckoutSessionService;
use Illuminate\Support\Facades\Route;

final class ServiceProviderTest extends TestCase
{
    public function testDefaultConfigIsMerged(): void
    {
        $defaults = require __DIR__ . '/../../config/coolpay.php';

        $this->assertSame('https://api.coolpay.id', $defaults['api_base']);
        $this->assertSame('https://coolpay.id', $defaults['js_base']);
        $this->assertSame('/coolpay/callback', config('coolpay.callback.path'));
        $this->assertTrue(config('coolpay.callback.enabled'));
        $this->assertSame(604800, config('coolpay.callback.dedupe_ttl'));
        $this->assertSame(2, config('coolpay.max_retries'));
        $this->assertNull(config('coolpay.merchant_code'));
    }

    public function testClientIsASingletonBuiltFromConfig(): void
    {
        $client = $this->app->make(Client::class);

        $this->assertSame($client, $this->app->make(Client::class));
        $this->assertSame($client, $this->app->make('coolpay'));
        $this->assertSame(Client::MODE_SANDBOX, $client->mode());
        $this->assertSame('https://api.example.test', $client->getBaseUrl());
    }

    public function testUserAgentNamesThePackageLaravelAndPhp(): void
    {
        $agent = $this->app->make(Client::class)->getUserAgent();

        $this->assertSame(
            sprintf('CoolPay-Laravel/%s (Laravel %s; PHP %s) coolpay-php/%s', CoolPayServiceProvider::VERSION, $this->app->version(), PHP_VERSION, Client::VERSION),
            $agent
        );
    }

    public function testFacadeUsesTheSameClient(): void
    {
        $this->assertSame($this->app->make(Client::class), CoolPay::getFacadeRoot());
        $this->assertInstanceOf(CheckoutSessionService::class, CoolPay::checkoutSessions());
        $this->assertSame(Client::MODE_SANDBOX, CoolPay::mode());
    }

    public function testFacadeSendsRequestsThroughTheConfiguredTransport(): void
    {
        $this->transport->push(201, ['token' => 'cs_tok_1', 'reference' => 'TEST-0001']);

        $session = CoolPay::checkoutSessions()->create(['amount' => 75000, 'merchant_ref' => 'ORDER-1'], ['idempotency_key' => 'order-1-75000']);

        $this->assertSame('cs_tok_1', $session['token']);
        $request = $this->transport->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.example.test/v1/checkout/sessions', $request->getUrl());
        $this->assertSame('order-1-75000', $request->getHeader('Idempotency-Key'));
        $this->assertSame('Bearer ' . self::SECRET_KEY, $request->getHeader('Authorization'));
    }

    public function testMissingSecretKeyGivesAClearError(): void
    {
        config(['coolpay.secret_key' => null]);
        $this->app->forgetInstance(Client::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('COOLPAY_SECRET_KEY is not set');
        $this->app->make(Client::class);
    }

    public function testCallbackRouteIsOutsideTheWebGroup(): void
    {
        $route = Route::getRoutes()->getByName('coolpay.callback');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('coolpay/callback', $route->uri());
        $this->assertNotContains('web', $route->gatherMiddleware());
    }

    public function testConfigIsPublishable(): void
    {
        $paths = CoolPayServiceProvider::pathsToPublish(CoolPayServiceProvider::class, 'coolpay-config');

        $this->assertCount(1, $paths);
        $this->assertSame(config_path('coolpay.php'), array_values($paths)[0]);
    }
}
