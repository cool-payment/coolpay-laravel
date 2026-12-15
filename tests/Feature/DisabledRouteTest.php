<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Route;

final class DisabledRouteTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('coolpay.callback.enabled', false);
    }

    public function testThePackageRouteCanBeTurnedOff(): void
    {
        $this->assertNull(Route::getRoutes()->getByName('coolpay.callback'));
        $this->sendCallback($this->callbackBody())->assertNotFound();
    }
}
