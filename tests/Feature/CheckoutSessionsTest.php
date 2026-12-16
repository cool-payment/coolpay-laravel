<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Client;
use CoolPay\Laravel\CheckoutSessions;
use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Carbon;

final class CheckoutSessionsTest extends TestCase
{
    private const PARAMS = [
        'merchant_ref' => 'ORDER-1',
        'amount' => 75000,
        'items' => [['name' => 'Kopi susu', 'qty' => 3, 'price' => 25000]],
        'expires_in' => 3600,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sessions(): CheckoutSessions
    {
        return $this->app->make(CheckoutSessions::class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function created(string $id, string $token, string $expiresAt = '2026-12-16T11:00:00.000Z', int $amount = 75000): array
    {
        return ['id' => $id, 'token' => $token, 'status' => 'open', 'mode' => 'sandbox', 'merchant_ref' => 'ORDER-1', 'amount' => $amount, 'expires_at' => $expiresAt];
    }

    public function testTheFirstCallCreatesASessionWithAttemptOne(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'));

        $session = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        $this->assertSame([
            'id' => 'cs_1', 'token' => 'tok_1', 'amount' => 75000, 'mode' => 'sandbox',
            'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => 1, 'reused' => false,
        ], $session);
        $this->assertSame('order-ORDER-1-75000-1', $this->transport->requests[0]->getHeader('Idempotency-Key'));
        $this->assertSame(self::PARAMS, json_decode((string) $this->transport->requests[0]->getBody(), true));
    }

    public function testAStoredSessionIsReusedWhileTwentyMinutesRemain(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'));
        $stored = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:40:00Z')); // exactly 20 minutes left
        $again = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertCount(1, $this->transport->requests);
        $this->assertTrue($again['reused']);
        $this->assertSame('tok_1', $again['token']);
        $this->assertSame(1, $again['attempt']);
    }

    public function testASessionCloseToItsEndIsReplacedWithANewKey(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'))->push(201, self::created('cs_2', 'tok_2', '2026-12-16T11:41:00.000Z'));
        $stored = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:41:00Z')); // 19 minutes left
        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertFalse($next['reused']);
        $this->assertSame('tok_2', $next['token']);
        $this->assertSame(2, $next['attempt']);
        // Not the first key again: CoolPay would replay the first (expiring) session for 24 hours.
        $this->assertSame('order-ORDER-1-75000-2', $this->transport->requests[1]->getHeader('Idempotency-Key'));
    }

    public function testAnotherAmountGetsANewSession(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'))->push(201, self::created('cs_2', 'tok_2', '2026-12-16T11:00:00.000Z', 80000));
        $stored = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        $params = ['amount' => 80000, 'items' => [['name' => 'Kopi susu', 'qty' => 4, 'price' => 20000]]] + self::PARAMS;
        $next = $this->sessions()->forOrder('ORDER-1', $params, $stored);

        $this->assertSame(80000, $next['amount']);
        $this->assertSame('order-ORDER-1-80000-2', $this->transport->requests[1]->getHeader('Idempotency-Key'));
    }

    public function testASessionOfTheOtherModeIsNotReused(): void
    {
        $stored = ['id' => 'cs_live', 'token' => 'tok_live', 'amount' => 75000, 'mode' => 'live', 'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => 3];
        $this->transport->push(201, self::created('cs_1', 'tok_1'));

        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertSame('tok_1', $next['token']);
        $this->assertSame(4, $next['attempt']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableStored(): array
    {
        $good = ['id' => 'cs_1', 'token' => 'tok_1', 'amount' => 75000, 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => 1];

        return [
            'no token' => [['token' => ''] + $good],
            'amount as text' => [['amount' => '75000'] + $good],
            'expiry not a date' => [['expires_at' => 'soon'] + $good],
            'attempt missing' => [array_diff_key($good, ['attempt' => true])],
        ];
    }

    /**
     * @param array<string, mixed> $stored
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableStored')]
    public function testUnusableStoredDataGetsANewSession(array $stored): void
    {
        $this->transport->push(201, self::created('cs_9', 'tok_9'));

        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertFalse($next['reused']);
        $this->assertCount(1, $this->transport->requests);
    }

    public function testTheKeyPrefixAndOrderIdAreChecked(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'));
        $this->sessions()->forOrder(42, self::PARAMS, null, 'shop-a');
        $this->assertSame('shop-a-42-75000-1', $this->transport->requests[0]->getHeader('Idempotency-Key'));

        $this->expectException(\InvalidArgumentException::class);
        $this->sessions()->forOrder('ORDER 1', self::PARAMS);
    }

    public function testTheAmountMustBeWholeRupiah(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->sessions()->forOrder('ORDER-1', ['amount' => '75000'] + self::PARAMS);
    }

    public function testItIsResolvedFromTheContainerWithTheConfiguredClient(): void
    {
        $this->assertInstanceOf(CheckoutSessions::class, $this->app->make(CheckoutSessions::class));
        $this->assertSame('sandbox', $this->app->make(Client::class)->mode());
    }
}
