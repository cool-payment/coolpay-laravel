<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Http\CallbackVerifier;
use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

final class MiddlewareTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::post('/my/callback', static function (Request $request) {
            $payload = $request->attributes->get(CallbackVerifier::ATTRIBUTE);

            return response()->json(['mine' => true, 'reference' => $payload['reference'], 'status' => $payload['status']]);
        })->middleware('coolpay.signature');
    }

    public function testAValidCallbackReachesTheRouteWithTheVerifiedPayload(): void
    {
        $this->sendCallback($this->callbackBody(), null, '/my/callback')
            ->assertOk()
            ->assertExactJson(['mine' => true, 'reference' => 'TEST-0007', 'status' => 'PAID']);
    }

    public function testABadSignatureStopsAt401(): void
    {
        $this->sendCallback($this->callbackBody(), 'sha256=' . str_repeat('0', 64), '/my/callback')
            ->assertStatus(401)
            ->assertExactJson(['error' => 'invalid_signature']);
    }

    public function testAMissingSignatureStopsAt401(): void
    {
        $this->sendCallback($this->callbackBody(), '', '/my/callback')->assertStatus(401);
    }

    public function testAMalformedBodyStopsAt400(): void
    {
        $this->sendCallback('{"event":"payment.succeeded"}', null, '/my/callback')->assertStatus(400);
    }
}
