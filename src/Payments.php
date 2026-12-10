<?php

declare(strict_types=1);

namespace Nuvion\Laravel;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Nuvion\Client;
use Nuvion\Exception\NotFoundException;
use Nuvion\Laravel\Events\PaymentFailed;
use Nuvion\Laravel\Events\PaymentNeedsReview;
use Nuvion\Laravel\Events\PaymentPaid;
use Nuvion\Laravel\Models\Payment;
use RuntimeException;
use Throwable;

/**
 * Takes payments and keeps them in line with Nuvion. Every status change comes from a record read from Nuvion with your
 * key, never from a return URL or a webhook body.
 */
class Payments
{
    /** Deposits are looked for on bank transfers this young; older ones need a person. */
    private const TRANSFER_DAYS = 7;

    /** Open banking sessions still unfinished after this are no longer re-read by the scan. */
    private const SESSION_DAYS = 3;

    public function __construct(private readonly Client $client) {}

    /**
     * Starts, or resumes, a hosted open banking payment. Send the payer to `checkout_url` when it is set.
     * `$key` is your own id for what is being paid (such as "order-42"): calling again with it never makes a second
     * payment, and a failed, cancelled or expired one gets a fresh attempt.
     */
    public function openBanking(string $key, int $amount, string $currency, string $returnUrl, ?string $country = null, ?string $narration = null): Payment
    {
        $currency = strtoupper($currency);
        $account = $this->account($currency);
        $country ??= $currency === 'GBP' ? 'GB' : throw new InvalidArgumentException("country is required for $currency: it picks the banks the payer can choose.");

        return Cache::lock("nuvion:pay:$key", 60)->block(10, function () use ($key, $amount, $currency, $account, $country, $returnUrl, $narration): Payment {
            $payment = $this->record($key, Payment::OPEN_BANKING, $amount, $currency, $account, null);
            if ($payment->status === 'pending' && $payment->session_id !== null) {
                $payment = $this->confirm($payment);
                if ($payment->status === 'pending') {
                    return $payment;
                }
            }
            if (in_array($payment->status, ['paid', 'review'], true)) {
                return $payment;
            }
            // A new attempt. If an earlier create got no answer, nobody was shown its checkout page, so it cannot be paid.
            $payment->update(['status' => 'pending', 'reference' => Matching::newReference(), 'session_id' => null, 'checkout_url' => null]);
            $session = $this->client->fundingSessions->create([
                'account_id' => $payment->account_id,
                'amount' => $amount,
                'currency' => $currency,
                'country_code' => $country,
                'funding_type' => 'open-banking',
                'redirect_url' => $returnUrl,
                'unique_reference' => $payment->reference,
                'narration' => $narration ?? $key,
            ]);
            $url = (string) ($session['checkout_url'] ?? '');
            if (! isset($session['id']) || ! str_starts_with($url, 'https://')) {
                throw new RuntimeException('Nuvion returned no checkout page for the payment.');
            }
            $payment->update(['session_id' => (string) $session['id'], 'checkout_url' => $url]);

            return $payment;
        });
    }

    /**
     * A bank transfer: show the payer `receivingDetails()`, the exact amount and `reference`. `$payerName` lets a deposit
     * whose bank dropped the reference be matched by amount and sender name.
     */
    public function bankTransfer(string $key, int $amount, string $currency, ?string $payerName = null): Payment
    {
        $currency = strtoupper($currency);

        return $this->record($key, Payment::BANK_TRANSFER, $amount, $currency, $this->account($currency), $payerName);
    }

    /**
     * Where the payer sends a bank transfer. Nuvion issues the details on request and may take a moment: the first call
     * asks for them and returns null until they are active.
     *
     * @return array<string, mixed>|null the account details record as Nuvion returned it
     */
    public function receivingDetails(string $currency): ?array
    {
        $account = $this->account(strtoupper($currency));
        $cache = "nuvion:details:$account";
        $cached = Cache::get($cache);
        if (is_array($cached)) {
            return $cached;
        }
        $asked = false;
        foreach ($this->client->accountDetails->all(['account_id' => $account]) as $row) {
            $asked = true;
            if (($row['status'] ?? '') === 'active' && (($row['account_number'] ?? '') !== '' || ($row['iban'] ?? '') !== '')) {
                Cache::put($cache, $row, now()->addHour());

                return $row;
            }
        }
        if (! $asked) {
            $this->client->accountDetails->create(['account_id' => $account]);
        }

        return null;
    }

    /** Reads an open banking payment's session from Nuvion and settles it. Call it when the payer comes back. */
    public function confirm(Payment $payment): Payment
    {
        if ($payment->method !== Payment::OPEN_BANKING || $payment->status !== 'pending' || $payment->session_id === null) {
            return $payment->refresh();
        }
        try {
            $session = $this->client->fundingSessions->get($payment->session_id);
        } catch (NotFoundException) {
            $this->transition($payment, ['status' => 'review'], new PaymentNeedsReview($payment, 'Nuvion has no record of this session under the current key.'));

            return $payment->refresh();
        }
        if (($session['id'] ?? null) !== $payment->session_id) {
            return $payment->refresh();
        }

        match ($session['status'] ?? '') {
            'settled' => (int) ($session['amount'] ?? -1) === $payment->amount && ($session['currency'] ?? '') === $payment->currency
                ? $this->transition($payment, ['status' => 'paid', 'paid_at' => now()], new PaymentPaid($payment))
                : $this->transition($payment, ['status' => 'review'], new PaymentNeedsReview($payment, 'Nuvion settled a different amount: '.($session['amount'] ?? '?').' '.($session['currency'] ?? '?'))),
            'failed', 'expired', 'cancelled' => $this->transition($payment, ['status' => $session['status']], new PaymentFailed($payment)),
            'awaiting_user' => null,
            // processing, pending_settlement: the payer has approved, so do not send them to pay again.
            default => $payment->update(['checkout_url' => null]),
        };

        return $payment->refresh();
    }

    /** Confirms the payment that owns a funding session, if one does. */
    public function confirmSession(string $sessionId): void
    {
        $payment = Payment::where('session_id', $sessionId)->first();
        if ($payment !== null) {
            $this->confirm($payment);
        }
    }

    /** Everything a lost webhook, or a payer who never came back, would leave behind. */
    public function scan(): void
    {
        $sessions = Payment::where('method', Payment::OPEN_BANKING)->where('status', 'pending')
            ->whereNotNull('session_id')->where('created_at', '>=', now()->subDays(self::SESSION_DAYS))->lazyById();
        foreach ($sessions as $payment) {
            // One payment that cannot be read, or whose listener throws, must not stop the rest.
            rescue(fn () => $this->confirm($payment));
        }
        $this->matchDeposits();
        $this->expireTransfers();
    }

    /** Reads recent deposits and settles the bank transfers they pay. */
    public function matchDeposits(): void
    {
        // One run at a time. A run skipped here is caught by the next scan.
        Cache::lock('nuvion:deposits', 300)->get(function (): void {
            $groups = Payment::where('method', Payment::BANK_TRANSFER)->whereIn('status', ['pending', 'expired'])
                ->where('created_at', '>=', now()->subDays(self::TRANSFER_DAYS))->orderBy('created_at')->get()
                ->groupBy(fn (Payment $p) => $p->account_id.'|'.$p->currency);

            foreach ($groups as $open) {
                /** @var Payment $oldest */
                $oldest = $open->first();
                try {
                    $deposits = $this->client->transfers->all([
                        'account_id' => $oldest->account_id,
                        'currency' => $oldest->currency,
                        'type' => 'inflow',
                        'status' => 'successful',
                        'date_from' => $oldest->created_at->copy()->utc()->subHour()->format('Y-m-d\TH:i:s\Z'),
                        'limit' => 100,
                    ]);
                    foreach ($deposits as $deposit) {
                        rescue(fn () => $this->claim(array_values($open->all()), $deposit));
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /** Marks unpaid bank transfers past `transfer_expire_hours` as expired. */
    public function expireTransfers(): void
    {
        $late = Payment::where('method', Payment::BANK_TRANSFER)->where('status', 'pending')
            ->where('created_at', '<', now()->subHours((int) config('nuvion.transfer_expire_hours', 72)))->lazyById();
        foreach ($late as $payment) {
            rescue(fn () => $this->transition($payment, ['status' => 'expired'], new PaymentFailed($payment)));
        }
    }

    /**
     * Finds the one open payment a deposit belongs to. A reference wins. Without one, the exact amount and the sender's
     * name decide, if only one open payment fits; two, or a stranger's name, settle nothing and ask for review.
     *
     * @param  list<Payment>  $open
     * @param  array<string, mixed>  $deposit
     */
    private function claim(array $open, array $deposit): void
    {
        $id = (string) ($deposit['id'] ?? '');
        if ($id === '' || Payment::where('deposit_id', $id)->exists()) {
            return;
        }
        $outcomes = [];
        foreach ($open as $i => $p) {
            $outcomes[$i] = $p->status === 'paid' ? 'ignore' // settled by an earlier deposit of this run
                : Matching::outcome($deposit, $p->account_id, $p->currency, $p->amount, $p->reference, (int) $p->created_at->getTimestampMs(), $p->payer_name);
        }
        $refs = Matching::findReferences((string) ($deposit['narration'] ?? ''));
        foreach ($open as $i => $p) {
            if (in_array($p->reference, $refs, true)) {
                if ($outcomes[$i] === 'paid') {
                    $this->settle($p, $id);
                } elseif ($outcomes[$i] === 'mismatch') {
                    $this->review($p, $id, 'A deposit quotes this reference but not the amount: '.($deposit['amount'] ?? '?').' '.($deposit['currency'] ?? '?'));
                }

                return;
            }
        }
        // A reference that belongs to any payment, paid or not, makes this that payment's money.
        if ($refs !== [] && Payment::whereIn('reference', $refs)->exists()) {
            return;
        }
        $hits = array_keys($outcomes, 'paid', true);
        if (count($hits) === 1) {
            $this->settle($open[$hits[0]], $id);

            return;
        }
        $why = count($hits) > 1
            ? 'A deposit without a reference fits more than one payment.'
            : 'A deposit of this amount arrived without the reference, from a sender whose name is not the payer\'s.';
        foreach ($hits !== [] ? $hits : array_keys($outcomes, 'name', true) as $i) {
            $this->review($open[$i], $id, $why);
        }
    }

    private function settle(Payment $payment, string $depositId): void
    {
        try {
            $this->transition($payment, ['status' => 'paid', 'paid_at' => now(), 'deposit_id' => $depositId], new PaymentPaid($payment), ['pending', 'expired']);
        } catch (UniqueConstraintViolationException) {
            // Another run gave this deposit to a payment first: one deposit pays one payment.
        }
    }

    /** Asks for review once per deposit and payment, however often the same deposit is read. */
    private function review(Payment $payment, string $depositId, string $reason): void
    {
        $seen = $payment->review_deposits ?? [];
        if (in_array($depositId, $seen, true)) {
            return;
        }
        DB::transaction(function () use ($payment, $depositId, $reason, $seen): void {
            $payment->update(['review_deposits' => [...$seen, $depositId]]);
            event(new PaymentNeedsReview($payment, $reason, $depositId));
        });
    }

    /**
     * Moves a payment on, once. The change and its event share a transaction: a listener that throws undoes the change,
     * so the next check delivers the event again.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $from
     */
    private function transition(Payment $payment, array $values, object $event, array $from = ['pending']): void
    {
        DB::transaction(function () use ($payment, $values, $event, $from): void {
            $query = Payment::whereKey($payment->getKey())->whereIn('status', $from);
            if ($payment->session_id !== null) {
                $query->where('session_id', $payment->session_id); // a read of an older attempt must not touch a newer one
            }
            if ($query->update($values + ['checkout_url' => null]) === 1) {
                $payment->refresh();
                event($event);
            }
        });
    }

    /** The payment for `$key`, made on first use. The unique index decides a race between two requests. */
    private function record(string $key, string $method, int $amount, string $currency, string $account, ?string $payer): Payment
    {
        if ($key === '' || $amount < 1) {
            throw new InvalidArgumentException('A key and a positive amount in the smallest currency unit are required.');
        }
        $payment = Payment::createOrFirst(['key' => $key], [
            'method' => $method,
            'reference' => Matching::newReference(),
            'amount' => $amount,
            'currency' => $currency,
            'account_id' => $account,
            'status' => 'pending',
            'payer_name' => $payer,
        ]);
        if ($payment->method !== $method || $payment->amount !== $amount || $payment->currency !== $currency) {
            throw new InvalidArgumentException("The key \"$key\" already belongs to a different payment. Use a new key.");
        }

        return $payment;
    }

    private function account(string $currency): string
    {
        $account = config("nuvion.accounts.$currency");

        return is_string($account) && $account !== ''
            ? $account
            : throw new InvalidArgumentException("No receiving account is set for $currency in config/nuvion.php.");
    }
}
