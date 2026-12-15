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
use Illuminate\Support\ServiceProvider;

final class CoolPayServiceProvider extends ServiceProvider
{
    /** Version of this package, sent in the User-Agent as CoolPay-Laravel/<version>. */
    public const VERSION = '1.0.0';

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
        $base = rtrim((string) config('coolpay.js_base', 'https://coolpay.id'), '/');

        return '<script src="' . e($base . '/v1/coolpay.js') . '"></script>';
    }
}
