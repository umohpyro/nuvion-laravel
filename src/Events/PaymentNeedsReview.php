<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Events;

use Nuvion\Laravel\Models\Payment;

/** Money may have arrived but does not fit the payment: a person has to look. Nothing was marked paid. */
final class PaymentNeedsReview
{
    public function __construct(
        public readonly Payment $payment,
        public readonly string $reason,
        public readonly ?string $depositId = null,
    ) {}
}
