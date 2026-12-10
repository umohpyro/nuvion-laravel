<!doctype html>
<html lang="en" data-theme="system">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Nuvion for Laravel: example</title>
  <meta name="description" content="Open banking and bank transfer payments with Nuvion in a Laravel app. Sandbox only, with your own key.">
  <script>document.documentElement.dataset.theme = localStorage.getItem('theme') || 'system';</script>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;600;700;800&family=Geist+Mono:wght@400;500&display=swap">
  <link rel="stylesheet" href="/app.css">
</head>
<body>
<header class="top">
  <span class="brand"><span class="logo">N</span> Nuvion for Laravel</span>
  <nav>
    <span class="pill">Sandbox only</span>
    <button type="button" class="pill" id="theme">Theme</button>
  </nav>
</header>
<div class="hero">
  <p class="eyebrow">Sandbox demo · test money only</p>
  <h1>Pay by bank, straight from Laravel.</h1>
  <p class="lede">This app runs the Nuvion package for Laravel on your own sandbox. Take a payment by open banking or bank transfer and watch it turn paid.</p>
  <p class="hero-actions">
    <a class="btn primary" href="#start">Try a payment</a>
    <a class="btn outline" href="https://docs.nuvion.co">Nuvion docs</a>
  </p>
</div>
<main class="page" id="start">
  @if (session('error'))<p class="notice bad" role="alert">{{ session('error') }}</p>@endif
  @if (session('notice'))<p class="notice" role="status">{{ session('notice') }}</p>@endif
  @if ($errors->any())<p class="notice bad" role="alert">{{ $errors->first() }}</p>@endif

  @if ($ws === null)
    <form class="card pad narrow" method="post" action="/connect">
      @csrf
      <p class="eyebrow">Connect</p>
      <h2>Use your own sandbox key</h2>
      <p class="muted">A <strong>sandbox secret key</strong> from your Nuvion dashboard, with a GBP account. It is sealed on this server for 8 hours, used only for your visit, and removed when you press Forget. Never paste a production key.</p>
      <label>Sandbox secret key <input type="password" name="key" required autocomplete="off" spellcheck="false"></label>
      <button class="btn primary">Connect sandbox</button>
      <p class="muted"><small>Connecting also adds a webhook on your sandbox that points back here; Forget deletes it.</small></p>
    </form>
  @else
    <section class="card pad who">
      <div><p class="eyebrow">Receiving account</p><strong>{{ $ws->data['name'] }}</strong>
        <small>{{ $ws->data['hook'] ? 'Webhook on' : 'No webhook: payments are checked while this page is open' }}</small></div>
      <form method="post" action="/forget">@csrf<button class="btn outline">Forget my key</button></form>
    </section>

    <div class="grid">
      <form class="card" method="post" action="/pay">
        @csrf
        <div class="card-band" style="--c:#c41e68">Open banking</div>
        <div class="pad">
          <p class="muted">The payer approves in their bank on Nuvion's hosted page, then comes back here.</p>
          <label>Amount (£) <input name="amount" value="2.50" inputmode="decimal" required></label>
          <button class="btn primary">Pay by bank</button>
          <p class="muted"><small>In the sandbox, any test bank works.</small></p>
        </div>
      </form>

      <div class="card">
        <div class="card-band" style="--c:#0e8f83">Bank transfer</div>
        <div class="pad">
          <form method="post" action="/transfer">
            @csrf
            <label>Amount (£) <input name="amount" value="3.00" inputmode="decimal" required></label>
            <label>Payer's name <input name="payer" value="Ada Lovelace" maxlength="60" required></label>
            <button class="btn primary">Get payment details</button>
          </form>
          @if ($transfer)
            <dl class="details">
              @if ($details)
                <dt>Account name</dt><dd>{{ $details['beneficiary_name'] ?? '' }}</dd>
                <dt>Sort code</dt><dd>{{ $details['issuer']['code'] ?? '' }}</dd>
                <dt>Account number</dt><dd>{{ $details['account_number'] ?? '' }}</dd>
              @else
                <dt>Account details</dt><dd>Being issued. Reload in a moment.</dd>
              @endif
              <dt>Amount</dt><dd>£{{ number_format($transfer->amount / 100, 2) }}</dd>
              <dt>Reference</dt><dd>{{ $transfer->reference }}</dd>
            </dl>
            @if ($ws->data['payer'] && $details)
              <p class="eyebrow">Play the payer</p>
              <div class="actions">
                <form method="post" action="/simulate/{{ $transfer->key }}">@csrf<input type="hidden" name="reference" value="1"><button class="btn sand">Send with reference</button></form>
                <form method="post" action="/simulate/{{ $transfer->key }}">@csrf<button class="btn outline">Send without it</button></form>
              </div>
              <p class="muted"><small>Moves sandbox money from another of your GBP accounts. Without the reference, the amount and sender name decide.</small></p>
            @endif
          @endif
        </div>
      </div>
    </div>

    <div id="live">@include('live')</div>
  @endif
</main>
<footer class="foot">An unofficial example, not run or endorsed by Nuvion. Sandbox money only.</footer>
<script>
  const themes = ['system', 'light', 'dark'], button = document.getElementById('theme');
  const show = () => button.textContent = 'Theme: ' + document.documentElement.dataset.theme;
  button.onclick = () => {
    const next = themes[(themes.indexOf(document.documentElement.dataset.theme) + 1) % 3];
    document.documentElement.dataset.theme = next; localStorage.setItem('theme', next); show();
  };
  show();
  const live = document.getElementById('live');
  if (live) {
    let last = null;
    const tick = async () => {
      if (document.hidden) return;
      const response = await fetch('/live').catch(() => null);
      if (!response || !response.ok) return;
      const html = await response.text();
      // Replace only on a change, so entrance motion does not replay.
      if (html !== last) live.innerHTML = html;
      last = html;
    };
    tick();
    setInterval(tick, 5000);
  }
</script>
</body>
</html>
