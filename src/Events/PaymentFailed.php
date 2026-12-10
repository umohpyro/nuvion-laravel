<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Events;

use Nuvion\Laravel\Models\Payment;

/** The payment will not complete as it stands: `$payment->status` is failed, cancelled or expired. */
final class PaymentFailed
{
    public function __construct(public readonly Payment $payment) {}
}
