<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Events;

/**
 * The bill was paid (status PAID). Mark the order paid once, after checking merchant_ref and amount.
 */
final class PaymentSucceeded extends CallbackReceived
{
}
