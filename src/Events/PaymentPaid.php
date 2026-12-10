<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Events;

use Nuvion\Laravel\Models\Payment;

/** Nuvion confirms the money. Fired once per payment: fulfil the order here. */
final class PaymentPaid
{
    public function __construct(public readonly Payment $payment) {}
}
