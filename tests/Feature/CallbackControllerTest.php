<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Events\CallbackReceived;
use CoolPay\Laravel\Events\PaymentExpired;
use CoolPay\Laravel\Events\PaymentFailed;
use CoolPay\Laravel\Events\PaymentSucceeded;
use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

final class CallbackControllerTest extends TestCase
{
    public function testAValidCallbackFiresPaymentSucceededWithThePayload(): void
    {
        $received = [];
        Event::listen(PaymentSucceeded::class, function (PaymentSucceeded $event) use (&$received): void {
            $received[] = $event;
        });

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);

        $this->assertCount(1, $received);
        $event = $received[0];
        $this->assertInstanceOf(CallbackReceived::class, $event);
        $this->assertSame('payment.succeeded', $event->event());
        $this->assertSame('TEST-0007', $event->reference());
        $this->assertSame('PAID', $event->status());
        $this->assertSame('ORDER-1', $event->merchantRef());
        $this->assertSame(75000, $event->amount());
        $this->assertTrue($event->isSandbox());
        $this->assertSame('QRIS', $event->payload['method']);
    }

    /**
     * @return array<string, array{string, string, class-string}>
     */
    public static function events(): array
    {
        return [
            'succeeded' => ['payment.succeeded', 'PAID', PaymentSucceeded::class],
            'failed' => ['payment.failed', 'FAILED', PaymentFailed::class],
            'expired' => ['payment.expired', 'EXPIRED', PaymentExpired::class],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('events')]
    public function testEachEventHasItsOwnClass(string $name, string $status, string $class): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class, PaymentExpired::class]);

        $this->sendCallback($this->callbackBody(['event' => $name, 'status' => $status, 'paid_at' => null]))->assertOk();

        Event::assertDispatchedTimes($class, 1);
        foreach ([PaymentSucceeded::class, PaymentFailed::class, PaymentExpired::class] as $other) {
            if ($other !== $class) {
                Event::assertNotDispatched($other);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badSignatures(): array
    {
        return [
            'signed with another secret' => ['sha256=' . hash_hmac('sha256', 'x', 'other')],
            'not hex' => ['sha256=' . str_repeat('z', 64)],
            'no prefix' => [str_repeat('a', 64)],
            'empty' => [''],
        ];
    }

    #[DataProvider('badSignatures')]
    public function testABadSignatureIsRefusedWith401(string $signature): void
    {
        $this->fakeCoolPayEvents();

        $this->sendCallback($this->callbackBody(), $signature)->assertStatus(401)->assertExactJson(['error' => 'invalid_signature']);

        $this->assertNoCoolPayEvent();
    }

    public function testASignatureOverADifferentBodyIsRefused(): void
    {
        $this->fakeCoolPayEvents();
        $signature = \CoolPay\Webhook::computeSignature($this->callbackBody(), self::CALLBACK_SECRET);

        // Same payload, re-encoded with other spacing: the signature covers the raw bytes.
        $this->sendCallback(json_encode(json_decode($this->callbackBody(), true), JSON_PRETTY_PRINT) ?: '', $signature)->assertStatus(401);
        $this->sendCallback($this->callbackBody(['amount' => 1]), $signature)->assertStatus(401);

        $this->assertNoCoolPayEvent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedBodies(): array
    {
        return [
            'not json' => ['event=payment.succeeded'],
            'json list' => ['[1,2]'],
            'json string' => ['"PAID"'],
            'missing reference' => ['{"event":"payment.succeeded","status":"PAID"}'],
            'reference not a string' => ['{"event":"payment.succeeded","reference":7,"status":"PAID"}'],
            'missing status' => ['{"event":"payment.succeeded","reference":"TEST-1"}'],
        ];
    }

    #[DataProvider('malformedBodies')]
    public function testAMalformedButSignedBodyIsRefusedWith400(string $body): void
    {
        $this->fakeCoolPayEvents();

        $this->sendCallback($body)->assertStatus(400)->assertExactJson(['error' => 'malformed']);

        $this->assertNoCoolPayEvent();
    }

    public function testARepeatedCallbackDoesNotFireListenersTwice(): void
    {
        $calls = 0;
        Event::listen(PaymentSucceeded::class, function () use (&$calls): void {
            $calls++;
        });

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true, 'duplicate' => true]);
        $this->sendCallback($this->callbackBody(['paid_at' => '2026-12-16T10:00:01+07:00']))->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, $calls);
    }

    public function testAnotherReferenceOrStatusIsNotADuplicate(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentExpired::class]);

        $this->sendCallback($this->callbackBody(['event' => 'payment.expired', 'status' => 'EXPIRED']))->assertOk();
        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        $this->sendCallback($this->callbackBody(['reference' => 'TEST-0008']))->assertOk()->assertExactJson(['received' => true]);

        Event::assertDispatchedTimes(PaymentExpired::class, 1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
    }

    public function testDeduplicationUsesTheConfiguredCacheStoreAndTtl(): void
    {
        config(['cache.stores.coolpay_test' => ['driver' => 'array'], 'coolpay.callback.cache_store' => 'coolpay_test', 'coolpay.callback.dedupe_ttl' => 3600]);
        Event::fake([PaymentSucceeded::class]);

        $this->sendCallback($this->callbackBody())->assertOk();

        $key = 'coolpay:callback:' . sha1('TEST-0007|PAID');
        $this->assertTrue(cache()->store('coolpay_test')->has($key));
        $this->assertFalse(cache()->store('array')->has($key));
        $this->travel(3601)->seconds();
        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
    }

    public function testAFailingListenerAnswers500AndTheRetryFiresAgain(): void
    {
        $attempts = 0;
        Event::listen(PaymentSucceeded::class, function () use (&$attempts): void {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('database is down');
            }
        });

        $this->sendCallback($this->callbackBody())->assertStatus(500);
        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        $this->sendCallback($this->callbackBody())->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(2, $attempts);
    }

    public function testAnUnknownEventIsAcknowledgedWithoutFiringAnything(): void
    {
        $this->fakeCoolPayEvents();

        $this->sendCallback($this->callbackBody(['event' => 'payment.refunded', 'status' => 'REFUNDED']))
            ->assertOk()
            ->assertExactJson(['received' => true, 'handled' => false]);

        $this->assertNoCoolPayEvent();
    }

    public function testMerchantCodeIsCheckedWhenConfigured(): void
    {
        config(['coolpay.merchant_code' => 'MRC-1000001']);
        Event::fake([PaymentSucceeded::class]);

        $this->sendCallback($this->callbackBody(['merchant_code' => 'MRC-9999999']))->assertStatus(400)->assertExactJson(['error' => 'merchant_mismatch']);
        $this->sendCallback($this->callbackBody(['reference' => 'TEST-0009', 'merchant_code' => null]))->assertStatus(400);
        Event::assertNotDispatched(PaymentSucceeded::class);

        $this->sendCallback($this->callbackBody())->assertOk();
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function testWithoutACallbackSecretEveryCallbackIsRefused(): void
    {
        config(['coolpay.callback_secret' => null]);
        $this->fakeCoolPayEvents();

        $this->sendCallback($this->callbackBody())->assertStatus(500)->assertExactJson(['error' => 'not_configured']);

        $this->assertNoCoolPayEvent();
    }

    public function testNoCsrfTokenOrSessionIsNeeded(): void
    {
        Event::fake([PaymentSucceeded::class]);

        $response = $this->sendCallback($this->callbackBody());

        $response->assertOk();
        $this->assertNull($response->headers->get('set-cookie'));
        Event::assertDispatched(PaymentSucceeded::class);
    }

    private function fakeCoolPayEvents(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class, PaymentExpired::class]);
    }

    private function assertNoCoolPayEvent(): void
    {
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentExpired::class);
    }

    public function testOnlyPostIsRouted(): void
    {
        $this->get('/coolpay/callback')->assertStatus(405);
    }
}
