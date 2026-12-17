<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Client;
use CoolPay\Exception\ValidationException;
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
            'sessions' => [['id' => 'cs_1', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z']],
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
            'amount formatted' => [['amount' => '75.000'] + $good],
            'attempt not a number' => [['attempt' => 'two'] + $good],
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

    public function testDigitStringsFromStorageKeepTheAttemptCounting(): void
    {
        // Key-value tables, Redis, and BIGINT drivers give numbers back as strings.
        $stored = ['id' => 'cs_3', 'token' => 'tok_3', 'amount' => '75000', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => '3'];

        $reused = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);
        $this->assertTrue($reused['reused']);
        $this->assertSame(75000, $reused['amount']);
        $this->assertSame(3, $reused['attempt']);
        $this->assertCount(0, $this->transport->requests);

        // The reviewer's case: stored attempt '3' and the session expired. The next key must end in -4, not -1.
        Carbon::setTestNow(Carbon::parse('2026-12-16T11:30:00Z'));
        $this->transport->push(201, self::created('cs_4', 'tok_4', '2026-12-16T12:30:00.000Z'));
        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertSame('order-ORDER-1-75000-4', $this->transport->requests[0]->getHeader('Idempotency-Key'));
        $this->assertSame(4, $next['attempt']);
    }

    public function testARecoverableAttemptIsKeptWhenTheRestOfTheStoredDataIsBroken(): void
    {
        $this->transport->push(201, self::created('cs_3', 'tok_3'));

        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, ['token' => null, 'attempt' => '2']);

        $this->assertSame('order-ORDER-1-75000-3', $this->transport->requests[0]->getHeader('Idempotency-Key'));
        $this->assertSame(3, $next['attempt']);
    }

    public function testAKeyUsedWithAnotherBodyMovesToTheNextAttempt(): void
    {
        // A session was created with attempt 1 but its answer was never stored, then an item changed at the same
        // amount: CoolPay refuses key -1 for 24 hours.
        $this->transport
            ->push(422, ['errorCode' => 'validation', 'message' => 'This idempotency key was already used for a different request.'])
            ->push(201, self::created('cs_2', 'tok_2'));

        $session = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        $this->assertSame(['order-ORDER-1-75000-1', 'order-ORDER-1-75000-2'], array_map(
            static fn ($request) => $request->getHeader('Idempotency-Key'),
            $this->transport->requests
        ));
        $this->assertSame(2, $session['attempt']);
        $this->assertSame('tok_2', $session['token']);
    }

    public function testRefusedKeysAreTriedAFewTimesThenTheErrorIsPassedOn(): void
    {
        for ($i = 0; $i < CheckoutSessions::MAX_TRIES; $i++) {
            $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'This idempotency key was already used for a different request.']);
        }

        try {
            $this->sessions()->forOrder('ORDER-1', self::PARAMS);
            $this->fail('The refusal must be passed on.');
        } catch (ValidationException $e) {
            $this->assertTrue($e->isIdempotencyKeyReused());
        }
        $this->assertCount(CheckoutSessions::MAX_TRIES, $this->transport->requests);
        $this->assertSame('order-ORDER-1-75000-5', $this->transport->requests[4]->getHeader('Idempotency-Key'));
    }

    public function testOtherValidationErrorsAreNotRetried(): void
    {
        $this->transport->push(422, ['errorCode' => 'validation', 'message' => 'Request validation failed', 'details' => ['issues' => [['path' => 'items.0.qty', 'message' => 'Too small']]]]);

        $this->expectException(ValidationException::class);
        try {
            $this->sessions()->forOrder('ORDER-1', self::PARAMS);
        } finally {
            $this->assertCount(1, $this->transport->requests);
        }
    }

    public function testAReplayedExpiredSessionIsNotHandedOut(): void
    {
        // The stored attempt was lost: key -1 replays the order's first session, which expired yesterday.
        $this->transport
            ->push(201, self::created('cs_old', 'tok_old', '2026-12-15T11:00:00.000Z'))
            ->push(201, self::created('cs_2', 'tok_2'));

        $session = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        $this->assertSame('tok_2', $session['token']);
        $this->assertSame(2, $session['attempt']);
        $this->assertSame('order-ORDER-1-75000-2', $this->transport->requests[1]->getHeader('Idempotency-Key'));
    }

    public function testAReplacedSessionIsKeptBecauseItsBillsStayPayable(): void
    {
        $this->transport->push(201, self::created('cs_1', 'tok_1'))->push(201, self::created('cs_2', 'tok_2', '2026-12-16T11:41:00.000Z'));
        $first = $this->sessions()->forOrder('ORDER-1', self::PARAMS);

        Carbon::setTestNow(Carbon::parse('2026-12-16T10:41:00Z')); // cs_1 has 19 minutes left: replaced, still payable
        $second = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $first);
        $again = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $second);

        $expected = [
            ['id' => 'cs_1', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z'],
            ['id' => 'cs_2', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:41:00.000Z'],
        ];
        $this->assertSame($expected, $second['sessions']);
        $this->assertTrue($again['reused']);
        $this->assertSame($expected, $again['sessions']);
    }

    public function testALiveSessionNeverEndsByItsClockUnderATestKey(): void
    {
        // Real money is never cancelled on an assumption: a test key cannot read a live session.
        Carbon::setTestNow(Carbon::parse('2027-03-01T00:00:00Z'));
        $live = ['id' => 'cs_live', 'token' => 'tok_l', 'amount' => 75000, 'mode' => 'live', 'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => 1];
        $sandbox = ['id' => 'cs_sb', 'token' => 'tok_s', 'amount' => 75000, 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z', 'attempt' => 1];
        $mixed = $sandbox + ['sessions' => [
            ['id' => 'cs_live', 'mode' => 'live', 'expires_at' => '2026-12-16T10:30:00.000Z'],
            ['id' => 'cs_sb', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z'],
        ]];
        $unknown = ['id' => 'cs_old', 'expires_at' => '2026-12-16T11:00:00.000Z'];

        $testKey = $this->sessions(); // cp_test_sk_ from the test environment
        $liveKey = new CheckoutSessions(new Client('cp_live_sk_FAKEFAKEFAKEFAKE0123456789'));

        $this->assertFalse($testKey->allEnded($live)); // months past its end, still not ended
        $this->assertFalse($testKey->allEnded($mixed)); // one live session is enough
        $this->assertTrue($testKey->allEnded($sandbox));
        $this->assertTrue($testKey->allEnded($unknown)); // unknown mode: by the clock, as before

        $this->assertTrue($liveKey->allEnded($live));
        $this->assertTrue($liveKey->allEnded($mixed));
        $this->assertTrue($liveKey->allEnded($sandbox)); // a sandbox session under a live key ends by its clock
        $this->assertTrue($liveKey->allEnded($unknown));
    }

    public function testTheOrderEndsOnlyWhenEverySessionHasEnded(): void
    {
        $sessions = $this->sessions();
        $stored = [
            'id' => 'cs_2', 'token' => 'tok_2', 'amount' => 75000, 'mode' => 'sandbox', 'expires_at' => '2026-12-16T12:00:00.000Z', 'attempt' => 2,
            'sessions' => [
                ['id' => 'cs_1', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T11:00:00.000Z'],
                ['id' => 'cs_2', 'mode' => 'sandbox', 'expires_at' => '2026-12-16T12:00:00.000Z'],
            ],
        ];

        $this->assertFalse($sessions->allEnded($stored)); // 10:00, both open
        Carbon::setTestNow(Carbon::parse('2026-12-16T11:30:00Z'));
        $this->assertFalse($sessions->allEnded($stored)); // cs_1 ended, cs_2 still payable
        Carbon::setTestNow(Carbon::parse('2026-12-16T12:00:00Z'));
        $this->assertTrue($sessions->allEnded($stored));

        $this->assertFalse($sessions->allEnded(null));
        $this->assertFalse($sessions->allEnded(['sessions' => []]));
        $this->assertFalse($sessions->allEnded(['id' => 'cs_x', 'expires_at' => 'not a date']));
        // Data stored before the list existed: the current session alone.
        $this->assertTrue($sessions->allEnded(['id' => 'cs_old', 'expires_at' => '2026-12-16T11:59:00.000Z']));
    }

    public function testOnlyTheNewestSessionsAreKept(): void
    {
        $list = [];
        for ($i = 1; $i <= CheckoutSessions::MAX_SESSIONS; $i++) {
            $list[] = ['id' => 'cs_' . $i, 'mode' => 'sandbox', 'expires_at' => '2026-12-16T09:00:00.000Z'];
        }
        $stored = ['id' => 'cs_20', 'token' => 'tok', 'amount' => 75000, 'mode' => 'sandbox', 'expires_at' => '2026-12-16T09:00:00.000Z', 'attempt' => 20, 'sessions' => $list];
        $this->transport->push(201, self::created('cs_21', 'tok_21'));

        $next = $this->sessions()->forOrder('ORDER-1', self::PARAMS, $stored);

        $this->assertCount(CheckoutSessions::MAX_SESSIONS, $next['sessions']);
        $this->assertSame('cs_2', $next['sessions'][0]['id']);
        $this->assertSame('cs_21', $next['sessions'][CheckoutSessions::MAX_SESSIONS - 1]['id']);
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
