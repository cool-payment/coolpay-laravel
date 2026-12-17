<?php

declare(strict_types=1);

namespace CoolPay\Laravel;

use CoolPay\Client;
use CoolPay\Exception\CoolPayException;
use CoolPay\Exception\ValidationException;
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
 * `<prefix>-<order>-<amount>-<attempt>`, the attempt one higher than the stored one. `amount` and `attempt`
 * may come back from storage as digit strings (key-value tables, Redis, BIGINT columns).
 *
 * The attempt also moves on, up to MAX_TRIES keys per call, when CoolPay refuses a key because it was used
 * with another body (a session was created but its answer was never stored, then the order changed at the
 * same amount), and when CoolPay replays a session that already expired (the stored attempt was lost).
 *
 * A replaced session is not dead: its bills stay payable until its own `expires_at`, and a late payment can
 * still complete it. So the result keeps every session of the order under `sessions` (id, mode, expires_at;
 * the newest MAX_SESSIONS), and allEnded() tells when all of them have passed their end, the earliest moment
 * to cancel the order. A PAID callback for any of them must still be applied.
 */
final class CheckoutSessions
{
    /** A stored session is reused only while at least this many seconds remain. */
    public const MIN_REMAINING_SECONDS = 1200;

    /** Keys tried per call before the refusal is passed on. */
    public const MAX_TRIES = 5;

    /** Sessions kept in `sessions`, the newest last. */
    public const MAX_SESSIONS = 20;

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
     * @return array{id: string, token: string, amount: int, mode: string, expires_at: string, attempt: int, reused: bool, sessions: list<array{id: string, mode: string, expires_at: string}>}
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
            /** @var array{id: string, token: string, mode: string, expires_at: string} $stored */
            return [
                'id' => $stored['id'],
                'token' => $stored['token'],
                'amount' => $amount,
                'mode' => $stored['mode'],
                'expires_at' => $stored['expires_at'],
                'attempt' => (int) self::whole($stored['attempt'] ?? null),
                'reused' => true,
                'sessions' => self::knownSessions($stored),
            ];
        }

        // The stored attempt counts even when the rest of the stored data is unusable: starting again at 1 would
        // replay the first session of this order and amount, which may have expired.
        $attempt = (self::whole($stored['attempt'] ?? null) ?? 0) + 1;
        for ($try = 1; ; $try++, $attempt++) {
            try {
                $session = $this->client->checkoutSessions->create($params, [
                    'idempotency_key' => $keyPrefix . '-' . $orderId . '-' . $amount . '-' . $attempt,
                ]);
            } catch (ValidationException $e) {
                if (!$e->isIdempotencyKeyReused() || $try >= self::MAX_TRIES) {
                    throw $e;
                }
                continue;
            }
            if ($try >= self::MAX_TRIES || !self::replayedExpired($session)) {
                break;
            }
        }

        $created = [
            'id' => (string) $session['id'],
            'token' => (string) $session['token'],
            'amount' => $amount,
            'mode' => (string) ($session['mode'] ?? $this->client->mode()),
            'expires_at' => (string) $session['expires_at'],
            'attempt' => $attempt,
            'reused' => false,
        ];
        $sessions = self::knownSessions($stored);
        $sessions = array_values(array_filter($sessions, static fn (array $known): bool => $known['id'] !== $created['id']));
        $sessions[] = ['id' => $created['id'], 'mode' => $created['mode'], 'expires_at' => $created['expires_at']];

        return $created + ['sessions' => array_slice($sessions, -self::MAX_SESSIONS)];
    }

    /**
     * Whether every known session of the order has passed its `expires_at`: only then may the order be cancelled
     * (a bill-level payment.failed or payment.expired is not enough). False when no session is known or an end
     * cannot be read. A late payment can still complete an ended session, so apply a later PAID callback anyway.
     *
     * Real money is never cancelled on an assumption: a test key cannot read a live session, so while the configured
     * key is a test key, an order with a `live` session never counts as ended by the clock (false). It is settled once
     * the application is back on its live key. A sandbox session under a live key still ends by its clock, and so does
     * a session whose mode is unknown ('', older stored data).
     *
     * @param array<string, mixed>|null $stored what forOrder() returned last time for this order
     */
    public function allEnded(?array $stored): bool
    {
        $sessions = self::knownSessions($stored);
        if ($sessions === []) {
            return false;
        }
        if ($this->client->mode() === 'sandbox') {
            foreach ($sessions as $session) {
                if ($session['mode'] === 'live') {
                    return false;
                }
            }
        }
        foreach ($sessions as $session) {
            try {
                if (Carbon::parse($session['expires_at'])->getTimestamp() > Carbon::now()->getTimestamp()) {
                    return false;
                }
            } catch (\Throwable $e) {
                return false;
            }
        }

        return true;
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
        if (self::whole($stored['amount'] ?? null) !== $amount || $stored['mode'] !== $this->client->mode() || self::whole($stored['attempt'] ?? null) === null) {
            return false;
        }
        try {
            $expiresAt = Carbon::parse($stored['expires_at']);
        } catch (\Throwable $e) {
            return false;
        }

        return $expiresAt->getTimestamp() - Carbon::now()->getTimestamp() >= self::MIN_REMAINING_SECONDS;
    }

    /**
     * A positive whole number given as an int or as a string of digits (as storage may return it), otherwise null.
     */
    private static function whole(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Whether CoolPay answered with a session that is already over: a new session never is, so this is the replayed
     * answer of an earlier request with the same key.
     *
     * @param array<string, mixed> $session
     */
    private static function replayedExpired(array $session): bool
    {
        try {
            return Carbon::parse((string) ($session['expires_at'] ?? ''))->getTimestamp() <= Carbon::now()->getTimestamp();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The sessions of the order known from stored data: the `sessions` list plus the stored current session (data
     * stored before the list existed has only that one).
     *
     * @param array<string, mixed>|null $stored
     *
     * @return list<array{id: string, mode: string, expires_at: string}>
     */
    private static function knownSessions(?array $stored): array
    {
        $known = [];
        $entries = is_array($stored['sessions'] ?? null) ? $stored['sessions'] : [];
        if ($stored !== null) {
            $entries[] = $stored;
        }
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || $entry['id'] === '' || !is_string($entry['expires_at'] ?? null)) {
                continue;
            }
            $known[$entry['id']] ??= [
                'id' => $entry['id'],
                'mode' => is_string($entry['mode'] ?? null) ? $entry['mode'] : '',
                'expires_at' => $entry['expires_at'],
            ];
        }

        return array_slice(array_values($known), -self::MAX_SESSIONS);
    }
}
