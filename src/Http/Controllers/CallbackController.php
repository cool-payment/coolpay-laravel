<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Http\Controllers;

use CoolPay\Laravel\Events\PaymentExpired;
use CoolPay\Laravel\Events\PaymentFailed;
use CoolPay\Laravel\Events\PaymentSucceeded;
use CoolPay\Laravel\Http\CallbackVerifier;
use CoolPay\Webhook;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * POST {coolpay.callback.path}: verifies the callback, fires PaymentSucceeded, PaymentFailed, or
 * PaymentExpired once per (reference, status), and answers 200.
 *
 * PaymentFailed and PaymentExpired are not fired for a reference this app has already seen PAID
 * (within the dedupe TTL): a late FAILED or EXPIRED never reaches listeners after the payment.
 *
 * The (reference, status) is marked handled only AFTER every listener returned. While the listeners
 * run, a short "busy" mark (BUSY_SECONDS) answers a second delivery of the same callback 503, so
 * CoolPay retries it later. A listener that throws makes the answer 500 and releases the busy mark;
 * a request that dies inside a listener (fatal error, timeout, exit) leaves only the busy mark,
 * which expires. Either way the retry fires the listeners again: a payment the application did not
 * record is never swallowed as a duplicate. Listeners must therefore be idempotent.
 */
final class CallbackController
{
    /** How long a delivery that is being handled holds off a second delivery of the same callback. */
    public const BUSY_SECONDS = 60;

    private const EVENTS = [
        Webhook::EVENT_PAYMENT_SUCCEEDED => PaymentSucceeded::class,
        Webhook::EVENT_PAYMENT_FAILED => PaymentFailed::class,
        Webhook::EVENT_PAYMENT_EXPIRED => PaymentExpired::class,
    ];

    public function __construct(
        private readonly CallbackVerifier $verifier,
        private readonly Dispatcher $events,
        private readonly CacheFactory $cache,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $this->verifier->verify($request);

        $eventClass = self::EVENTS[$payload['event']] ?? null;
        if ($eventClass === null) {
            $this->logger->info('CoolPay callback with an unknown event ignored.', [
                'event' => $payload['event'],
                'reference' => $payload['reference'],
            ]);

            return new JsonResponse(['received' => true, 'handled' => false]);
        }

        $store = $this->cache->store($this->config->get('coolpay.callback.cache_store') ?: null);
        if ($eventClass !== PaymentSucceeded::class && $store->has(self::markKey($payload['reference'], Webhook::STATUS_PAID))) {
            $this->logger->info('CoolPay callback ignored: the reference was already paid.', [
                'event' => $payload['event'],
                'reference' => $payload['reference'],
            ]);

            return new JsonResponse(['received' => true, 'ignored' => 'already_paid']);
        }

        $key = self::markKey($payload['reference'], $payload['status']);
        if ($store->has($key)) {
            return new JsonResponse(['received' => true, 'duplicate' => true]);
        }
        // Another delivery of this callback is still running its listeners: let CoolPay retry later.
        if (!$store->add($key . ':busy', time(), self::BUSY_SECONDS)) {
            return new JsonResponse(['error' => 'busy'], 503);
        }

        try {
            $this->events->dispatch(new $eventClass($payload));
        } catch (\Throwable $e) {
            $store->forget($key . ':busy');

            throw $e;
        }

        $ttl = max(60, (int) $this->config->get('coolpay.callback.dedupe_ttl', 604800));
        $store->put($key, time(), $ttl);
        $store->forget($key . ':busy');

        return new JsonResponse(['received' => true]);
    }

    /** Cache key of the (reference, status) mark. */
    private static function markKey(string $reference, string $status): string
    {
        return 'coolpay:callback:' . sha1($reference . '|' . $status);
    }
}
