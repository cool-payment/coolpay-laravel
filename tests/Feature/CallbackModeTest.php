<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Events\PaymentExpired;
use CoolPay\Laravel\Events\PaymentFailed;
use CoolPay\Laravel\Events\PaymentSucceeded;
use CoolPay\Laravel\Http\CallbackVerifier;
use CoolPay\Laravel\Tests\TestCase;
use CoolPay\Webhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * Sandbox and live share one callback URL and one ordered queue: callbacks of the mode the app is not using are
 * verified and answered 200 without events, never refused.
 */
final class CallbackModeTest extends TestCase
{
    private const LIVE_KEY = 'cp_live_sk_FAKEFAKEFAKEFAKE0123456789';
    private const LIVE_CALLBACK_SECRET = 'cp_live_whsec_fake_live_callback_secret_for_tests';

    protected function defineRoutes($router): void
    {
        Route::post('/my/callback', static function (Request $request) {
            return response()->json(['mine' => true, 'mode' => $request->attributes->get(CallbackVerifier::MODE_ATTRIBUTE)]);
        })->middleware('coolpay.signature');
    }

    private function liveBody(array $overrides = []): string
    {
        return $this->callbackBody(['sandbox' => false, 'reference' => 'TRX-0001'] + $overrides);
    }

    private function fakeEvents(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class, PaymentExpired::class]);
    }

    private function assertNoEvents(): void
    {
        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentExpired::class);
    }

    public function testALiveCallbackIsIgnoredWhileTheAppRunsSandbox(): void
    {
        config(['coolpay.callback_secret_other_mode' => self::LIVE_CALLBACK_SECRET]);
        $this->fakeEvents();
        Log::spy();

        $body = $this->liveBody();
        $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET))
            ->assertOk()
            ->assertExactJson(['received' => true, 'ignored' => 'other_mode']);

        $this->assertNoEvents();
        // A live payment ignored in sandbox is real money: a warning that names the reference.
        Log::shouldHaveReceived('warning')->with('CoolPay live payment TRX-0001 ignored: this app uses the sandbox key. Check it and record it by hand if needed.', \Mockery::type('array'))->once();
    }

    public function testASandboxCallbackIgnoredInLiveModeIsOnlyAnInfoLine(): void
    {
        config([
            'coolpay.secret_key' => self::LIVE_KEY,
            'coolpay.callback_secret' => self::LIVE_CALLBACK_SECRET,
            'coolpay.callback_secret_other_mode' => self::CALLBACK_SECRET,
        ]);
        $this->fakeEvents();
        Log::spy();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true, 'ignored' => 'other_mode']);

        Log::shouldHaveReceived('info')->with('CoolPay callback ignored: it belongs to the sandbox mode and this app uses the live key.', \Mockery::type('array'))->once();
        Log::shouldNotHaveReceived('warning');
    }

    public function testASandboxCallbackNeverFiresEventsWithALiveKey(): void
    {
        // The reviewer's case: a live key, and a sandbox callback signed with a configured sandbox secret.
        config([
            'coolpay.secret_key' => self::LIVE_KEY,
            'coolpay.callback_secret' => self::LIVE_CALLBACK_SECRET,
            'coolpay.callback_secret_other_mode' => self::CALLBACK_SECRET,
        ]);
        $this->fakeEvents();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true, 'ignored' => 'other_mode']);

        $this->assertNoEvents();
    }

    public function testASandboxCallbackIsIgnoredWhenTheOnlySecretIsSandboxButTheKeyIsLive(): void
    {
        // Misconfiguration (live key, sandbox callback secret): still no event for the sandbox payment.
        config(['coolpay.secret_key' => self::LIVE_KEY]);
        $this->fakeEvents();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true, 'ignored' => 'other_mode']);

        $this->assertNoEvents();
    }

    public function testInLiveModeLiveCallbacksFireAndSandboxOnesAreIgnored(): void
    {
        config([
            'coolpay.secret_key' => self::LIVE_KEY,
            'coolpay.callback_secret' => self::LIVE_CALLBACK_SECRET,
            'coolpay.callback_secret_other_mode' => self::CALLBACK_SECRET,
        ]);
        $this->fakeEvents();

        $live = $this->liveBody();
        $this->sendCallback($live, Webhook::computeSignature($live, self::LIVE_CALLBACK_SECRET))->assertOk()->assertExactJson(['received' => true]);
        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true, 'ignored' => 'other_mode']);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Event::assertDispatched(PaymentSucceeded::class, static fn (PaymentSucceeded $event): bool => $event->reference() === 'TRX-0001' && !$event->isSandbox());
    }

    public function testWithoutTheOtherModeSecretACallbackOfThatModeIsRefused(): void
    {
        $this->fakeEvents();

        $body = $this->liveBody();
        $this->sendCallback($body, Webhook::computeSignature($body, self::LIVE_CALLBACK_SECRET))
            ->assertStatus(401)
            ->assertExactJson(['error' => 'invalid_signature']);

        $this->assertNoEvents();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function disagreeingFlags(): array
    {
        return [
            'live flag, sandbox secret' => [['sandbox' => false]],
            'flag missing' => [['sandbox' => null]],
            'flag as text' => [['sandbox' => 'true']],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('disagreeingFlags')]
    public function testASandboxFlagThatDisagreesWithTheSigningSecretIsIgnored(array $overrides): void
    {
        $this->fakeEvents();
        Log::spy();

        $this->sendCallback($this->callbackBody($overrides))->assertOk()->assertExactJson(['received' => true, 'ignored' => 'mode_mismatch']);

        $this->assertNoEvents();
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function brokenSecrets(): array
    {
        return [
            'no mode prefix' => ['whsec_without_mode'],
            'whitespace inside' => ["cp_live_whsec_fake live secret"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenSecrets')]
    public function testABrokenOtherModeSecretNeverStopsPaymentsOfTheActiveMode(string $broken): void
    {
        config(['coolpay.callback_secret_other_mode' => $broken]);
        $this->fakeEvents();
        Log::spy();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Log::shouldHaveReceived('error')->withArgs(
            static fn (string $message): bool => str_starts_with($message, 'CoolPay: COOLPAY_CALLBACK_SECRET_OTHER_MODE does not start with')
                && !str_contains($message, $broken)
        )->once();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenSecrets')]
    public function testABrokenCallbackSecretIsAConfigurationErrorThatCoolPayRetries(string $broken): void
    {
        config(['coolpay.callback_secret' => $broken, 'coolpay.callback_secret_other_mode' => self::LIVE_CALLBACK_SECRET]);
        $this->fakeEvents();
        Log::spy();

        $this->sendCallback($this->callbackBody())->assertStatus(500)->assertExactJson(['error' => 'not_configured']);

        $this->assertNoEvents();
        Log::shouldHaveReceived('error')->with('CoolPay callback refused: COOLPAY_CALLBACK_SECRET does not start with cp_test_whsec_ or cp_live_whsec_, or has whitespace inside.')->once();
    }

    public function testALineBreakAfterTheSecretsDoesNotBreakVerification(): void
    {
        config(['coolpay.callback_secret' => self::CALLBACK_SECRET . "\r\n", 'coolpay.callback_secret_other_mode' => self::LIVE_CALLBACK_SECRET . "\n"]);
        $this->fakeEvents();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        $live = $this->liveBody();
        $this->sendCallback($live, Webhook::computeSignature($live, self::LIVE_CALLBACK_SECRET))->assertOk()->assertJson(['ignored' => 'other_mode']);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function testWithoutASecretKeyTheModeComesFromTheCallbackSecret(): void
    {
        config(['coolpay.secret_key' => null, 'coolpay.callback_secret_other_mode' => self::LIVE_CALLBACK_SECRET]);
        $this->fakeEvents();

        $this->sendCallback($this->callbackBody())->assertOk()->assertExactJson(['received' => true]);
        $live = $this->liveBody();
        $this->sendCallback($live, Webhook::computeSignature($live, self::LIVE_CALLBACK_SECRET))->assertOk()->assertJson(['ignored' => 'other_mode']);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function testTheMiddlewareStopsIgnoredCallbacksBeforeYourRoute(): void
    {
        config(['coolpay.callback_secret_other_mode' => self::LIVE_CALLBACK_SECRET]);

        $live = $this->liveBody();
        $this->sendCallback($live, Webhook::computeSignature($live, self::LIVE_CALLBACK_SECRET), '/my/callback')
            ->assertOk()
            ->assertExactJson(['received' => true, 'ignored' => 'other_mode']);
        $this->sendCallback($this->callbackBody(), null, '/my/callback')
            ->assertOk()
            ->assertExactJson(['mine' => true, 'mode' => 'sandbox']);
    }
}
