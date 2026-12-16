<?php

declare(strict_types=1);

namespace CoolPay\Laravel;

use CoolPay\Client;
use CoolPay\Http\TransportInterface;
use CoolPay\Laravel\Console\CheckCommand;
use CoolPay\Laravel\Http\Controllers\CallbackController;
use CoolPay\Laravel\Http\Middleware\VerifyCoolPaySignature;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

final class CoolPayServiceProvider extends ServiceProvider
{
    /** Version of this package, sent in the User-Agent as CoolPay-Laravel/<version>. */
    public const VERSION = '1.0.0';

    /** Where the popup script is loaded from when COOLPAY_JS_BASE is not set or not valid. */
    public const DEFAULT_JS_BASE = 'https://coolpay.id';

    /** Container flag: the invalid COOLPAY_JS_BASE was logged in this request. */
    private const JS_BASE_LOGGED = 'coolpay.js_base_logged';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/coolpay.php', 'coolpay');

        $this->app->singleton(Client::class, static function (Application $app): Client {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('coolpay', []);

            $secretKey = $config['secret_key'] ?? null;
            if (!is_string($secretKey) || trim($secretKey) === '') {
                throw new \InvalidArgumentException('COOLPAY_SECRET_KEY is not set: add your CoolPay secret key to .env (config coolpay.secret_key).');
            }

            return new Client($secretKey, [
                'base_url' => (string) ($config['api_base'] ?? Client::DEFAULT_BASE_URL),
                'timeout' => (float) ($config['timeout'] ?? 30),
                'connect_timeout' => (float) ($config['connect_timeout'] ?? 10),
                'max_retries' => (int) ($config['max_retries'] ?? 2),
                'transport' => $app->bound(TransportInterface::class) ? $app->make(TransportInterface::class) : null,
                'app_info' => [
                    'name' => 'CoolPay-Laravel',
                    'version' => self::VERSION,
                    'platform' => 'Laravel ' . $app->version(),
                ],
            ]);
        });
        $this->app->alias(Client::class, 'coolpay');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/coolpay.php' => $this->app->configPath('coolpay.php'),
        ], 'coolpay-config');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'coolpay');
        $this->publishes([
            __DIR__ . '/../resources/views' => $this->app->resourcePath('views/vendor/coolpay'),
        ], 'coolpay-views');

        Blade::directive('coolpayScripts', static function (): string {
            return '<?php echo \\' . self::class . '::scriptTag(); ?>';
        });

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('coolpay.signature', VerifyCoolPaySignature::class);

        if ($this->app->make('config')->get('coolpay.callback.enabled', true)) {
            $path = '/' . ltrim((string) $this->app->make('config')->get('coolpay.callback.path', '/coolpay/callback'), '/');
            $router->post($path, CallbackController::class)
                ->middleware((array) $this->app->make('config')->get('coolpay.callback.middleware', []))
                ->name('coolpay.callback');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCommand::class]);
        }
    }

    /**
     * The popup script tag, from config coolpay.js_base (used by @coolpayScripts).
     */
    public static function scriptTag(): string
    {
        return '<script src="' . e(self::jsBase() . '/v1/coolpay.js') . '"></script>';
    }

    /**
     * The origin the popup script is loaded from: config coolpay.js_base when it is a valid https URL (plain http
     * only on localhost, 127.0.0.1, and ::1), otherwise https://coolpay.id. A wrong value never breaks the page;
     * it is logged once per request and reported by `php artisan coolpay:check`.
     */
    public static function jsBase(): string
    {
        $configured = config('coolpay.js_base');
        if ($configured === null || $configured === '') {
            return self::DEFAULT_JS_BASE;
        }
        $valid = self::validJsBase($configured);
        if ($valid !== null) {
            return $valid;
        }
        $app = app();
        if (!$app->bound(self::JS_BASE_LOGGED)) {
            $app->instance(self::JS_BASE_LOGGED, true);
            Log::error('CoolPay: COOLPAY_JS_BASE must be an https URL (plain http only for localhost, 127.0.0.1, and ::1); '
                . 'the popup script is loaded from ' . self::DEFAULT_JS_BASE . ' instead.');
        }

        return self::DEFAULT_JS_BASE;
    }

    /**
     * The URL without a trailing slash when it is https, or plain http on a loopback host, without user info,
     * query, or fragment; otherwise null.
     */
    public static function validJsBase(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('#^(https?)://([^/\s"\'<>:@?\#\\\\]+|\[[0-9a-fA-F:]+\])(:\d{1,5})?(/[^\s"\'<>?\#\\\\]*)?$#i', $value, $match) !== 1) {
            return null;
        }
        if (strtolower($match[1]) !== 'https' && !Client::isLoopbackHost(strtolower($match[2]))) {
            return null;
        }

        return rtrim($value, '/');
    }
}
