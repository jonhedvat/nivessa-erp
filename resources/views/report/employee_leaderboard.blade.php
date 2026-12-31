@extends('layouts.app')
@section('title', 'Daily Store Dashboard')

@section('content')
{{-- POS-create visual language (Inter Tight + cream palette) applied to the
     leaderboard. Pure reskin: a single scoped style block with !important
     overrides — no markup changes — so it can't collide with concurrent edits
     to the table body. Tokens mirror sale_pos/partials/_redesign_v2.blade.php. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap" media="print" onload="this.media='all'">
<style>
    /* ---- POS tokens ---- */
    .content-wrapper, body { background: #FAF6EE !important; }
    .content-header, .content, .content .box, .content .btn, .content input,
    .content select, .content textarea, .content table {
        font-family: "Inter Tight", system-ui, -apple-system, sans-serif !important;
        color: #1F1B16;
    }
    .content-header > h1 { font-weight: 800; font-size: 26px; color: #1F1B16; letter-spacing: -.01em; }
    .content-header > h1 > .fa-trophy { color: #E8CF68; }
    .content-header > h1 small { color: #8E8273; font-weight: 500; }

    /* ---- cards ---- */
    .content .box { background: #FFFFFF !important; border: 1px solid #ECE3CF !important;
        border-top: 1px solid #ECE3CF !important; border-radius: 10px !important;
        box-shadow: 0 1px 2px rgba(31,27,22,.06) !important; }
    .content .box .box-header { border-bottom: 1px solid #ECE3CF !important; }
    .content .box .box-title { font-weight: 700; color: #1F1B16; }
    .content .box .box-body { padding: 18px 20px !important; }

    /* ---- labels + controls ---- */
    .content label { font-size: 11px; font-weight: 600; letter-spacing: .12em;
        text-transform: uppercase; color: #8E8273; }
    .content .form-control { border: 1px solid #DFD2B3 !important; border-radius: 8px !important;
        box-shadow: none !important; color: #1F1B16 !important; background: #FFFFFF !important; }
    .content .form-control:focus { border-color: #E8CF68 !important;
        box-shadow: 0 0 0 3px rgba(232,207,104,.25) !important; }
    .content .input-group-btn .btn-primary,
    .content .btn-primary { background: #1F1B16 !important; border: 1px solid #1F1B16 !important;
        color: #FAF6EE !important; border-radius: 8px !important; font-weight: 700;
        letter-spacing: .02em; }
    .content .btn-primary:hover { background: #000 !important; }
    .content .text-muted { color: #8E8273 !important; }

    /* ---- banners ---- */
    .content .alert-info { background: #FFF9DB !important; border: 1px solid #E8CF68 !important;
        border-left: 4px solid #E8CF68 !important; color: #5A4410 !important; border-radius: 10px !important; }
    .content .alert-info strong { color: #5A4410 !important; }
    .content .alert-success { background: #EAF3EC !important; border: 1px solid #2F6B3E !important;
        color: #2F6B3E !important; border-radius: 10px !important; }
    .content .alert-warning { border-radius: 10px !important; }

    /* ---- leaderboard table ---- */
    .lb-store-head { font-weight: 800 !important; color: #1F1B16 !important; font-size: 14px !important;
        text-transform: uppercase; letter-spacing: .05em; }
    .lb-table thead tr { color: #8E8273 !important; }
    .lb-table th { border-bottom: 1px solid #ECE3CF !important; }
    .lb-table td { border-top: 1px solid #F4ECD9 !important; }
    .lb-table tbody tr:hover { background: #FAF6EE !important; }
    .lb-rank-1, .lb-rank-2, .lb-rank-3 { border-radius: 6px; }
    .lb-me { background: #FFF9DB !important; }
    .lb-hit { color: #2F6B3E !important; }
    .lb-soon-badge { background: #FFF9DB !important; color: #5A4410 !important; }

    /* ---- grouped commission columns: one tint per group, divider on first ---- */
    .lb-table .g-list  { background: #F3EFE3 !important; }   /* listing group  */
    .lb-table .g-sales { background: #EAF1F4 !important; }   /* sales group    */
    .lb-table .g-total { background: #FFF6CF !important; font-weight: 700 !important; } /* total */
    .lb-table th.g-list, .lb-table th.g-sales, .lb-table th.g-total { color: #5A4410 !important; }
    .lb-table .g-first { border-left: 2px solid #E2D9C2 !important; }

    /* ---- live KPI strip: muted, neutral tones (ahead/behind still readable) ---- */
    /* Light KPI strip: white cards, dark values; ahead/behind shown by the
       value color only so the strip stays calm and easy to read. */
    .lb-live-card { border-radius: 10px !important; background: #FFFFFF !important;
        border: 1px solid #ECE3CF !important; color: #1F1B16 !important; }
    .lb-up, .lb-down, .lb-neutral { background: #FFFFFF !important; }
    .lb-live-lbl { color: #8E8273 !important; opacity: 1 !important; }
    .lb-live-sub { color: #8E8273 !important; opacity: 1 !important; }
    .lb-live-val { color: #1F1B16 !important; }
    .lb-up .lb-live-val { color: #2F6B3E !important; }
    .lb-down .lb-live-val { color: #B4462F !important; }
    .lb-bar { background: #F1ECDD !important; }
    .lb-bar-fill { background: #6E8A78 !important; }
    .lb-bar-pace { background: rgba(0,0,0,.45) !important; }
</style>
<section class="content-header" style="display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:6px;">
    <h1 style="margin:0;"><i class="fa fa-trophy"></i> Daily Store Dashboard <small>live store KPIs &amp; staff performance</small></h1>
    @include('partials.pin_button', ['pinUrl' => url('/reports/employee-leaderboard'), 'pinLabel' => 'Daily Store Dashboard'])
</section>

<section class="content">

    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <form method="GET" action="{{ action('ReportController@employeeLeaderboard') }}" id="lb-period-form"
          style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin:0 0 14px;">
        <label style="margin:0;">Period</label>
        <select name="period" class="form-control" id="lb-period" onchange="lbPeriodChange(this)" style="width:auto; display:inline-block;">
            <option value="today" @if($period==='today') selected @endif>Today</option>
            <option value="yesterday" @if($period==='yesterday') selected @endif>Yesterday</option>
            <option value="this_week" @if($period==='this_week') selected @endif>This week</option>
            <option value="last_week" @if($period==='last_week') selected @endif>Previous week</option>
            <option value="last_7" @if($period==='last_7') selected @endif>Last 7 days</option>
            <option value="this_month" @if($period==='this_month') selected @endif>This month</option>
            <option value="last_month" @if($period==='last_month') selected @endif>Last month</option>
            <option value="last_30" @if($period==='last_30') selected @endif>Last 30 days</option>
            <option value="this_quarter" @if($period==='this_quarter') selected @endif>This quarter</option>
            <option value="custom" @if($period==='custom') selected @endif>Custom dates&hellip;</option>
        </select>
        <span class="text-muted" style="font-size:12px;">{{ $start->format('M j') }} &rarr; {{ $end->format('M j, Y') }}</span>
        <span id="lb-custom" style="@if($period!=='custom') display:none; @endif">
            <input type="date" name="start_date" class="form-control" style="width:auto; display:inline-block;" value="{{ $start->format('Y-m-d') }}">
            <input type="date" name="end_date" class="form-control" style="width:auto; display:inline-block;" value="{{ $end->format('Y-m-d') }}">
            <button type="submit" class="btn btn-primary btn-sm">Go</button>
        </span>
    </form>
    <script>
        function lbPeriodChange(sel) {
            if (sel.value === 'custom') {
                document.getElementById('lb-custom').style.display = '';
            } else {
                document.getElementById('lb-period-form').submit();
            }
        }
    </script>

    @php $me = auth()->user()->id; @endphp

    <style>
        .lb-rank { font-size:16px; font-weight:800; text-align:center; width:44px; }
        .lb-rank-1 { background:#E8CF68; color:#5A4410; }
        .lb-rank-2 { background:#EAE3D2; color:#5F5E5A; }
        .lb-rank-3 { background:#EAE3D2; color:#5F5E5A; }
        .lb-me { background:#eef2ff; }
        .lb-table td, .lb-table th { vertical-align:middle; padding:10px 10px; font-size:14px; }
        .lb-hit { color:#1b7a32; font-weight:700; }
        .lb-miss { color:#9aa0a6; }
        .lb-comm { background:#f1faf3; font-weight:700; color:#1b5e20; }
        .lb-soon { background:#f7f7f9; }
        .lb-soon-badge { display:inline-block; background:#e3e6ec; color:#6b7280; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.4px; border-radius:10px; padding:2px 8px; }
        .lb-listed-link { color:#1f2937; border-bottom:1px dashed #c7b870; cursor:pointer; }
        .lb-listed-link:hover { color:#8a6d00; border-bottom-color:#8a6d00; text-decoration:none; }
        .lb-store-head { font-size:16px; font-weight:700; margin:0 0 8px; }
        .lb-sub { font-size:11px; color:#9aa0a6; }
        .lb-live { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin:0 0 12px; }
        .lb-live-card { border-radius:8px; padding:10px 12px; color:#fff; }
        .lb-up { background:#2e7d32; }
        .lb-down { background:#c62828; }
        .lb-neutral { background:#455a64; }
        .lb-live-lbl { font-size:10px; text-transform:uppercase; letter-spacing:.05em; opacity:.9; }
        .lb-live-val { font-size:22px; font-weight:800; line-height:1.1; margin-top:2px; }
        .lb-live-sub { font-size:11px; opacity:.92; margin-top:3px; }
        .lb-bar { position:relative; height:9px; background:rgba(255,255,255,.28); border-radius:6px; margin:7px 0 5px; }
        .lb-bar-fill { position:absolute; left:0; top:0; height:100%; background:#fff; border-radius:6px; transition:width .4s ease; }
        .lb-bar-pace { position:absolute; top:-2px; width:2px; height:13px; background:rgba(0,0,0,.55); }
        /* Performance view: hide the payroll/commission columns until asked for. */
        .lb-hide-comm .g-list, .lb-hide-comm .g-sales, .lb-hide-comm .g-total, .lb-hide-comm .g-pay { display:none; }
        .lb-no-pay .g-pay { display:none; }
    </style>

    <div style="text-align:right; margin-bottom:12px;">
        <button type="button" id="lb-comm-toggle" class="btn btn-sm" style="background:#1F1B16; border:1px solid #1F1B16; color:#FAF6EE; font-weight:600;" onclick="lbToggleComm()">Show commissions</button>
        <a href="{{ url('/admin/listing-commissions') }}" class="btn btn-sm" style="margin-left:8px; background:#E8CF68; border:1px solid #E8CF68; color:#5A4410; font-weight:700;">Pay commissions</a>
    </div>
    <script>
        function lbToggleComm() {
            var el = document.getElementById('lb-stores');
            var btn = document.getElementById('lb-comm-toggle');
            var hidden = el.classList.toggle('lb-hide-comm');
            btn.textContent = hidden ? 'Show commissions' : 'Hide commissions';
        }
    </script>

    <div class="row lb-hide-comm {{ $showPay ? '' : 'lb-no-pay' }}" id="lb-stores">
        @forelse($stores as $store)
            <div class="col-md-12" style="float:none;width:100%;clear:both;display:block;">
                <div class="box box-solid">
                    <div class="box-body table-responsive">
                        <p class="lb-store-head">{{ $store['name'] }}</p>
                        @if(!empty($store['live']))
                            @php $lv = $store['live']; @endphp
                            <div class="lb-live" data-live-loc="{{ $store['id'] }}">
                                @php
                                    $tw = $lv['target_full'] > 0 ? min(100, max(0, $lv['revenue_today'] / $lv['target_full'] * 100)) : 0;
                                    $pw = $lv['target_full'] > 0 ? min(100, max(0, $lv['target_so_far'] / $lv['target_full'] * 100)) : 0;
                                @endphp
                                <div class="lb-live-card {{ $lv['target_state'] === 'ahead' ? 'lb-up' : 'lb-down' }}" data-tile="target">
                                    <div class="lb-live-lbl">Today's sales vs goal</div>
                                    <div class="lb-live-val" data-f="revenue_today">${{ number_format($lv['revenue_today']) }}</div>
                                    <div class="lb-bar" title="Full-day target ${{ number_format($lv['target_full']) }}">
                                        <div class="lb-bar-fill" data-f-bar="target" style="width: {{ round($tw, 1) }}%"></div>
                                        <div class="lb-bar-pace" data-f-pace="target" style="left: {{ round($pw, 1) }}%"></div>
                                    </div>
                                    <div class="lb-live-sub">Should be at <span data-f="target_so_far">${{ number_format($lv['target_so_far']) }}</span> by now &middot; ${{ number_format($lv['target_full']) }} goal for the day</div>
                                </div>
                                <div class="lb-live-card {{ $lv['lfl_state'] === 'ahead' ? 'lb-up' : ($lv['lfl_state'] === 'behind' ? 'lb-down' : 'lb-neutral') }}" data-tile="lfl">
                                    <div class="lb-live-lbl">Vs same day last year</div>
                                    <div class="lb-live-val" data-f="lfl_pct">@if($lv['lfl_pct'] === null) — @else {{ ($lv['lfl_pct'] >= 0 ? '+' : '') . number_format($lv['lfl_pct'], 1) }}% @endif</div>
                                    <div class="lb-live-sub">Last year was at <span data-f="lfl_last_year">${{ number_format($lv['lfl_last_year']) }}</span> by this time</div>
                                </div>
                                <div class="lb-live-card lb-neutral" data-tile="tx">
                                    <div class="lb-live-lbl">Transactions today</div>
                                    <div class="lb-live-val" data-f="tx_count">{{ number_format($lv['tx_count']) }}</div>
                                    <div class="lb-live-sub">avg sale <span data-f="avg_tx">${{ number_format($lv['avg_tx'], 2) }}</span></div>
                                </div>
                            </div>
                        @endif
                        <table class="table table-condensed lb-table">
                            <thead>
                                <tr style="color:#6b7280; text-transform:uppercase; font-size:12px; letter-spacing:.5px;">
                                    <th class="text-center">#</th>
                                    <th>Employee</th>
                                    <th class="text-right">Sales / hr</th>
                                    <th class="text-right">Hours</th>
                                    <th class="text-right">Sales</th>
                                    <th class="text-right">Pace</th>
                                    <th class="text-right g-list g-first">Items listed</th>
                                    <th class="text-right g-list">Sales from listed</th>
                                    <th class="text-right g-list" title="Listing commission earned since May 15 — matches the Pay Commissions page">Listing earned</th>
                                    <th class="text-right g-sales g-first">Sales target</th>
                                    <th class="text-right g-sales" title="Sales-goal bonus earned (from Jun 15)">Sales commission</th>
                                    <th class="text-right g-total" title="Listing earned + sales commission">Total commission</th>
                                    <th class="text-right g-pay" title="Commission already paid out (listing; sales bonus is paid manually)">Commission paid</th>
                                    <th class="text-right g-pay" title="Still owed — unpaid listing commission + sales bonus">Commission owed</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($store['rows'] as $i => $r)
                                    @php
                                        $rank = $i + 1;
                                        $rank_cls = $rank === 1 ? 'lb-rank-1' : ($rank === 2 ? 'lb-rank-2' : ($rank === 3 ? 'lb-rank-3' : ''));
                                        $no_hours = is_null($r->revenue_per_hour);
                                    @endphp
                                    @if(($r->non_whatnot_revenue ?? 0) <= 0 && ($r->hours_worked ?? 0) <= 0)
                                        @continue
                                    @endif
                                    <tr class="{{ $r->user_id == $me ? 'lb-me' : '' }}">
                                        <td class="lb-rank {{ $no_hours ? '' : $rank_cls }}">{{ $no_hours ? '—' : $rank }}</td>
                                        <td>
                                            <strong>{{ $r->employee }}</strong>
                                        </td>
                                        <td class="text-right">@if(!$no_hours)<strong style="color:#1F1B16;">${{ number_format($r->revenue_per_hour, 0) }}</strong>@else — @endif</td>
                                        <td class="text-right">
                                            @if($r->hours_worked > 0)
                                                {{ number_format($r->hours_worked, 1) }}h
                                                @if(($r->hour_peak ?? 0) > 0 || ($r->hour_offpeak ?? 0) > 0)<div class="lb-sub">{{ number_format($r->hour_peak, 1) }}h peak · {{ number_format($r->hour_offpeak, 1) }}h off</div>@endif
                                            @else <span class="text-muted">—</span>@endif
                                        </td>
                                        <td class="text-right">${{ number_format($r->non_whatnot_revenue, 0) }}</td>
                                        <td class="text-right">
                                            @if(!is_null($r->hour_pace_pct))
                                                @if($r->hour_pace_pct >= 100)<span class="lb-hit">{{ number_format($r->hour_pace_pct, 0) }}%</span>@else<span class="lb-miss">{{ number_format($r->hour_pace_pct, 0) }}%</span>@endif
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        @php
                                            $listedAttrs = 'data-listed="1" data-user="'.$r->user_id.'" data-name="'.e($r->employee).'" data-loc="'.$store['id'].'" data-store="'.e($store['name']).'"';
                                            // Cumulative sales commission (since go-live) from the same
                                            // source as the Pay Commissions page, so the two reconcile.
                                            $ss = $salesSummary->get($r->user_id);
                                            $sales_earned = $ss ? (float) $ss->earned : 0.0;
                                            $sales_paid   = $ss ? (float) $ss->paid   : 0.0;
                                            $sales_owed   = $ss ? (float) $ss->owed   : 0.0;
                                            $total_comm = round((float) $r->listing_earned + $sales_earned, 2);
                                            $comm_paid  = round((float) $r->listing_paid + $sales_paid, 2);
                                            $comm_owed  = round((float) $r->listing_owed + $sales_owed, 2);
                                        @endphp
                                        <td class="text-right g-list g-first">@if($r->priced_count > 0)<a href="#" class="lb-listed-link" {!! $listedAttrs !!}>{{ number_format($r->priced_count, 0) }}</a>@else <span class="text-muted">—</span>@endif</td>
                                        <td class="text-right g-list">@if($r->priced_revenue > 0)<a href="#" class="lb-listed-link" {!! $listedAttrs !!}>${{ number_format($r->priced_revenue, 0) }}</a>@else ${{ number_format($r->priced_revenue, 0) }}@endif</td>
                                        <td class="text-right g-list">@if($r->listing_earned > 0)${{ number_format($r->listing_earned, 2) }}@else <span class="text-muted">—</span>@endif</td>
                                        <td class="text-right g-sales g-first">
                                            @if(!is_null($r->hour_target))
                                                ${{ number_format($r->hour_target, 0) }}
                                                <div class="lb-sub">+{{ rtrim(rtrim(number_format($r->hour_target_stretch_pct, 1), '0'), '.') }}% vs store rate</div>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="text-right g-sales">@if($sales_earned > 0)${{ number_format($sales_earned, 2) }}@else <span class="text-muted">—</span>@endif</td>
                                        <td class="text-right g-total">@if($total_comm > 0)<strong>${{ number_format($total_comm, 2) }}</strong>@else <span class="text-muted">—</span>@endif</td>
                                        <td class="text-right g-pay">@if($comm_paid > 0)<span class="text-muted">${{ number_format($comm_paid, 2) }}</span>@else <span class="text-muted">—</span>@endif</td>
                                        <td class="text-right g-pay">@if($comm_owed > 0)<strong>${{ number_format($comm_owed, 2) }}</strong>@else <span class="text-muted">—</span>@endif</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="14" class="text-center text-muted">No activity in this window.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-md-12"><div class="alert alert-warning">No active store locations found.</div></div>
        @endforelse
    </div>

    {{-- Drill-down: items a person listed that sold in this window/store --}}
    <div class="modal fade" id="lb-listed-modal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="lb-listed-title">Items listed &amp; sold</h4>
                    <div class="text-muted" id="lb-listed-sub" style="font-size:12px;"></div>
                </div>
                <div class="modal-body" style="max-height:65vh; overflow:auto;">
                    <div id="lb-listed-loading" class="text-muted text-center" style="padding:24px;">Loading…</div>
                    <table class="table table-condensed" id="lb-listed-table" style="display:none;">
                        <thead>
                            <tr style="color:#6b7280; text-transform:uppercase; font-size:10px; letter-spacing:.5px;">
                                <th>Item</th>
                                <th class="text-right">Units sold</th>
                                <th class="text-right">Revenue</th>
                                <th class="text-right">Listing pay</th>
                            </tr>
                        </thead>
                        <tbody id="lb-listed-body"></tbody>
                        <tfoot>
                            <tr style="font-weight:700; border-top:2px solid #ECE3CF;">
                                <td>Total</td>
                                <td class="text-right" id="lb-listed-total-units"></td>
                                <td class="text-right" id="lb-listed-total-rev"></td>
                                <td class="text-right" id="lb-listed-total-comm"></td>
                            </tr>
                        </tfoot>
                    </table>
                    <div id="lb-listed-empty" class="text-muted text-center" style="display:none; padding:24px;">No listed items sold in this window.</div>
                </div>
            </div>
        </div>
    </div>

</section>
@stop

@section('javascript')
<script>
(function () {
    var DATA_URL = "{{ $live_data_url ?? '' }}";
    if (!DATA_URL) return;

    function money(n)  { return '$' + Math.round(n).toLocaleString(); }
    function money2(n) { return '$' + Number(n).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}); }

    function setState(card, state) {
        if (!card) return;
        card.classList.remove('lb-up', 'lb-down', 'lb-neutral');
        card.classList.add(state === 'ahead' ? 'lb-up' : (state === 'behind' ? 'lb-down' : 'lb-neutral'));
    }
    function setField(scope, name, value) {
        var el = scope.querySelector('[data-f="' + name + '"]');
        if (el) el.textContent = value;
    }

    // Each store's live strip refreshes independently from the same endpoint
    // the /store-performance dashboard uses, scoped by location id. The
    // leaderboard tables themselves are a fixed window and never re-fetch.
    function refreshAll() {
        document.querySelectorAll('[data-live-loc]').forEach(function (scope) {
            var loc = scope.getAttribute('data-live-loc');
            fetch(DATA_URL + '?location_id=' + loc, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d) return;
                    setField(scope, 'revenue_today', money(d.revenue_today));
                    setField(scope, 'target_pct', Math.round(d.target_pct) + '%');
                    setField(scope, 'target_so_far', money(d.target_so_far));
                    setState(scope.querySelector('[data-tile="target"]'), d.target_state);

                    var tFull = Number(d.target_full) || 0;
                    var fillEl = scope.querySelector('[data-f-bar="target"]');
                    var paceEl = scope.querySelector('[data-f-pace="target"]');
                    if (fillEl) fillEl.style.width = (tFull > 0 ? Math.min(100, Math.max(0, d.revenue_today / tFull * 100)) : 0) + '%';
                    if (paceEl) paceEl.style.left = (tFull > 0 ? Math.min(100, Math.max(0, d.target_so_far / tFull * 100)) : 0) + '%';

                    setField(scope, 'lfl_pct', d.lfl_pct === null ? '—' : (d.lfl_pct >= 0 ? '+' : '') + Number(d.lfl_pct).toFixed(1) + '%');
                    setField(scope, 'lfl_last_year', money(d.lfl_last_year));
                    setState(scope.querySelector('[data-tile="lfl"]'), d.lfl_state);

                    setField(scope, 'tx_count', Number(d.tx_count).toLocaleString());
                    setField(scope, 'avg_tx', money2(d.avg_tx));
                })
                .catch(function () { /* keep last good values on transient error */ });
        });
    }

    setInterval(refreshAll, 60000);
})();

// Items-listed drill-down: click a person's "items listed" / "sales from
// listed" to see exactly which of their listings sold, best-sellers first.
(function () {
    var URL = "{{ $listed_items_url ?? '' }}";
    var START = "{{ optional($start)->toDateString() }}";
    var END   = "{{ optional($end)->toDateString() }}";
    if (!URL) return;

    function money(n) { return '$' + Math.round(Number(n)).toLocaleString(); }

    document.addEventListener('click', function (ev) {
        var a = ev.target.closest ? ev.target.closest('.lb-listed-link') : null;
        if (!a) return;
        ev.preventDefault();

        var user = a.getAttribute('data-user');
        var loc  = a.getAttribute('data-loc');
        var name = a.getAttribute('data-name') || '';
        var store = a.getAttribute('data-store') || '';

        document.getElementById('lb-listed-title').textContent = name + ' — items listed & sold';
        document.getElementById('lb-listed-sub').textContent = store;
        document.getElementById('lb-listed-loading').style.display = '';
        document.getElementById('lb-listed-table').style.display = 'none';
        document.getElementById('lb-listed-empty').style.display = 'none';
        document.getElementById('lb-listed-body').innerHTML = '';

        if (window.jQuery) { jQuery('#lb-listed-modal').modal('show'); }

        var qs = '?user_id=' + encodeURIComponent(user) +
                 '&location_id=' + encodeURIComponent(loc) +
                 '&start_date=' + encodeURIComponent(START) +
                 '&end_date=' + encodeURIComponent(END);

        fetch(URL + qs, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                document.getElementById('lb-listed-loading').style.display = 'none';
                if (!d || !d.items || d.items.length === 0) {
                    document.getElementById('lb-listed-empty').style.display = '';
                    return;
                }
                var rows = d.items.map(function (it) {
                    var nameCell = document.createElement('div');
                    nameCell.textContent = it.product; // textContent escapes
                    return '<tr><td>' + nameCell.innerHTML + '</td>' +
                           '<td class="text-right">' + Number(it.units).toLocaleString() + '</td>' +
                           '<td class="text-right">' + money(it.revenue) + '</td>' +
                           '<td class="text-right">' + money(it.commission) + '</td></tr>';
                }).join('');
                document.getElementById('lb-listed-body').innerHTML = rows;
                document.getElementById('lb-listed-total-units').textContent = Number(d.total_units).toLocaleString();
                document.getElementById('lb-listed-total-rev').textContent = money(d.total_revenue);
                document.getElementById('lb-listed-total-comm').textContent = money(d.total_commission);
                document.getElementById('lb-listed-table').style.display = '';
            })
            .catch(function () {
                document.getElementById('lb-listed-loading').style.display = 'none';
                document.getElementById('lb-listed-empty').style.display = '';
            });
    });
})();
</script>
@stop
