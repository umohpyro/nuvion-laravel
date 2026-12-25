# Nuvion for Laravel

[![Packagist](https://img.shields.io/packagist/v/umohpyro/nuvion-laravel)](https://packagist.org/packages/umohpyro/nuvion-laravel)
[![CI](https://github.com/umohpyro/nuvion-laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/umohpyro/nuvion-laravel/actions/workflows/ci.yml)
[![MIT licence](https://img.shields.io/github/license/umohpyro/nuvion-laravel)](LICENSE)

Take payments with [Nuvion](https://docs.nuvion.co) in a Laravel app: open banking and bank transfer, with verified webhooks. It is built on the [`umohpyro/nuvion`](https://github.com/umohpyro/nuvion-php) PHP SDK.

An **unofficial**, early (0.1) project, not endorsed by Nuvion. Open banking, bank transfer and webhooks have been run against the Nuvion sandbox, not production.

Needs PHP 8.2+ and Laravel 12 or 13 (13 needs PHP 8.3+).

## Try it

**[nuvion-laravel.umoh.name.ng](https://nuvion-laravel.umoh.name.ng)** runs the package on your own sandbox key: pay by open banking or bank transfer and watch the events arrive. Its code is in [`example/`](example), and `docker build -f example/Dockerfile .` builds it.

## Install

```bash
composer require umohpyro/nuvion-laravel
php artisan migrate
```

```dotenv
NUVION_API_KEY=            # secret key
NUVION_ENVIRONMENT=sandbox # or production
NUVION_WEBHOOK_SECRET=     # the whole nv_wsk_ secret
NUVION_ACCOUNT_GBP=        # the account that receives GBP (and _EUR, _USD, _NGN)
```

`php artisan vendor:publish --tag=nuvion-config` copies the config file, for more currencies or another webhook path.

Point a Nuvion webhook at `https://your-app.example/nuvion/webhook`, and run [Laravel's scheduler](https://laravel.com/docs/scheduling): the package adds `nuvion:scan` every five minutes, which catches lost webhooks and payers who never come back. Payments are locked and de-duplicated through your cache, so use a cache shared by all your servers.

## Open banking (GBP, EUR)

```php
use Nuvion\Laravel\Payments;

// Amounts are integers in the smallest unit: 2500 is £25.00.
$payment = app(Payments::class)->openBanking(
    key: "order-{$order->id}",
    amount: 2500,
    currency: 'GBP',
    returnUrl: route('orders.return', $order),
    // country: 'DE',   required for EUR
);

return $payment->checkout_url
    ? redirect()->away($payment->checkout_url)
    : redirect()->route('orders.show', $order);   // already paid, or on its way
```

`key` is your own id for what is being paid. Calling again with it never starts a second payment; a failed, cancelled or expired one gets a fresh attempt.

`returnUrl` must be a public https address: Nuvion refuses one such as `http://127.0.0.1:8000`.

The payer comes back to `returnUrl` whether or not they paid, so ask Nuvion, never the URL. Look the payment up from your own order:

```php
use Nuvion\Laravel\Models\Payment;

$payment = app(Payments::class)->confirm(Payment::where('key', "order-{$order->id}")->firstOrFail());
$payment->status;   // pending, paid, review, failed, cancelled or expired
```

## Bank transfer

```php
$payments = app(Payments::class);
$payment = $payments->bankTransfer("order-{$order->id}", 2500, 'GBP', payerName: $order->customer_name);
$details = $payments->receivingDetails('GBP');   // null for a moment the first time
```

Show the payer the account details, the exact amount and `$payment->reference`. A deposit pays the payment when:

- it quotes the reference, for exactly the amount and currency, into that account; or
- the bank dropped the reference, the amount is exact, it arrived after the payment was made, the sender's name agrees with `payerName`, and no other open payment fits.

A wrong amount, a different name or two possible payments settle nothing and raise `PaymentNeedsReview`. A transfer unpaid after 72 hours is marked `expired`; a deposit that arrives within 7 days of the payment being created still pays it.

Not covered: refunds, part payments, a second deposit for an already paid reference, and deposits more than 7 days after the payment. Check those in Nuvion.

## Events

Listen to these in `Nuvion\Laravel\Events`:

| Event | When |
|---|---|
| `PaymentPaid` | Nuvion confirms the money. Fulfil the order here. |
| `PaymentFailed` | `status` is failed, cancelled or expired. |
| `PaymentNeedsReview` | Something arrived that does not fit. `reason` says what. |
| `WebhookReceived` | Any signed webhook, once. Read the record from Nuvion before acting on it. |

Payment events fire once. Listeners run in the same database transaction as the status change: if one throws, the payment stays as it was and the next check fires the event again. Set `$afterCommit = true` on queued listeners.

## Development

```bash
composer install
composer test
composer analyse
```

## Related

- [`umohpyro/nuvion`](https://github.com/umohpyro/nuvion-php): the PHP SDK this package is built on, for everything else in the API.
- Not on PHP? The same API has unofficial clients for [Node.js](https://github.com/umohpyro/nuvion-node),
  [Python](https://github.com/umohpyro/nuvion-python), [Go](https://github.com/umohpyro/nuvion-go) and [Rust](https://github.com/umohpyro/nuvion-rust).

## Licence

[MIT](LICENSE).
