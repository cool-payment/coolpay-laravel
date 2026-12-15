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
 * A listener that throws makes the answer 500 and releases the (reference, status) mark, so
 * CoolPay's retry fires the listeners again.
 */
final class CallbackController
{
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
        $key = 'coolpay:callback:' . sha1($payload['reference'] . '|' . $payload['status']);
        $ttl = max(60, (int) $this->config->get('coolpay.callback.dedupe_ttl', 604800));
        if (!$store->add($key, time(), $ttl)) {
            return new JsonResponse(['received' => true, 'duplicate' => true]);
        }

        try {
            $this->events->dispatch(new $eventClass($payload));
        } catch (\Throwable $e) {
            $store->forget($key);

            throw $e;
        }

        return new JsonResponse(['received' => true]);
    }
}
