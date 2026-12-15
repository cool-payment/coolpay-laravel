<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Client;
use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

final class CheckCommandTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function methods(): array
    {
        return [
            'sandbox' => true,
            'items' => [
                ['code' => 'va_bca', 'name' => 'BCA Virtual Account', 'available' => true],
                ['code' => 'qris', 'name' => 'QRIS', 'available' => true],
                ['code' => 'va_bri', 'name' => 'BRI Virtual Account', 'available' => false],
            ],
        ];
    }

    public function testItPrintsModeAndMethodsButNeverTheKey(): void
    {
        $this->transport->push(200, self::methods());

        $exit = Artisan::call('coolpay:check');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Mode      : sandbox', $output);
        $this->assertStringContainsString('API       : https://api.example.test', $output);
        $this->assertStringContainsString('Callback  : secret is set', $output);
        $this->assertStringContainsString('Route     : POST http://localhost/coolpay/callback', $output);
        $this->assertStringContainsString('Methods   : 3 (2 available: va_bca, qris)', $output);
        $this->assertStringContainsString('CoolPay is reachable and the key works.', $output);
        $this->assertStringNotContainsString(self::SECRET_KEY, $output);
        $this->assertStringNotContainsString('FAKEFAKE', $output);
        $this->assertStringNotContainsString(self::CALLBACK_SECRET, $output);

        $request = $this->transport->requests[0];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.example.test/v1/payment-methods', $request->getUrl());
    }

    public function testARefusedKeyFails(): void
    {
        $this->transport->push(401, ['errorCode' => 'unauthorized', 'message' => 'Invalid API key'], ['X-Request-Id' => 'req_123']);

        $this->artisan('coolpay:check')
            ->expectsOutputToContain('The secret key was refused (401). Check COOLPAY_SECRET_KEY. Request ID: req_123.')
            ->doesntExpectOutputToContain(self::SECRET_KEY)
            ->assertExitCode(1);
    }

    public function testAnotherApiErrorFails(): void
    {
        $this->transport->push(403, ['errorCode' => 'forbidden', 'message' => 'Not allowed']);

        $this->artisan('coolpay:check')->expectsOutputToContain('CoolPay answered HTTP 403 forbidden.')->assertExitCode(1);
    }

    public function testAMissingKeyFailsWithoutCallingTheApi(): void
    {
        config(['coolpay.secret_key' => '']);
        $this->app->forgetInstance(Client::class);

        $this->artisan('coolpay:check')->expectsOutputToContain('COOLPAY_SECRET_KEY is not set')->assertExitCode(1);
        $this->assertSame([], $this->transport->requests);
    }

    public function testAMissingCallbackSecretIsReported(): void
    {
        config(['coolpay.callback_secret' => null]);
        $this->transport->push(200, self::methods());

        $this->artisan('coolpay:check')->expectsOutputToContain('Callback  : COOLPAY_CALLBACK_SECRET is not set')->assertExitCode(0);
    }
}
