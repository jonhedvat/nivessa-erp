@extends('layouts.app')
@section('title', 'Profit by Channel')

@section('content')
@php
    $money = function ($v) { return ($v < 0 ? '-$' : '$') . number_format(abs($v)); };
    $mlabel = function ($m) { return \Carbon\Carbon::parse($m . '-01')->format('M Y'); };
    $order = ['pico', 'hollywood', 'web', 'discogs', 'whatnot', 'rental', 'other'];
    $est = '<sup class="cp-est" title="Estimate">est</sup>';
@endphp
<style>
.cp-wrap { max-width: 1280px; }
.cp-table tbody tr:nth-child(even) td { background:#fcfaf6; }
.cp-table tbody tr:hover td { background:#fff7e6; }
.cp-card { background:#fff; border:1px solid #e5e1d8; border-radius:10px; padding:12px 16px; margin-bottom:12px; }
.cp-card h1 { font-size:22px; font-weight:800; margin:0 0 4px; }
.cp-card h2 { font-size:17px; font-weight:800; margin:0 0 10px; }
.cp-sub { color:#1f2937; margin:0; line-height:1.4; font-size:14px; }
.cp-table { width:100%; border-collapse:collapse; font-size:13px; }
.cp-table th { background:#f7f1e3; text-align:right; padding:6px 8px; font-size:12px; text-transform:uppercase; letter-spacing:.03em; color:#5a5045; white-space:nowrap; border-bottom:2px solid #dfd2b3; }
.cp-table th:first-child, .cp-table td:first-child { text-align:left; }
.cp-table td { padding:5px 8px; border-top:1px solid #ece3cf; text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.cp-table tr.cp-month td { background:#fcfaf4; font-weight:800; text-align:left; }
.cp-table tr.cp-total td { font-weight:800; border-top:2px solid #dfd2b3; }
.cp-neg { color:#8a3a2e; }
.cp-est { color:#8e8273; font-size:10px; margin-left:2px; }
.cp-muted { color:#374151; font-size:12px; }
.cp-notes li { margin-bottom:4px; color:#5a5045; }
.cp-scroll { overflow-x:auto; }
.cp-filter { display:flex; flex-wrap:wrap; align-items:center; gap:8px 12px; margin-top:10px; font-size:14px; }
.cp-filter label { font-weight:700; color:#111827; margin:0; } .cp-filter select { margin-left:4px; padding:4px 8px; border:1px solid #d1c7b0; border-radius:6px; }
.cp-filter button { padding:5px 14px; border-radius:6px; border:1px solid #1e40af; background:#1e40af; color:#fff; font-weight:700; }
.cp-filter a { padding:4px 10px; border-radius:999px; background:#eef2ff; border:1px solid #c7d2fe; color:#1e1b4b !important; font-weight:600; font-size:13px; text-decoration:none !important; }
.cp-pos { color:#166534; font-weight:700; }
.cp-kpis { display:grid; grid-template-columns:repeat(5, minmax(0,1fr)); gap:10px; margin-bottom:12px; }
.cp-kpi { background:#fff; border:1px solid #e5e1d8; border-radius:10px; padding:10px 14px; }
.cp-kpi .l { font-size:12px; font-weight:700; color:#374151; text-transform:uppercase; letter-spacing:.03em; }
.cp-kpi .v { font-size:22px; font-weight:800; color:#111827; line-height:1.2; margin-top:2px; }
.cp-kpi .s { font-size:12px; color:#374151; margin-top:2px; }
.cp-ins { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:16px; align-items:start; }
.cp-good, .cp-bad { border-radius:10px; padding:10px 14px; }
.cp-good { background:#ecfdf3; border:1px solid #86efac; } .cp-bad { background:#fef2f2; border:1px solid #fca5a5; }
.cp-good h3, .cp-bad h3 { font-size:13px; font-weight:800; margin:0 0 6px; text-transform:uppercase; letter-spacing:.04em; } .cp-good h3 { color:#166534; } .cp-bad h3 { color:#991b1b; }
.cp-it { display:flex; gap:8px; padding:5px 0; border-top:1px solid rgba(0,0,0,.06); font-size:13px; line-height:1.35; color:#1f2937; }
.cp-it:first-of-type { border-top:none; }
.cp-it b { color:#111827; display:block; font-size:14px; }
.cp-dot { flex:0 0 8px; height:8px; border-radius:50%; margin-top:5px; } .cp-good .cp-dot { background:#16a34a; } .cp-bad .cp-dot { background:#dc2626; }
@media (max-width:900px) { .cp-ins { grid-template-columns:1fr; } .cp-kpis { grid-template-columns:repeat(2,1fr); } }
@media print { .no-print { display:none !important; } .cp-card { border:none; padding:0; } }
</style>

<section class="content cp-wrap">
    <div class="cp-card">
        <h1>Profit by Channel</h1>
        <p class="cp-sub">{{ $mlabel($d['months'][0]) }} to {{ $mlabel(end($d['months'])) }}{{ in_array($d['current_month'], $d['months']) ? ' (' . $mlabel($d['current_month']) . ' is month to date)' : '' }}. Revenue is before tax. Numbers marked <sup class="cp-est">est</sup> are estimates (see the notes at the bottom).</p>
        @php
            $mopts = []; for ($i = 0; $i < 24; $i++) { $mopts[] = \Carbon\Carbon::now('America/Los_Angeles')->startOfMonth()->subMonths($i)->format('Y-m'); }
            $selF = $d['months'][0]; $selT = end($d['months']);
            $q = function ($f, $t) { return url('/reports/channel-profit?from=' . $f . '&to=' . $t); };
            $nowM = \Carbon\Carbon::now('America/Los_Angeles')->startOfMonth();
            $lastFull = $nowM->copy()->subMonth()->format('Y-m');
        @endphp
        <form method="GET" action="{{ url('/reports/channel-profit') }}" class="cp-filter no-print">
            <label>From <select name="from">@foreach(array_reverse($mopts) as $o)<option value="{{ $o }}" {{ $o === $selF ? 'selected' : '' }}>{{ $mlabel($o) }}</option>@endforeach</select></label>
            <label>To <select name="to">@foreach($mopts as $o)<option value="{{ $o }}" {{ $o === $selT ? 'selected' : '' }}>{{ $mlabel($o) }}</option>@endforeach</select></label>
            <button type="submit">Show</button>
            <a href="{{ $q($nowM->format('Y-m'), $nowM->format('Y-m')) }}">This month</a>
            <a href="{{ $q($lastFull, $lastFull) }}">Last month</a>
            <a href="{{ $q($nowM->copy()->subMonths(3)->format('Y-m'), $lastFull) }}">Last 3 months</a>
            <a href="{{ url('/reports/channel-profit') }}">Last 6 months</a>
            <a href="{{ $q($nowM->format('Y') . '-01', $nowM->format('Y-m')) }}">This year</a>
        </form>
        <p class="cp-muted no-print" style="margin-top:8px;">Updated {{ \Carbon\Carbon::parse($d['generated_at'])->diffForHumans() }} ·
            <a href="{{ request()->fullUrlWithQuery(['refresh' => 1]) }}">Refresh</a> ·
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}">Download CSV</a> ·
            <a href="{{ url('/reports/sales-by-channel') }}">Sales by Channel (any date range)</a> ·
            <a href="{{ url('/reports/whatnot-seller') }}">Whatnot seller report</a></p>
    </div>

    @php $t3 = $d['total_last3'] ?? []; @endphp
    <div class="cp-kpis">
        @foreach(['hollywood', 'pico', 'discogs', 'whatnot', 'web'] as $kc)
            @if(isset($t3[$kc]))
            <div class="cp-kpi"><div class="l">{{ str_replace(' (nivessa.com)', '', $labels[$kc]) }}</div><div class="v">{{ $money($t3[$kc]['net']) }}</div><div class="s">{{ $mlabel($d['last3'][0]) }} to {{ $mlabel(end($d['last3'])) }} profit, {{ round($t3[$kc]['margin']) }}% margin</div></div>
            @endif
        @endforeach
    </div>
    <div class="cp-ins">
        <div class="cp-good"><h3>Highlights</h3>@forelse($ins['good'] as $i)<div class="cp-it"><span class="cp-dot"></span><div><b>{{ $i[0] }}</b>{{ $i[1] }}</div></div>@empty<div class="cp-it">Nothing stands out yet.</div>@endforelse</div>
        <div class="cp-bad"><h3>Needs attention</h3>@forelse($ins['bad'] as $i)<div class="cp-it"><span class="cp-dot"></span><div><b>{{ $i[0] }}</b>{{ $i[1] }}</div></div>@empty<div class="cp-it">Nothing stands out.</div>@endforelse</div>
    </div>

    <div class="cp-card">
        <h2>{{ $d['filtered'] ? 'Totals' : 'Last 3 full months' }} ({{ $mlabel($d['last3'][0] ?? $d['current_month']) }} to {{ $mlabel(end($d['last3']) ?: $d['current_month']) }})</h2>
        <div class="cp-scroll">
        <table class="cp-table">
            <thead><tr><th>Channel</th><th>Revenue</th><th>Orders</th><th>Avg order</th><th>Units</th><th>COGS</th><th>Gross profit</th><th>Margin</th><th>Fees</th><th>Host pay</th><th>Profit after fees</th></tr></thead>
            <tbody>
            @php $tot = ['revenue' => 0, 'orders' => 0, 'units' => 0, 'cogs' => 0, 'gp' => 0, 'fees' => 0, 'host_pay' => 0, 'net' => 0]; @endphp
            @foreach($order as $ch)
                @if(isset($d['total_last3'][$ch]))
                    @php $r = $d['total_last3'][$ch]; foreach ($tot as $k => $v) { $tot[$k] += $r[$k]; } @endphp
                    <tr>
                        <td><strong>{{ $labels[$ch] }}</strong></td>
                        <td>{{ $money($r['revenue']) }}</td>
                        <td>{{ number_format($r['orders']) }}</td>
                        <td>${{ number_format($r['avg_order'], 2) }}</td>
                        <td>{{ number_format($r['units']) }}</td>
                        <td>{{ $money($r['cogs']) }}{!! ($r['cogs_est'] > 0.05 * max(1, $r['cogs'])) ? $est : '' !!}</td>
                        <td>{{ $money($r['gp']) }}</td>
                        <td>{{ number_format($r['margin'], 1) }}%</td>
                        <td>{{ $money($r['fees']) }}{!! $r['fees_est'] ? $est : '' !!}</td>
                        <td>{{ $r['host_pay'] > 0 ? $money($r['host_pay']) : '' }}</td>
                        <td class="{{ $r['net'] < 0 ? 'cp-neg' : '' }}"><strong>{{ $money($r['net']) }}</strong></td>
                    </tr>
                @endif
            @endforeach
            <tr class="cp-total">
                <td>All channels</td>
                <td>{{ $money($tot['revenue']) }}</td>
                <td>{{ number_format($tot['orders']) }}</td>
                <td>${{ number_format($tot['orders'] ? $tot['revenue'] / $tot['orders'] : 0, 2) }}</td>
                <td>{{ number_format($tot['units']) }}</td>
                <td>{{ $money($tot['cogs']) }}</td>
                <td>{{ $money($tot['gp']) }}</td>
                <td>{{ number_format($tot['revenue'] ? 100 * $tot['gp'] / $tot['revenue'] : 0, 1) }}%</td>
                <td>{{ $money($tot['fees']) }}</td>
                <td>{{ $money($tot['host_pay']) }}</td>
                <td>{{ $money($tot['net']) }}</td>
            </tr>
            </tbody>
        </table>
        </div>
        <p class="cp-muted" style="margin-top:8px;">Profit after fees = gross profit minus channel fees and Whatnot host pay. Rent, payroll and other overhead are not taken out.</p>
    </div>

    <div class="cp-card">
        <h2>Orders, cancellations, refunds and shipping (website and Discogs)</h2>
        @if(!$stats)
            <p class="cp-neg"><strong>Not pulled yet. The ERP reads these from the website once a night after close.</strong></p>
        @else
        @php
            $pct = function ($a, $b) { return $b > 0 ? round(100 * $a / $b) . '%' : '-'; };
            $days = function ($r) { return !empty($r['ship_h_n']) ? number_format($r['ship_h_sum'] / $r['ship_h_n'] / 24, 1) : '-'; };
        @endphp
        @foreach(['web' => 'Website (nivessa.com)', 'discogs' => 'Discogs'] as $sc => $sl)
        <h3 style="font-size:15px;font-weight:800;margin:12px 0 6px;">{{ $sl }}</h3>
        <div class="cp-scroll">
        <table class="cp-table">
            <thead><tr><th>Month</th><th>Orders placed</th><th>Shipped</th><th>Shipped $</th>@if($sc === 'web')<th>Shipped in full</th><th>Shipped partly</th>@endif<th>Avg days to ship</th><th>Within 2 days</th>@if($sc === 'web')<th>Pickups picked up</th>@endif<th>Cancelled</th><th>Cancel rate</th><th>Refunded</th></tr></thead>
            <tbody>
            @foreach(array_reverse($d['months']) as $m)
                @php $r = $stats[$sc][$m] ?? null; @endphp
                @if($r)
                <tr>
                    <td>{{ $mlabel($m) }}{{ $m === $d['current_month'] ? ' (so far)' : '' }}</td>
                    <td>{{ number_format($r['orders']) }} ({{ $money($r['gross']) }})</td>
                    <td class="cp-pos">{{ $r['shipped'] }} of {{ $r['shipping_orders'] }} ({{ $pct($r['shipped'], $r['shipping_orders']) }})</td>
                    <td class="cp-pos">{{ isset($r['shipped_amt']) ? $money($r['shipped_amt']) : '-' }}</td>
                    @if($sc === 'web')<td class="cp-pos">{{ $r['shipped_full'] ?? '-' }}</td><td>{{ $r['shipped_partial'] ?? '-' }}</td>@endif
                    <td>{{ $days($r) }}</td>
                    <td>{{ $pct($r['ship_2d'], $r['ship_h_n']) }}</td>
                    @if($sc === 'web')<td>{{ $r['picked_up'] }} of {{ $r['pickup_orders'] }}</td>@endif
                    <td class="{{ $r['cancelled_orders'] ? 'cp-neg' : '' }}">{{ $r['cancelled_orders'] }} ({{ $money($r['cancelled_amt']) }})</td>
                    <td>{{ $pct($r['cancelled_orders'], $r['orders']) }}</td>
                    <td class="{{ $r['refunded_orders'] ? 'cp-neg' : '' }}">{{ $r['refunded_orders'] }} ({{ $money($r['refunded_amt']) }})</td>
                </tr>
                @endif
            @endforeach
            </tbody>
        </table>
        </div>
        @endforeach
        <p class="cp-muted" style="margin-top:8px;">From the website's own order records, pulled once a night after close (last pulled {{ \Carbon\Carbon::parse($stats['saved_at'])->format('m/d/y g:ia') }}), so this page never slows the site. Orders placed counts every paid order that month at item prices. Cancelled = whole order cancelled or refunded. Refunded = money actually sent back (card, gift card or store credit), including refunds for single items. Shipped and days to ship count orders that were not cancelled; days are from order to marked shipped. Shipped $ is the item value that went out. Shipped partly = shipped with at least one item cancelled. Discogs refunds are orders Discogs marked refunded.</p>
        @endif
    </div>

    <div class="cp-card">
        <h2>Whatnot: is a stream worth it?</h2>
        <div class="cp-scroll">
        <table class="cp-table">
            <thead><tr><th>Month</th><th>Revenue</th><th>Orders</th><th>Gross profit</th><th>Fees</th><th>Host pay</th><th>Profit after fees</th><th>Shows</th><th>Hours live</th><th>Revenue / show</th><th>Revenue / hour</th><th>Profit / hour</th></tr></thead>
            <tbody>
            @foreach($d['months'] as $m)
                @php $r = $d['rows'][$m]['whatnot'] ?? null; $w = $d['whatnot'][$m]; @endphp
                <tr>
                    <td>{{ $mlabel($m) }}{{ $m === $d['current_month'] ? ' (so far)' : '' }}</td>
                    <td>{{ $r ? $money($r['revenue']) : '-' }}</td>
                    <td>{{ $r ? number_format($r['orders']) : '-' }}</td>
                    <td>{{ $r ? $money($r['gp']) : '-' }}</td>
                    <td>{{ $r ? $money($r['fees']) : '-' }}{!! ($r && $r['fees_est']) ? $est : '' !!}</td>
                    <td>{{ $r ? $money($r['host_pay']) : '-' }}</td>
                    <td class="{{ ($r && $r['net'] < 0) ? 'cp-neg' : '' }}">{{ $r ? $money($r['net']) : '-' }}</td>
                    <td>{{ $w['shows'] ?? '-' }}</td>
                    <td>{{ $w['hours'] ?? '-' }}</td>
                    <td>{{ $w['rev_per_show'] !== null ? $money($w['rev_per_show']) : '-' }}</td>
                    <td>{{ $w['rev_per_hour'] !== null ? $money($w['rev_per_hour']) : '-' }}</td>
                    <td class="{{ ($w['net_per_hour'] ?? 0) < 0 ? 'cp-neg' : '' }}">{{ $w['net_per_hour'] !== null ? $money($w['net_per_hour']) : '-' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <p class="cp-muted" style="margin-top:8px;">Whatnot = sales marked Whatnot in the ERP (rung up by store staff or entered on the seller link). Shows and hours come from the Whatnot stream log imported on the Whatnot seller report{{ count($d['stream_months']) ? ' (' . implode(', ', array_map($mlabel, $d['stream_months'])) . ')' : '' }}; months without a log show "-". Host pay is what was booked to "Whatnot Host Commission" that month, so it lands when he is paid, not when he streamed. Staff often ring Whatnot sales at sticker, so revenue can differ from what Whatnot paid out.</p>
    </div>

    <div class="cp-card">
        <h2>Month by month</h2>
        <div class="cp-scroll">
        <table class="cp-table">
            <thead><tr><th>Channel</th><th>Revenue</th><th>Orders</th><th>Avg order</th><th>Units</th><th>COGS</th><th>Cost known</th><th>Gross profit</th><th>Margin</th><th>Fees</th><th>Host pay</th><th>Profit after fees</th></tr></thead>
            <tbody>
            @foreach(array_reverse($d['months']) as $m)
                <tr class="cp-month"><td colspan="12">{{ $mlabel($m) }}{{ $m === $d['current_month'] ? ' (month to date)' : '' }}</td></tr>
                @foreach($order as $ch)
                    @if(isset($d['rows'][$m][$ch]))
                        @php $r = $d['rows'][$m][$ch]; @endphp
                        <tr>
                            <td>{{ $labels[$ch] }}</td>
                            <td>{{ $money($r['revenue']) }}</td>
                            <td>{{ number_format($r['orders']) }}</td>
                            <td>${{ number_format($r['avg_order'], 2) }}</td>
                            <td>{{ number_format($r['units']) }}</td>
                            <td>{{ $money($r['cogs']) }}{!! ($r['cogs_est'] > 0.05 * max(1, $r['cogs'])) ? $est : '' !!}</td>
                            <td>{!! $r['from_orders'] ? 'order records' . $est : number_format($r['coverage']) . '%' !!}</td>
                            <td>{{ $money($r['gp']) }}</td>
                            <td>{{ number_format($r['margin'], 1) }}%</td>
                            <td title="{{ $r['fee_note'] }}">{{ $money($r['fees']) }}{!! $r['fees_est'] ? $est : '' !!}</td>
                            <td>{{ $r['host_pay'] > 0 ? $money($r['host_pay']) : '' }}</td>
                            <td class="{{ $r['net'] < 0 ? 'cp-neg' : '' }}">{{ $money($r['net']) }}</td>
                        </tr>
                    @endif
                @endforeach
            @endforeach
            </tbody>
        </table>
        </div>
    </div>

    <div class="cp-card">
        <h2>Website and Discogs: order records vs what the ERP has booked</h2>
        @if($d['order_records'] === null)
            <p class="cp-neg"><strong>The website's order records could not be reached, so website and Discogs above are the ERP's own sales (cancelled/refunded orders left out, duplicate bookings not caught).</strong></p>
        @endif
        <div class="cp-scroll">
        <table class="cp-table">
            <thead><tr><th>Month</th><th>Website: order records</th><th>ERP booked</th><th>ERP for cancelled/refunded orders</th><th>Discogs: order records</th><th>ERP booked</th><th>ERP for cancelled/refunded orders</th></tr></thead>
            <tbody>
            @foreach($d['months'] as $m)
                @php $rec = $d['order_records'] ?? []; $eb = $d['erp_booked'][$m] ?? []; @endphp
                <tr>
                    <td>{{ $mlabel($m) }}</td>
                    <td>{{ isset($rec['web'][$m]) ? $money($rec['web'][$m]['revenue']) . ' (' . $rec['web'][$m]['orders'] . ')' : '-' }}</td>
                    <td>{{ isset($eb['web']) ? $money($eb['web']['revenue']) . ' (' . $eb['web']['orders'] . ')' : '-' }}</td>
                    <td>{{ isset($eb['void_web']) ? $money($eb['void_web']['revenue']) . ' (' . $eb['void_web']['orders'] . ')' : '-' }}</td>
                    <td>{{ isset($rec['discogs'][$m]) ? $money($rec['discogs'][$m]['revenue']) . ' (' . $rec['discogs'][$m]['orders'] . ')' : '-' }}</td>
                    <td>{{ isset($eb['discogs']) ? $money($eb['discogs']['revenue']) . ' (' . $eb['discogs']['orders'] . ')' : '-' }}</td>
                    <td>{{ isset($eb['void_discogs']) ? $money($eb['void_discogs']['revenue']) . ' (' . $eb['void_discogs']['orders'] . ')' : '-' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <p class="cp-muted" style="margin-top:8px;">Revenue (orders). The report uses the order records: paid website orders and Discogs orders, item prices only, with cancelled orders and cancelled items taken out. The ERP numbers are shown only to explain the gap: some website orders were booked into the ERP more than once, and sales for cancelled or refunded orders were never reversed. None of these ERP sales are counted in Pico or Hollywood store revenue. COGS for website and Discogs is estimated from the ERP cost ratio.</p>
    </div>

    <div class="cp-card">
        <h2>How the numbers are worked out</h2>
        <ul class="cp-notes">
            <li><strong>Channels.</strong> Whatnot = sales marked Whatnot. Discogs and Website = revenue, orders and units from nivessa.com's own order records, net of cancellations (see the table above); the ERP's copies of those sales are left out of every other channel. Space rentals = venue bookings. Pico and Hollywood store = everything else rung at that store.</li>
            <li><strong>COGS.</strong> Cost from the purchase the item came from where the sale is linked to one, else the item's purchase price. "Cost known" is the share of revenue that has a cost. The rest (register-glitch items, sodas, stickers, manual items) gets the same cost ratio as the rest of that channel that month <sup class="cp-est">est</sup>.</li>
            <li><strong>Discogs COGS is an estimate.</strong> Discogs Warehouse sales are booked on one placeholder product with no cost, and most warehouse stock has no purchase price, so Discogs uses what used items cost us when they sell in the stores{{ $d['discogs_ratio'] !== null ? ' (' . number_format($d['discogs_ratio'] * 100, 1) . '% of the sale price)' : '' }}. Used items bought in bulk often carry little or no cost in the ERP, so this ratio is low and Discogs profit (and the used-heavy Pico margin) is likely overstated: read it as a ceiling, not the real figure.</li>
            <li><strong>Fees.</strong> Stores: Clover fees as booked in expenses, split between Pico and Hollywood by revenue (they are mostly booked to one store). Whatnot: {{ $d['wn_fee_rate'] !== null ? 'what Whatnot kept on the orders in its payout report (' . number_format($d['wn_fee_rate'] * 100, 1) . '% of item price)' : '8% commission + 2.9% + 30c per order' }} <sup class="cp-est">est</sup>. Discogs: 9% selling fee + 2.9% + 30c payments <sup class="cp-est">est</sup>. Website: 2.9% + 30c card fee <sup class="cp-est">est</sup>.</li>
            <li><strong>Not included:</strong> rent, staff wages (other than Whatnot host pay), shipping labels and packaging.</li>
        </ul>
    </div>
</section>
@endsection
