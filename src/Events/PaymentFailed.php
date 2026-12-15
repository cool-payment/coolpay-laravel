<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Events;

/**
 * The payment failed (status FAILED). Ignore it when the order is already paid: a late payment wins.
 */
final class PaymentFailed extends CallbackReceived
{
}
