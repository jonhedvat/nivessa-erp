@php
  $CP = \App\Services\ConsignorPortal::class;
  $money = function ($v) { return '$' . number_format((float) $v, 2); };
  $d = function ($s) { return \Carbon\Carbon::parse($s)->format('M j, Y'); };
  $sold = array_values(array_filter($r['items'], function ($i) { return $i['sold'] > 0; }));
  $left = array_values(array_filter($r['items'], function ($i) { return $i['in_store'] > 0; }));
@endphp
<!doctype html>
<html lang="en">
<head>
@include('consignor_portal._head')
<title>{{ $acct['name'] }} · Consignment · Nivessa</title>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <div class="brand">Nivessa consignment</div>
      <h1>{{ \Illuminate\Support\Str::title(strtolower($acct['name'])) }}</h1>
      <p class="sub">Items taken in since {{ $d($acct['since']) }}. You get {{ $CP::tiersText($acct['tiers']) }} per item sold.</p>
    </div>
    <form method="POST" action="{{ url('/consignor/logout') }}">{{ csrf_field() }}<button class="link" type="submit">Log out</button></form>
  </div>

  <div class="card stats">
    <div class="stat owed"><div class="k">We owe you</div><div class="v">{{ $money($r['owed']) }}</div></div>
    <div class="stat"><div class="k">Sold</div><div class="v">{{ $r['sold_units'] }} <span class="muted">of {{ $r['taken_in'] }}</span></div></div>
    <div class="stat"><div class="k">Still in store</div><div class="v">{{ $r['in_store'] }}</div></div>
    <div class="stat"><div class="k">Paid so far</div><div class="v">{{ $money($r['paid']) }}</div></div>
  </div>
  <p class="muted" style="margin:-6px 2px 18px;">Earned {{ $money($r['earned']) }} total{{ $r['deducted'] > 0 ? ', minus ' . $money($r['deducted']) . ' in deductions' : '' }}{{ $r['paid'] > 0 ? ', minus ' . $money($r['paid']) . ' already paid' : '' }}. Updates live as items sell.</p>

  <div class="card">
    <h2>Sold ({{ $r['sold_units'] }})</h2>
    @if(!$r['sales'])
      <p class="muted">Nothing sold yet.</p>
    @else
    <table>
      <thead><tr><th>Date</th><th>Item</th><th class="num">Price</th><th class="num">You get</th></tr></thead>
      <tbody>
      @foreach($r['sales'] as $s)
        <tr>
          <td style="white-space:nowrap;">{{ \Carbon\Carbon::parse($s['date'])->format('M j') }}</td>
          <td>{{ $s['name'] }}@if($s['qty'] > 1) <span class="muted">×{{ $s['qty'] }}</span>@endif</td>
          <td class="num">{{ $money($s['sticker'] * $s['qty']) }}</td>
          <td class="num"><strong>{{ $money($s['payout']) }}</strong></td>
        </tr>
      @endforeach
      </tbody>
    </table>
    @endif
  </div>

  @if(!empty($acct['deductions']))
  <div class="card">
    <h2>Deductions</h2>
    <table>
      <tbody>
      @foreach(array_reverse($acct['deductions']) as $p)
        <tr><td>{{ $d($p['date']) }}</td><td class="muted">{{ $p['note'] }}</td><td class="num"><strong>-{{ $money($p['amount']) }}</strong></td></tr>
      @endforeach
      </tbody>
    </table>
  </div>
  @endif

  @if(!empty($acct['payouts']))
  <div class="card">
    <h2>Payments to you</h2>
    <table>
      <tbody>
      @foreach(array_reverse($acct['payouts']) as $p)
        <tr><td>{{ $d($p['date']) }}</td><td class="muted">{{ $p['note'] }}</td><td class="num"><strong>{{ $money($p['amount']) }}</strong></td></tr>
      @endforeach
      </tbody>
    </table>
  </div>
  @endif

  <div class="card">
    <h2>Still in store ({{ $r['in_store'] }})</h2>
    @if(!$left)
      <p class="muted">Everything has sold.</p>
    @else
    <table>
      <thead><tr><th>Item</th><th class="num">Price</th><th class="num">You get</th></tr></thead>
      <tbody>
      @foreach($left as $i)
        <tr>
          <td>{{ $i['name'] }}@if($i['in_store'] > 1) <span class="muted">×{{ $i['in_store'] }}</span>@endif</td>
          <td class="num">{{ $money($i['sticker']) }}</td>
          <td class="num">{{ $money($i['payout']) }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
    @endif
  </div>
</div>
</body>
</html>
