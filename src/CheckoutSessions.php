<?php

declare(strict_types=1);

namespace CoolPay\Laravel;

use CoolPay\Client;
use CoolPay\Exception\CoolPayException;
use Illuminate\Support\Carbon;

/**
 * One checkout session per order, reused while it can still be paid.
 *
 * CoolPay replays the stored answer of an Idempotency-Key for 24 hours: the same key with the same body
 * returns the first session even after it expired, and the same key with another body is refused (422).
 * So a key made only of order and amount would hand out an expired session. This helper keeps the
 * session with the order instead:
 *
 *     $session = app(CheckoutSessions::class)->forOrder($order->number, $params, $order->coolpay_session);
 *     $order->update(['coolpay_session' => $session]);   // a json/array cast column
 *     return view('checkout', ['token' => $session['token']]);
 *
 * The stored session is reused while the amount and the key's mode are the same and at least
 * MIN_REMAINING_SECONDS remain (QRIS needs 15 minutes). Otherwise a new session is created with the key
 * `<prefix>-<order>-<amount>-<attempt>`, the attempt one higher than the stored one.
 */
final class CheckoutSessions
{
    /** A stored session is reused only while at least this many seconds remain. */
    public const MIN_REMAINING_SECONDS = 1200;

    public function __construct(private readonly Client $client)
    {
    }

    /**
     * The session to show for an order: the stored one while it can still be paid, otherwise a new one.
     * Store the returned array with the order and pass it back as $stored next time.
     *
     * @param string|int                $orderId an identifier of the order, for example its number
     * @param array<string, mixed>      $params  the checkoutSessions->create() parameters; `amount` is required
     * @param array<string, mixed>|null $stored  what this method returned last time for this order, or null
     *
     * @return array{id: string, token: string, amount: int, mode: string, expires_at: string, attempt: int, reused: bool}
     *
     * @throws CoolPayException          when CoolPay refuses or cannot be reached
     * @throws \InvalidArgumentException when the amount, order ID, or prefix is invalid
     */
    public function forOrder(string|int $orderId, array $params, ?array $stored = null, string $keyPrefix = 'order'): array
    {
        $amount = $params['amount'] ?? null;
        if (!is_int($amount) || $amount <= 0) {
            throw new \InvalidArgumentException('The checkout session amount must be a positive integer (whole rupiah).');
        }
        $orderId = (string) $orderId;
        if (preg_match('/^[\x21-\x7E]{1,120}$/', $orderId) !== 1 || preg_match('/^[\x21-\x7E]{1,60}$/', $keyPrefix) !== 1) {
            throw new \InvalidArgumentException('The order ID (1-120) and key prefix (1-60) must be printable ASCII without spaces.');
        }

        if ($stored !== null && $this->reusable($stored, $amount)) {
            /** @var array{id: string, token: string, amount: int, mode: string, expires_at: string, attempt: int} $stored */
            return [
                'id' => $stored['id'],
                'token' => $stored['token'],
                'amount' => $stored['amount'],
                'mode' => $stored['mode'],
                'expires_at' => $stored['expires_at'],
                'attempt' => $stored['attempt'],
                'reused' => true,
            ];
        }

        $previous = $stored['attempt'] ?? 0;
        $attempt = (is_int($previous) && $previous > 0 ? $previous : 0) + 1;
        $session = $this->client->checkoutSessions->create($params, [
            'idempotency_key' => $keyPrefix . '-' . $orderId . '-' . $amount . '-' . $attempt,
        ]);

        return [
            'id' => (string) $session['id'],
            'token' => (string) $session['token'],
            'amount' => $amount,
            'mode' => (string) ($session['mode'] ?? $this->client->mode()),
            'expires_at' => (string) $session['expires_at'],
            'attempt' => $attempt,
            'reused' => false,
        ];
    }

    /**
     * Whether a stored session can be shown again for this amount.
     *
     * @param array<string, mixed> $stored
     */
    public function reusable(array $stored, int $amount): bool
    {
        foreach (['id', 'token', 'mode', 'expires_at'] as $field) {
            if (!is_string($stored[$field] ?? null) || $stored[$field] === '') {
                return false;
            }
        }
        if (($stored['amount'] ?? null) !== $amount || $stored['mode'] !== $this->client->mode() || !is_int($stored['attempt'] ?? null)) {
            return false;
        }
        try {
            $expiresAt = Carbon::parse($stored['expires_at']);
        } catch (\Throwable $e) {
            return false;
        }

        return $expiresAt->getTimestamp() - Carbon::now()->getTimestamp() >= self::MIN_REMAINING_SECONDS;
    }
}
