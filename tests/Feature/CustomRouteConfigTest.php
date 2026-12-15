<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Events\PaymentSucceeded;
use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

final class CustomRouteConfigTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('coolpay.callback.path', 'payments/coolpay-hook');
    }

    public function testTheCallbackPathIsConfigurable(): void
    {
        Event::fake([PaymentSucceeded::class]);

        $this->assertSame('payments/coolpay-hook', Route::getRoutes()->getByName('coolpay.callback')?->uri());
        $this->sendCallback($this->callbackBody(), null, '/payments/coolpay-hook')->assertOk();
        $this->sendCallback($this->callbackBody(), null, '/coolpay/callback')->assertNotFound();
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }
}
