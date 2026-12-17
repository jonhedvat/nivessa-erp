@php
  $f = function ($v) { $v = round($v, 2); return abs($v) < 0.005 ? '-' : ($v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2)); };
  $sum = function ($rows) { $o = [0, 0, 0]; foreach ($rows as $r) foreach ($r[1] as $i => $v) $o[$i] += $v; return $o; };
  $add = function ($a, $b) { return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]]; };
  $ops = $sum($cf['ops']); $fin = $sum($cf['fin']); $chg = $add($ops, $fin); $close = $add($cf['open'], $chg);
  $ta = $sum($bs['assets']); $tl = $sum($bs['liab']); $te = $sum($bs['equity']); $tle = $add($tl, $te);
  $row = function ($label, $v, $cls = '') use ($f) { $h = '<tr class="' . $cls . '"><td>' . e($label) . '</td>'; foreach ($v as $x) $h .= '<td class="' . ($x < -0.004 ? 'neg' : '') . '">' . $f($x) . '</td>'; $t = array_sum($v); return $h . '<td class="ytd ' . ($t < -0.004 ? 'neg' : '') . '">' . $f($t) . '</td></tr>'; };
  $head = '<thead><tr><th></th>'; foreach ($cf['cols'] as $c) $head .= '<th>' . e($c) . '</th>'; $head .= '<th class="ytd">Combined</th></tr></thead>';
  $cashTot = array_sum($close); $cashOpen = array_sum($cf['open']);
@endphp
<style>
  .cb-grid { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:14px; }
  @media (max-width:1200px) { .cb-grid { grid-template-columns:1fr; } }
  .cb-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; overflow:auto; }
  .cb-card h3 { margin:0; padding:12px 14px; font-size:17px; font-weight:800; color:#111827; border-bottom:1px solid #e5e7eb; }
  .cb-t { border-collapse:collapse; width:100%; font-size:13px; }
  .cb-t th, .cb-t td { padding:6px 10px; text-align:right; white-space:nowrap; border-bottom:1px solid #f1f5f9; color:#111827; }
  .cb-t th:first-child, .cb-t td:first-child { text-align:left; white-space:normal; }
  .cb-t thead th { background:#1e3a8a; color:#fff; }
  .cb-t .sec td { background:#f8fafc; font-weight:800; }
  .cb-t .tot td { background:#e0f2fe; font-weight:800; }
  .cb-t .ind td:first-child { padding-left:22px; }
  .cb-t td.ytd, .cb-t th.ytd { font-weight:800; background:#fefce8; }
  .cb-t thead th.ytd { background:#1e3a8a; }
  .cb-t .neg { color:#b91c1c; }
  .cb-notes { padding:10px 14px; font-size:13px; color:#111827; }
  .cb-notes li { margin-bottom:4px; }
</style>
<div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
  <div style="background:#ecfdf3; border:1px solid #86efac; border-radius:12px; padding:12px 16px;">
    <h3 style="margin:0 0 6px; font-size:16px; font-weight:800; color:#166534;">Good</h3>
    <ul style="margin:0; padding-left:18px; font-size:13px; color:#111827; line-height:1.45;">
      <li>Cash across the three companies went {{ $cashTot >= $cashOpen ? 'up' : 'down' }} ${{ number_format(abs($cashTot - $cashOpen)) }} in November, from ${{ number_format($cashOpen) }} to ${{ number_format($cashTot) }}.</li>
      <li>Hollywood (Two) made ${{ number_format($cf['ops'][0][1][0]) }} in November and holds most of the group's cash (${{ number_format($bs['assets'][0][1][0]) }}).</li>
    </ul>
  </div>
  <div style="background:#fef2f2; border:1px solid #fca5a5; border-radius:12px; padding:12px 16px;">
    <h3 style="margin:0 0 6px; font-size:16px; font-weight:800; color:#991b1b;">Needs attention</h3>
    <ul style="margin:0; padding-left:18px; font-size:13px; color:#111827; line-height:1.45;">
      <li>Pico (One) lost ${{ number_format(abs($cf['ops'][0][1][1])) }} and Holdings lost ${{ number_format(abs($cf['ops'][0][1][2])) }} in November on QuickBooks' books.</li>
      <li>Owner draws in 2026 total ${{ number_format(abs(array_sum($bs['equity'][1][1]))) }}, more than the ${{ number_format(array_sum($bs['equity'][2][1])) }} of QuickBooks net income year to date.</li>
      <li>Holdings owes the other companies ${{ number_format($bs['liab'][1][1][2]) }}.</li>
      <li>Pico has ${{ number_format($bs['liab'][3][1][1], 2) }} of sales tax payable; set it aside before it is due.</li>
    </ul>
  </div>
</div>
<div class="cb-grid">
  <div class="cb-card">
    <h3>{{ $cf['title'] }}</h3>
    <table class="cb-t">{!! $head !!}<tbody>
      <tr class="sec"><td colspan="5">Operating activities</td></tr>
      @foreach($cf['ops'] as $r){!! $row($r[0], $r[1], 'ind') !!}@endforeach
      {!! $row('Net cash from operations', $ops, 'tot') !!}
      <tr class="sec"><td colspan="5">Owner / financing</td></tr>
      @foreach($cf['fin'] as $r){!! $row($r[0], $r[1], 'ind') !!}@endforeach
      {!! $row('Net cash from owner / financing', $fin, 'tot') !!}
      {!! $row('Net change in cash', $chg, 'tot') !!}
      {!! $row('Cash at 10/31/2026', $cf['open'], 'ind') !!}
      {!! $row('Cash at 11/30/2026', $close, 'tot') !!}
    </tbody></table>
    <ul class="cb-notes">@foreach($cf['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>
  </div>
  <div class="cb-card">
    <h3>{{ $bs['title'] }}</h3>
    <table class="cb-t">{!! $head !!}<tbody>
      <tr class="sec"><td colspan="5">Assets</td></tr>
      @foreach($bs['assets'] as $r){!! $row($r[0], $r[1], 'ind') !!}@endforeach
      {!! $row('Total assets', $ta, 'tot') !!}
      <tr class="sec"><td colspan="5">Liabilities</td></tr>
      @foreach($bs['liab'] as $r){!! $row($r[0], $r[1], 'ind') !!}@endforeach
      {!! $row('Total liabilities', $tl, 'tot') !!}
      <tr class="sec"><td colspan="5">Equity</td></tr>
      @foreach($bs['equity'] as $r){!! $row($r[0], $r[1], 'ind') !!}@endforeach
      {!! $row('Total equity', $te, 'tot') !!}
      {!! $row('Total liabilities and equity', $tle, 'tot') !!}
    </tbody></table>
    <ul class="cb-notes">@foreach($bs['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>
  </div>
</div>
<div style="font-size:13px; color:#111827; margin-top:8px;">Source: <a href="{{ $bs['sheet'] }}" target="_blank">Nivessa Cash Flow &amp; Balance Sheet - Nov 2026</a>.</div>
