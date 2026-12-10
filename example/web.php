<?php

use App\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Nuvion\Client;
use Nuvion\Exception\AuthenticationException;
use Nuvion\Exception\NuvionException;
use Nuvion\Laravel\Events\PaymentFailed;
use Nuvion\Laravel\Events\PaymentNeedsReview;
use Nuvion\Laravel\Events\PaymentPaid;
use Nuvion\Laravel\Events\WebhookReceived;
use Nuvion\Laravel\Http\WebhookController;
use Nuvion\Laravel\Models\Payment;
use Nuvion\Laravel\Payments;

if (str_starts_with((string) config('app.url'), 'https://')) {
    URL::forceRootUrl(config('app.url'));
    URL::forceScheme('https');
}

// A page that takes a key is never framed, sniffed or named to other sites.
app('router')->pushMiddlewareToGroup('web', App\SecurityHeaders::class);

// The package's events, written to the visitor's activity panel.
$log = fn (string $title, string $detail) => app()->bound(Workspace::class) ? app(Workspace::class)->log($title, $detail) : null;
Event::listen(PaymentPaid::class, fn (PaymentPaid $e) => $log('PaymentPaid', $e->payment->key));
Event::listen(PaymentFailed::class, fn (PaymentFailed $e) => $log('PaymentFailed', $e->payment->key.' is '.$e->payment->status));
Event::listen(PaymentNeedsReview::class, fn (PaymentNeedsReview $e) => $log('PaymentNeedsReview', $e->payment->key.': '.$e->reason));
Event::listen(WebhookReceived::class, fn (WebhookReceived $e) => $log('Webhook received', (string) ($e->event['event'] ?? '')));

/** The visitor's workspace with its config and database in place, or null when they have not connected. */
$workspace = function (Request $request): ?Workspace {
    $found = Workspace::find($request->session()->get('workspace'));
    $found?->apply();

    return $found;
};

/** Runs $work for a connected visitor and turns a failure into a message on the page. */
$act = function (Request $request, Closure $work) use ($workspace) {
    $ws = $workspace($request);
    if ($ws === null) {
        return redirect('/')->with('error', 'Connect your sandbox first.');
    }
    try {
        return $work($ws) ?? redirect('/');
    } catch (NuvionException|InvalidArgumentException|RuntimeException $e) {
        report($e);

        return redirect('/')->with('error', $e->getMessage());
    }
};

$minor = function (Request $request): int {
    $request->validate(['amount' => ['required', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'numeric', 'min:1']]);

    return (int) round((float) $request->input('amount') * 100);
};

Route::get('/', function (Request $request) use ($workspace) {
    $ws = $workspace($request);

    return view('page', ['ws' => $ws] + ($ws === null ? [] : [
        'payments' => Payment::latest('id')->limit(20)->get(),
        'transfer' => Payment::where('method', Payment::BANK_TRANSFER)->where('status', 'pending')->latest('id')->first(),
        'details' => rescue(fn () => app(Payments::class)->receivingDetails('GBP')),
    ]));
});

Route::post('/connect', function (Request $request) {
    $key = trim((string) $request->input('key'));
    try {
        $ws = Workspace::connect($key);
    } catch (AuthenticationException) {
        return redirect('/')->with('error', 'The sandbox did not accept that key. Use a sandbox secret key, not a production or publishable one.');
    } catch (NuvionException|InvalidArgumentException|RuntimeException $e) {
        return redirect('/')->with('error', $e->getMessage());
    }
    $request->session()->regenerate();
    $request->session()->put('workspace', $ws->id);

    return redirect('/');
})->middleware('throttle:6,1');

Route::post('/forget', function (Request $request) use ($workspace) {
    $workspace($request)?->forget();
    $request->session()->invalidate();

    return redirect('/')->with('notice', 'Your key and payments were removed from this app.');
});

Route::post('/pay', fn (Request $request) => $act($request, function () use ($request, $minor) {
    $key = 'order-'.Str::lower(Str::random(6));
    $payment = app(Payments::class)->openBanking($key, $minor($request), 'GBP', url("/return/$key"));

    return redirect()->away((string) $payment->checkout_url);
}))->middleware('throttle:20,1');

Route::get('/return/{key}', fn (Request $request, string $key) => $act($request, function () use ($key) {
    $payment = app(Payments::class)->confirm(Payment::where('key', $key)->firstOrFail());

    return redirect('/')->with('notice', "$key is {$payment->status}, read from Nuvion just now.");
}));

Route::post('/transfer', fn (Request $request) => $act($request, function (Workspace $ws) use ($request, $minor) {
    $request->validate(['payer' => ['required', 'string', 'max:60']]);
    $payment = app(Payments::class)->bankTransfer('invoice-'.Str::lower(Str::random(6)), $minor($request), 'GBP', $request->string('payer')->toString());
    $ws->log('Bank transfer started', $payment->key.' with reference '.$payment->reference);
    app(Payments::class)->receivingDetails('GBP'); // asks for the details the first time
}))->middleware('throttle:20,1');

// Plays the payer: another of the visitor's sandbox accounts sends the money over the bank rail.
Route::post('/simulate/{key}', fn (Request $request, string $key) => $act($request, function (Workspace $ws) use ($request, $key) {
    $payment = Payment::where('key', $key)->firstOrFail();
    $details = app(Payments::class)->receivingDetails('GBP');
    if ($ws->data['payer'] === null || $details === null) {
        throw new RuntimeException('This needs the receiving details and a second GBP account with at least £10 in it.');
    }
    $client = app(Client::class);
    if (! isset($ws->data['payee'])) {
        $counterparty = $client->counterparties->create([
            'type' => 'business', 'nickname' => 'Laravel example payee',
            'profile' => [
                'legal_name' => $details['beneficiary_name'], 'relationship' => 'supplier', 'email' => 'payee@example.com',
                'registered_address' => ['line1' => '1 Test Street', 'city' => 'London', 'state_or_province' => 'London', 'postal_code' => 'EC1A 1AA', 'country' => 'GB'],
            ],
        ]);
        $detail = $client->paymentDetails->create([
            'counterparty_id' => $counterparty['id'], 'payment_method' => 'bank-transfer', 'currency' => 'GBP', 'country' => 'GB',
            'account_holder_name' => $details['beneficiary_name'], 'account_number' => $details['account_number'],
            'bank_name' => $details['issuer']['name'] ?? 'Bank', 'sort_code' => $details['issuer']['code'] ?? '',
        ]);
        $ws->data['payee'] = ['counterparty_id' => $counterparty['id'], 'payment_detail_id' => $detail['id']];
        $ws->save();
    }
    $quote = $request->boolean('reference');
    $client->transfers->send($ws->data['payee'] + [
        'account_id' => $ws->data['payer'], 'amount' => $payment->amount, 'currency' => 'GBP', 'payment_type' => 'bank-transfer',
        'narration' => $quote ? $payment->reference : (string) $payment->payer_name,
        'unique_reference' => $payment->key.'-'.Str::lower(Str::random(6)),
    ]);
    $ws->log('Test deposit sent', $quote ? "quoting {$payment->reference}" : 'without the reference, as '.$payment->payer_name);

    return redirect('/')->with('notice', 'Sent. It usually arrives within a minute; this page updates by itself.');
}))->middleware('throttle:6,1');

// The page asks every few seconds. Nuvion is read at most every 15 seconds per visitor.
Route::get('/live', function (Request $request) use ($workspace) {
    $ws = $workspace($request);
    abort_if($ws === null, 404);
    if (Payment::where('status', 'pending')->exists() && Cache::add("live:{$ws->id}", 1, 15)) {
        rescue(fn () => app(Payments::class)->scan());
    }

    return view('live', ['ws' => $ws, 'payments' => Payment::latest('id')->limit(20)->get()]);
});

Route::post('/hooks/{id}', function (Request $request, string $id) {
    $ws = Workspace::find($id);
    abort_if($ws === null, 404);
    $ws->apply();

    return app(WebhookController::class)($request);
});
