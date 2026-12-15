<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Events;

/**
 * The bill expired unpaid (status EXPIRED). Ignore it when the order is already paid: a late payment wins.
 */
final class PaymentExpired extends CallbackReceived
{
}
