<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Tests\Feature;

use CoolPay\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;

final class BladeTest extends TestCase
{
    public function testScriptsDirectivePrintsThePopupScriptFromJsBase(): void
    {
        config(['coolpay.js_base' => 'https://local.coolpay.id/']);

        $this->assertSame('<script src="https://local.coolpay.id/v1/coolpay.js"></script>', trim(Blade::render('@coolpayScripts')));
    }

    public function testScriptsDirectiveDefaultsToCoolPay(): void
    {
        config(['coolpay.js_base' => 'https://coolpay.id']);

        $this->assertStringContainsString('src="https://coolpay.id/v1/coolpay.js"', Blade::render('@coolpayScripts'));
    }

    public function testPlainHttpIsAllowedOnlyOnLoopback(): void
    {
        config(['coolpay.js_base' => 'http://localhost:5173/']);

        $this->assertStringContainsString('src="http://localhost:5173/v1/coolpay.js"', Blade::render('@coolpayScripts'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableBases(): array
    {
        return [
            'plain http' => ['http://cdn.example.test'],
            'markup' => ['https://cdn.example.test/"><script>alert(1)</script>'],
            'user info' => ['https://user@cdn.example.test'],
            'query' => ['https://cdn.example.test/?v=1'],
            'not a URL' => ['javascript:alert(1)'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableBases')]
    public function testAnUnusableBaseFallsBackToCoolPayAndIsLoggedOnce(string $base): void
    {
        config(['coolpay.js_base' => $base]);
        Log::spy();

        $first = Blade::render('@coolpayScripts');
        $second = Blade::render('@coolpayScripts');

        $this->assertSame('<script src="https://coolpay.id/v1/coolpay.js"></script>', trim($first));
        $this->assertSame(trim($first), trim($second));
        $this->assertStringNotContainsString('alert(1)', $first);
        Log::shouldHaveReceived('error')->withArgs(
            static fn (string $message): bool => str_starts_with($message, 'CoolPay: COOLPAY_JS_BASE must be an https URL')
        )->once();
    }

    public function testAnEmptyBaseMeansCoolPayWithoutAnError(): void
    {
        config(['coolpay.js_base' => '']);
        Log::spy();

        $this->assertStringContainsString('src="https://coolpay.id/v1/coolpay.js"', Blade::render('@coolpayScripts'));
        Log::shouldNotHaveReceived('error');
    }

    public function testPayButtonCarriesTheTokenAndSuccessUrl(): void
    {
        $html = Blade::render('<x-coolpay::pay-button :token="$token" success-url="https://shop.test/orders/7" />', ['token' => 'cs_tok_abc']);

        $this->assertMatchesRegularExpression('/<button type="button" class="coolpay-pay-button" data-coolpay-token="cs_tok_abc"\s+data-coolpay-success-url="https:\/\/shop.test\/orders\/7"\s+data-coolpay-redirect-delay="10000">Bayar dengan CoolPay<\/button>/', $html);
        $this->assertStringContainsString('window.CoolPay.pay(button.getAttribute(\'data-coolpay-token\')', $html);
    }

    public function testPayButtonEscapesTokenUrlAndLabel(): void
    {
        $html = Blade::render(
            '<x-coolpay::pay-button :token="$token" :success-url="$url">{{ $label }}</x-coolpay::pay-button>',
            ['token' => '"><img src=x onerror=alert(1)>', 'url' => 'javascript:alert("x")', 'label' => '<b>Bayar</b>']
        );

        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>Bayar</b>', $html);
        $this->assertStringContainsString('data-coolpay-token="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;"', $html);
        $this->assertStringContainsString('data-coolpay-success-url="javascript:alert(&quot;x&quot;)"', $html);
        $this->assertStringContainsString('&lt;b&gt;Bayar&lt;/b&gt;</button>', $html);
        // The script only follows http and https URLs, so the javascript: URL above is never opened.
        $this->assertStringContainsString("url.protocol === 'http:' || url.protocol === 'https:'", $html);
    }

    public function testPayButtonTakesExtraAttributesAndASlot(): void
    {
        $html = Blade::render('<x-coolpay::pay-button token="t1" class="btn btn-primary" id="pay" :redirect-delay="3000">Bayar</x-coolpay::pay-button>');

        $this->assertStringContainsString('class="coolpay-pay-button btn btn-primary"', $html);
        $this->assertStringContainsString('id="pay"', $html);
        $this->assertStringContainsString('data-coolpay-redirect-delay="3000">Bayar</button>', $html);
        $this->assertStringNotContainsString('data-coolpay-success-url', self::buttonTag($html));
    }

    public function testTheScriptTellsHowToLoadThePopupScript(): void
    {
        $html = Blade::render('<x-coolpay::pay-button token="t1" />');

        $this->assertStringContainsString("console.error('CoolPay: add @coolpayScripts to the page before the pay button.')", $html);
    }

    private static function buttonTag(string $html): string
    {
        $start = strpos($html, '<button');
        $end = strpos($html, '</button>');
        self::assertIsInt($start);
        self::assertIsInt($end);

        return substr($html, $start, $end - $start);
    }

    public function testTheButtonScriptIsPrintedOncePerPage(): void
    {
        $html = Blade::render('<x-coolpay::pay-button token="a" /><x-coolpay::pay-button token="b" />');

        $this->assertSame(2, substr_count($html, '<button'));
        $this->assertSame(1, substr_count($html, '__coolpayLaravelButton = true'));
    }
}
