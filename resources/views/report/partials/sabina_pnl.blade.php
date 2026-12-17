@php
  $fmt = function ($v) { $v = round($v); return $v == 0 ? '-' : ($v < 0 ? '(' . number_format(-$v) . ')' : number_format($v)); };
  $pc = function ($a, $b) { return $b ? number_format($a / $b * 100, 1) . '%' : '-'; };
  $M = $d['months'];
@endphp
<style>
  .sp-ins { background:#eef6ff; border:1px solid #bfdbfe; border-radius:12px; padding:14px 18px; margin-bottom:14px; }
  .sp-ins h3 { margin:0 0 8px; font-size:17px; font-weight:800; color:#1e3a8a; }
  .sp-ins li { font-size:14px; color:#111827; margin-bottom:5px; line-height:1.45; }
  .sp-kpis { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; margin-bottom:14px; }
  .sp-kpi { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:12px 14px; }
  .sp-kpi .l { font-size:12px; font-weight:700; color:#374151; text-transform:uppercase; }
  .sp-kpi .v { font-size:24px; font-weight:800; color:#111827; }
  .sp-kpi .s { font-size:13px; color:#374151; }
  .sp-wrap { border:1px solid #e5e7eb; border-radius:12px; background:#fff; }
  .sp-t tr.d { display:none; }
  .sp-t.open-rev tr.d-rev, .sp-t.open-var tr.d-var, .sp-t.open-fix tr.d-fix, .sp-t.open-below tr.d-below { display:table-row; }
  .sp-t tr.tg td:first-child { cursor:pointer; }
  .sp-t tr.tg td:first-child::before { content:'+ '; color:#1e40af; font-weight:800; }
  .sp-t.open-rev tr.tg-rev td:first-child::before, .sp-t.open-var tr.tg-var td:first-child::before, .sp-t.open-fix tr.tg-fix td:first-child::before, .sp-t.open-below tr.tg-below td:first-child::before { content:'- '; }
  .sp-gb { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px; }
  .sp-good, .sp-bad { border-radius:12px; padding:12px 16px; }
  .sp-good { background:#ecfdf3; border:1px solid #86efac; }
  .sp-bad { background:#fef2f2; border:1px solid #fca5a5; }
  .sp-gb h3 { margin:0 0 6px; font-size:16px; font-weight:800; }
  .sp-good h3 { color:#166534; } .sp-bad h3 { color:#991b1b; }
  .sp-gb ul { margin:0; padding-left:18px; } .sp-gb li { font-size:13px; color:#111827; margin-bottom:4px; line-height:1.4; }
  .sp-t { border-collapse:collapse; width:100%; font-size:12.5px; table-layout:auto; }
  .sp-t th, .sp-t td { padding:5px 6px; text-align:right; white-space:nowrap; border-bottom:1px solid #f1f5f9; color:#111827; }
  .sp-t th:first-child, .sp-t td:first-child { text-align:left; position:sticky; left:0; background:#fff; }
  .sp-t thead th { position:sticky; top:0; background:#1e3a8a; color:#fff; z-index:2; }
  .sp-t thead th:first-child { background:#1e3a8a; z-index:3; }
  .sp-t .sec td { background:#f8fafc; font-weight:800; }
  .sp-t .sec td:first-child { background:#f8fafc; }
  .sp-t .tot td { background:#e0f2fe; font-weight:800; }
  .sp-t .tot td:first-child { background:#e0f2fe; }
  .sp-t .pct td { font-style:italic; color:#1f2937; }
  .sp-t .ind td:first-child { padding-left:22px; }
  .sp-t .ind2 td:first-child { padding-left:36px; }
  .sp-t td.ytd, .sp-t th.ytd { font-weight:800; background:#fefce8; }
  .sp-t .neg { color:#b91c1c; }
  .sp-t td.hl-bad { background:#fee2e2 !important; color:#991b1b; font-weight:700; }
  .sp-t td.hl-good { background:#dcfce7 !important; color:#166534; font-weight:700; }
  .sp-key span { display:inline-block; padding:2px 8px; border-radius:6px; font-weight:700; margin-right:6px; }
</style>
<div class="sp-gb">
  <div class="sp-good"><h3>Good</h3><ul>@foreach($ins as $i)<li>{{ $i }}</li>@endforeach</ul></div>
  <div class="sp-bad"><h3>Needs attention</h3><ul>@foreach($bad as $i)<li>{{ $i }}</li>@endforeach</ul></div>
</div>
<div class="sp-kpis">
  <div class="sp-kpi"><div class="l">Revenue YTD</div><div class="v">${{ number_format(array_sum($rev)) }}</div><div class="s">{{ $M[$n-1] }}: ${{ number_format($rev[$n-1]) }}</div></div>
  <div class="sp-kpi"><div class="l">Gross margin YTD</div><div class="v">{{ $pc(array_sum($gp), array_sum($rev)) }}</div><div class="s">{{ $M[$n-1] }}: {{ $pc($gp[$n-1], $rev[$n-1]) }}</div></div>
  <div class="sp-kpi"><div class="l">Operating profit YTD</div><div class="v">${{ number_format(array_sum($op)) }}</div><div class="s">{{ $M[$n-1] }}: ${{ number_format($op[$n-1]) }}</div></div>
  <div class="sp-kpi"><div class="l">Net profit YTD</div><div class="v">${{ number_format(array_sum($net)) }}</div><div class="s">{{ $M[$n-1] }}: ${{ number_format($net[$n-1]) }} ({{ $pc($net[$n-1], $rev[$n-1]) }})</div></div>
</div>
<div class="sp-wrap">
<table class="sp-t" id="sp-t">
  <thead><tr><th>{{ $d['title'] }}</th>@foreach($M as $mm)<th>{{ $mm }}</th>@endforeach<th class="ytd">YTD</th></tr></thead>
  <tbody>
  @php
    // Highlight months that stand out from the line's own average (Sarah 12/16/26).
    $row = function ($label, $vals, $cls = '', $upIsGood = false) use ($fmt) {
      $h = '<tr class="' . $cls . '"><td>' . e($label) . '</td>';
      $nz = array_values(array_filter($vals, function ($x) { return abs($x) > 0.005; }));
      $avg = count($nz) ? array_sum($nz) / count($nz) : 0;
      foreach ($vals as $v) {
        $hl = ''; $tip = '';
        if (count($nz) >= 4 && abs($avg) >= 200 && abs($v - $avg) >= max(500, abs($avg) * 0.35)) {
          $up = $v > $avg;
          $hl = ($up === $upIsGood) ? ' hl-good' : ' hl-bad';
          $tip = ' title="' . ($up ? 'Above' : 'Below') . ' its average of ' . number_format($avg) . ' by ' . number_format(abs($v - $avg)) . '"';
        }
        $h .= '<td class="' . ($v < 0 ? 'neg' : '') . $hl . '"' . $tip . '>' . $fmt($v) . '</td>';
      }
      $t = array_sum($vals); return $h . '<td class="ytd ' . ($t < 0 ? 'neg' : '') . '">' . $fmt($t) . '</td></tr>';
    };
    $prow = function ($label, $a, $b) use ($pc) {
      $h = '<tr class="pct"><td>' . e($label) . '</td>';
      $ytd = array_sum($b) ? array_sum($a) / array_sum($b) : 0;
      foreach ($a as $i => $v) { $r = $b[$i] ? $v / $b[$i] : 0; $hl = ($r - $ytd) <= -0.05 ? 'hl-bad' : (($r - $ytd) >= 0.05 ? 'hl-good' : ''); $h .= '<td class="' . $hl . '">' . $pc($v, $b[$i]) . '</td>'; }
      return $h . '<td class="ytd">' . $pc(array_sum($a), array_sum($b)) . '</td></tr>';
    };
  @endphp
  {!! $row('Revenue', $rev, 'sec tg tg-rev', true) !!}
  @foreach($d['revenue'] as $r){!! $row($r[0], $r[1], 'ind d d-rev', true) !!}@endforeach
  {!! $row('Variable expenses', $var, 'sec tg tg-var') !!}
  {!! $row('COGS', $cogs, 'ind d d-var') !!}
  @foreach($d['cogs'] as $r){!! $row($r[0], $r[1], 'ind2 d d-var') !!}@endforeach
  @foreach($d['variable'] as $r){!! $row($r[0], $r[1], 'ind d d-var') !!}@endforeach
  {!! $row('Gross profit', $gp, 'tot', true) !!}
  {!! $prow('Gross margin, %', $gp, $rev) !!}
  {!! $row('Fixed expenses', $fixed, 'sec tg tg-fix') !!}
  @foreach($d['fixed'] as $r)@if(array_sum(array_map('abs', $r[1])) > 0){!! $row($r[0], $r[1], 'ind d d-fix') !!}@endif @endforeach
  {!! $row('Operating Profit', $op, 'tot', true) !!}
  {!! $prow('Operating Profit Margin, %', $op, $rev) !!}
  {!! $row('Expenses below EBITDA (sales tax)', $below, 'sec tg tg-below') !!}
  @foreach($d['below'] as $r){!! $row($r[0], $r[1], 'ind d d-below') !!}@endforeach
  {!! $row('Net Profit', $net, 'tot', true) !!}
  {!! $prow('Net Profit Margin, %', $net, $rev) !!}
  {!! $row("Owner's Draw", $d['draw'], '') !!}
  </tbody>
</table>
</div>
<script>document.getElementById('sp-t').addEventListener('click', function (e) { var tr = e.target.closest('tr.tg'); if (!tr) return; ['rev','var','fix','below'].forEach(function (k) { if (tr.classList.contains('tg-' + k)) document.getElementById('sp-t').classList.toggle('open-' + k); }); });</script>
<div style="font-size:13px; color:#111827; margin-top:8px;"><span class="sp-key"><span style="background:#dcfce7;color:#166534;">Green</span>better than usual <span style="background:#fee2e2;color:#991b1b;margin-left:8px;">Red</span>worse than usual (hover a cell for how far off its average).</span> Click a section (+) to see its lines. {{ $d['note'] }}. Source: Nivessa P&L Jan-Nov 2026 - Accrual Basis (Sabina).xlsx.</div>
