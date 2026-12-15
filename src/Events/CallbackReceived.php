<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Events;

/**
 * A verified CoolPay payment callback. Listen to PaymentSucceeded, PaymentFailed, or PaymentExpired.
 *
 * The payload is the decoded callback body: event, reference, merchant_code, merchant_ref, amount,
 * fee, total_paid, method, status, paid_at, sandbox (and payment_link_id, payment_link_code,
 * payment_type, parent_reference when present).
 */
abstract class CallbackReceived
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(public readonly array $payload)
    {
    }

    /** `payment.succeeded`, `payment.failed`, or `payment.expired`. */
    public function event(): string
    {
        return (string) $this->payload['event'];
    }

    /** The CoolPay reference of the bill, for example `TEST-0007`. One order can have several. */
    public function reference(): string
    {
        return (string) $this->payload['reference'];
    }

    /** `PAID`, `FAILED`, or `EXPIRED`. */
    public function status(): string
    {
        return (string) $this->payload['status'];
    }

    /** Your order number as sent in `merchant_ref`, or null. */
    public function merchantRef(): ?string
    {
        $value = $this->payload['merchant_ref'] ?? null;

        return is_string($value) ? $value : null;
    }

    /** The order amount in whole rupiah: compare it with your order total. */
    public function amount(): ?int
    {
        $value = $this->payload['amount'] ?? null;

        return is_int($value) ? $value : null;
    }

    /** Whether the payment was made with a sandbox key. */
    public function isSandbox(): bool
    {
        return ($this->payload['sandbox'] ?? false) === true;
    }
}
