<section class="card pad">
  <p class="eyebrow">Payments</p>
  @forelse ($payments as $p)
    <div class="row {{ $p->status }}">
      <div><strong>£{{ number_format($p->amount / 100, 2) }}</strong> <small>{{ $p->method === 'open-banking' ? 'open banking' : 'bank transfer' }} · {{ $p->key }} · {{ $p->reference }}</small></div>
      @if ($p->checkout_url)<a class="chip" href="{{ $p->checkout_url }}">Resume checkout</a>@endif
      <span class="badge {{ in_array($p->status, ['paid']) ? 'ok' : (in_array($p->status, ['failed', 'cancelled', 'expired', 'review']) ? 'bad' : '') }}">{{ $p->status }}</span>
    </div>
  @empty
    <p class="muted">Nothing yet. Start a payment above.</p>
  @endforelse
</section>
<section class="card pad">
  <p class="eyebrow">Activity</p>
  <ol class="log">
    @foreach ($ws->activity() as [$time, $title, $detail])
      <li><time>{{ gmdate('H:i:s', $time) }}</time> <strong>{{ $title }}</strong> <span class="muted">{{ $detail }}</span></li>
    @endforeach
  </ol>
</section>
