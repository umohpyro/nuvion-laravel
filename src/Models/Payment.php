<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $key
 * @property string $method
 * @property string $reference
 * @property int $amount
 * @property string $currency
 * @property string $account_id
 * @property string $status pending, paid, review, failed, cancelled or expired
 * @property string|null $payer_name
 * @property string|null $session_id
 * @property string|null $checkout_url set while the payer still has to approve an open banking payment
 * @property string|null $deposit_id
 * @property list<string>|null $review_deposits
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class Payment extends Model
{
    public const OPEN_BANKING = 'open-banking';

    public const BANK_TRANSFER = 'bank-transfer';

    protected $table = 'nuvion_payments';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'integer',
        'review_deposits' => 'array',
        'paid_at' => 'datetime',
    ];

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }
}
