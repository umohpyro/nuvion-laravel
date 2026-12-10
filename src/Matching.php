<?php

declare(strict_types=1);

namespace Nuvion\Laravel;

use Illuminate\Support\Str;

/** How a deposit is matched to a bank transfer payment. The same rules as the Nuvion WooCommerce plugin. */
final class Matching
{
    // Letters and digits a person can copy without mixing up (no I, O, 0 or 1).
    private const CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** "NV" and ten characters, safe on every bank's reference field. */
    public static function newReference(): string
    {
        $out = 'NV';
        for ($i = 0; $i < 10; $i++) {
            $out .= self::CHARS[random_int(0, 31)];
        }

        return $out;
    }

    /**
     * Every reference inside what the sender wrote. Banks change case and drop spaces and punctuation, so the text is
     * compared with those removed. A caller keeps only the ones it knows.
     *
     * @return list<string>
     */
    public static function findReferences(string $narration): array
    {
        $squeezed = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $narration));
        preg_match_all('/(?=(NV[A-HJ-NP-Z2-9]{10}))/', $squeezed, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * Order, case, accents, punctuation and middle names do not matter ("Lovelace, Ada" matches "ADA B LOVELACE").
     * Every word of the shorter name has to be in the longer one, and a one-word name only matches a one-word name.
     */
    public static function namesMatch(string $a, string $b): bool
    {
        $tokens = static fn (string $name): array => array_values(array_unique(array_filter(
            preg_split('/[^A-Z]+/', strtoupper(Str::ascii($name))) ?: [],
            static fn (string $t): bool => strlen($t) > 1,
        )));
        $x = $tokens($a);
        $y = $tokens($b);
        if ($x === [] || $y === []) {
            return false;
        }
        [$short, $long] = count($x) <= count($y) ? [$x, $y] : [$y, $x];

        return (count($short) >= 2 || count($long) === 1) && array_diff($short, $long) === [];
    }

    /**
     * What Nuvion's record of a deposit means for a payment.
     *
     * A deposit that quotes the reference is matched by it. One that does not (some rails, Nigerian NIP for one, keep only
     * the sender's name) is matched only by its exact amount, if it arrived after the payment was made and the sender's name
     * agrees with the payer's. Without a payer name only the reference matches.
     *
     * @param  array<string, mixed>  $deposit  the transfer as Nuvion returned it
     * @return 'paid'|'mismatch'|'name'|'ignore' mismatch: quotes the reference, wrong amount. name: right amount, other sender.
     */
    public static function outcome(array $deposit, string $account, string $currency, int $amount, string $reference, int $sinceMs, ?string $payer): string
    {
        // Money moved by Nuvion itself (between its accounts, or an open banking session) is never a customer's transfer.
        if (($deposit['type'] ?? '') !== 'inflow' || ($deposit['status'] ?? '') !== 'successful' || ($deposit['account_id'] ?? '') !== $account
            || in_array($deposit['payment_type'] ?? '', ['book-transfer', 'funding-session'], true)) {
            return 'ignore';
        }
        $narration = (string) ($deposit['narration'] ?? '');
        $exact = ($deposit['currency'] ?? '') === $currency && (int) ($deposit['amount'] ?? -1) === $amount;
        if (in_array($reference, self::findReferences($narration), true)) {
            return $exact ? 'paid' : 'mismatch';
        }
        if (! $exact || $payer === null || $payer === '' || (int) ($deposit['created'] ?? 0) < $sinceMs) {
            return 'ignore';
        }

        return self::namesMatch($payer, $narration) ? 'paid' : 'name';
    }
}
