@extends('layouts.app')
@section('title', 'Recent Sales Feed')

@section('content')
@include('sale_pos.partials._redesign_v2')
<script>
    document.body.classList.add('pos-v2','pos-list-v2');
    // Auto-refresh every 30 seconds so the feed stays live without
    // a manual reload. Pauses while the user has a focused select/input
    // (changing filters), and skips refresh when the tab is hidden so
    // background tabs don't keep hammering the server. Disabled on
    // past-day views - yesterday's data won't change, no point reloading.
    (function () {
        var IS_TODAY = {{ $is_today ? 'true' : 'false' }};
        if (!IS_TODAY) return;
        var REFRESH_MS = 30000;
        function tick() {
            if (document.hidden) return;
            var ae = document.activeElement;
            if (ae && (ae.tagName === 'SELECT' || ae.tagName === 'INPUT' || ae.tagName === 'TEXTAREA')) return;
            window.location.reload();
        }
        setInterval(tick, REFRESH_MS);
    })();
</script>

<style>
    body.pos-list-v2 section.content { background: #FAF6EE; }
    .rf-wrap { max-width: 1400px; margin: 0 auto; }
    .rf-day-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; align-items: start; }
    .rf-day-col { min-width: 0; }
    .rf-day-col-head { background: #FFFFFF; border: 1px solid #ECE3CF; border-radius: 10px;
        padding: 10px 14px; margin-bottom: 10px; box-shadow: 0 1px 2px rgba(31,27,22,.06);
        display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; }
    .rf-day-col-head .rf-day-store-name { font-size: 14px; font-weight: 700; color: #1F1B16;
        text-transform: uppercase; letter-spacing: .06em; }
    .rf-day-col-head .rf-day-col-summary { font-size: 12px; color: #5A5045; }
    .rf-day-empty { background: #FFFFFF; border: 1px dashed #DFD2B3; border-radius: 10px;
        padding: 18px; text-align: center; color: #8A7C6A; font-size: 13px; }
    .rf-card.rf-clover-pending { border-left: 4px solid #C99A2A; background: #FDF9EC; }
    .rf-card.rf-clover-pending .rf-orphan-tag { background: #C99A2A; color: #fff; }
    @media (max-width: 1000px) { .rf-day-grid { grid-template-columns: 1fr; } }
    .rf-filters { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap;
        background: #FFFFFF; border: 1px solid #ECE3CF; border-radius: 10px;
        padding: 14px 16px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(31,27,22,.06); }
    .rf-filters label { color: #5A5045; font-weight: 600; font-size: 12px;
        text-transform: uppercase; letter-spacing: .06em; display: block; margin-bottom: 4px; }
    .rf-filters .form-control { border: 1px solid #DFD2B3; border-radius: 7px; color: #1F1B16; }
    .rf-count { color: #5A5045; font-size: 13px; margin-left: auto; }
    .rf-export { display: inline-flex; align-items: center; gap: 6px;
        background: #1F1B16; color: #FAF6EE !important; border: 1px solid #1F1B16;
        border-radius: 7px; padding: 8px 14px; font-size: 13px; font-weight: 600;
        text-decoration: none !important; transition: background .15s, border-color .15s; }
    .rf-export:hover { background: #3A3128; border-color: #3A3128; }

    .rf-card { background: #FFFFFF; border: 1px solid #ECE3CF; border-radius: 10px;
        padding: 14px 16px; margin-bottom: 12px; box-shadow: 0 1px 2px rgba(31,27,22,.06);
        font-family: "Inter Tight", system-ui, sans-serif; color: #1F1B16; }
    .rf-head { display: flex; justify-content: space-between; align-items: baseline;
        gap: 10px; flex-wrap: wrap; padding-bottom: 10px;
        border-bottom: 1px dashed #ECE3CF; margin-bottom: 10px; }
    .rf-head-left { display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; }
    .rf-invoice { font-weight: 700; font-size: 15px; letter-spacing: -.01em; }
    .rf-invoice a { color: #1F1B16; text-decoration: none; border-bottom: 1px dotted #BFB096; }
    .rf-invoice a:hover { color: #8B6A1A; border-bottom-color: #8B6A1A; }
    .rf-time, .rf-store, .rf-customer, .rf-cashier { color: #5A5045; font-size: 13px; }
    .rf-cashier strong { color: #1F1B16; font-weight: 700; }
    .rf-tender { display: inline-block; padding: 1px 7px; border-radius: 999px;
        font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; }
    .rf-tender.tender-cash { background: #E6F2E0; border: 1px solid #B8D9A8; color: #2E6F40; }
    .rf-tender.tender-card { background: #E0EAF7; border: 1px solid #A8C0DD; color: #2E4A8A; }
    .rf-tender.tender-other { background: #F2EAE0; border: 1px solid #DDC8A8; color: #8B6A1A; }
    .rf-tender.tender-mixed { background: #F0E0F2; border: 1px solid #D5A8DD; color: #5E2E80; }
    .rf-tender.tender-credit { background: #FCE8C8; border: 1px solid #E6C079; color: #8A5A0A; }
    .rf-store-badge { display: inline-block; padding: 1px 7px; border-radius: 999px;
        background: #F7F1E3; border: 1px solid #DFD2B3; color: #5A5045;
        font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; }

    .rf-lines { list-style: none; padding: 0; margin: 0; }
    .rf-line { display: flex; justify-content: space-between; gap: 12px;
        padding: 4px 0; font-size: 14px; line-height: 1.4; }
    .rf-line-name { flex: 1; min-width: 0; }
    .rf-line-name .qty { color: #5A5045; font-weight: 600; margin-right: 6px; }
    .rf-line-price { color: #1F1B16; font-variant-numeric: tabular-nums;
        white-space: nowrap; font-weight: 500; }
    .rf-manual-tag { display: inline-block; margin-left: 6px; padding: 1px 6px;
        border-radius: 4px; background: #F7E8C2; color: #8B6A1A;
        font-size: 10px; font-weight: 700; text-transform: uppercase;
        letter-spacing: .06em; vertical-align: middle; }
    .rf-line-cat { display: block; margin-top: 1px; color: #8A7C6A;
        font-size: 11px; font-weight: 800; text-transform: uppercase;
        letter-spacing: .06em; }
    .rf-line-cat .sub { color: #BFB096; font-weight: 600; text-transform: none;
        letter-spacing: 0; margin-left: 4px; }
    /* Per-format colors. Sealed variants get a brighter shade than used. */
    .rf-line-cat.cat-vinyl-used     { color: #1F1B16; }
    .rf-line-cat.cat-vinyl-sealed   { color: #6B3F12; }
    .rf-line-cat.cat-cd-used        { color: #4A6FA5; }
    .rf-line-cat.cat-cd-sealed      { color: #1E5BAE; }
    .rf-line-cat.cat-cassette-used  { color: #C8602B; }
    .rf-line-cat.cat-cassette-sealed{ color: #E8742B; }
    .rf-line-cat.cat-7inch          { color: #7B3FA0; }
    .rf-line-cat.cat-8track         { color: #1A7A7A; }
    .rf-line-cat.cat-vhs            { color: #B23A3A; }
    .rf-line-cat.cat-dvd            { color: #A23A8C; }
    .rf-line-cat.cat-laserdisc      { color: #1A8A9A; }
    .rf-line-cat.cat-movies         { color: #8B2C2C; }
    .rf-line-cat.cat-books          { color: #2E6F40; }
    .rf-line-cat.cat-trading        { color: #A88B0F; }
    .rf-line-cat.cat-apparel        { color: #3A4A8A; }
    .rf-line-cat.cat-vgame          { color: #1F8B3F; }
    .rf-line-cat.cat-gear           { color: #4A4A4A; }
    .rf-line-cat.cat-gift           { color: #C8478A; }
    .rf-line-cat.cat-poster         { color: #B07A1A; }
    .rf-line-cat.cat-accessory      { color: #8B6A1A; }

    .rf-foot { display: flex; justify-content: space-between; align-items: flex-start;
        gap: 10px; flex-wrap: wrap; padding-top: 10px; margin-top: 8px;
        border-top: 1px dashed #ECE3CF; }
    .rf-foot-meta { color: #8A7C6A; font-size: 12px; }
    .rf-total { font-weight: 700; font-size: 16px; font-variant-numeric: tabular-nums; }
    .rf-total .lbl { color: #5A5045; font-weight: 600; font-size: 12px;
        text-transform: uppercase; letter-spacing: .06em; margin-right: 6px; }

    /* Reconcile block: ERP column vs Clover column, side by side. */
    .rf-recon { display: flex; gap: 24px; font-variant-numeric: tabular-nums; }
    .rf-recon-col { min-width: 90px; text-align: right; }
    .rf-recon-col .lbl { color: #5A5045; font-weight: 600; font-size: 11px;
        text-transform: uppercase; letter-spacing: .06em; margin-bottom: 2px; }
    .rf-recon-col .amt { color: #1F1B16; font-weight: 700; font-size: 16px;
        line-height: 1.2; }
    .rf-recon-col .sub { color: #8A7C6A; font-size: 11px; margin-top: 2px;
        line-height: 1.4; }
    .rf-recon.is-mismatch .rf-recon-clover .amt { color: #B0451A; }
    .rf-recon-mismatch-tag { display: inline-block; margin-left: 6px; padding: 1px 6px;
        border-radius: 4px; background: #FBE0D2; color: #B0451A;
        font-size: 10px; font-weight: 700; text-transform: uppercase;
        letter-spacing: .06em; vertical-align: middle; }

    /* Clover-only card: a charge that hit the terminal but has no ERP sale.
       Distinct purple-tinted accent so it's obvious in the feed without
       being alarming-red - these need investigation, not a fire drill. */
    .rf-card.rf-clover-orphan { border-left: 4px solid #7B3FA0; }
    .rf-card.rf-clover-orphan .rf-orphan-tag { display: inline-block; padding: 2px 8px;
        border-radius: 4px; background: #EFE0F5; color: #5E2E80;
        font-size: 11px; font-weight: 700; text-transform: uppercase;
        letter-spacing: .06em; }
    .rf-card.rf-clover-orphan .rf-orphan-note { color: #5A5045; font-size: 13px;
        font-style: italic; padding: 4px 0 6px; }
    .rf-card.rf-clover-orphan .rf-recon-clover .amt { color: #5E2E80; }

    .rf-empty { text-align: center; color: #8A7C6A; padding: 40px 20px;
        background: #FFFFFF; border: 1px dashed #DFD2B3; border-radius: 10px; }

    @media (max-width: 600px) {
        .rf-head, .rf-foot { flex-direction: column; align-items: flex-start; }
        .rf-line { font-size: 13px; }
    }
</style>

@php
    // Map a Nivessa category name to a CSS class for color-coding the
    // per-line category tag. Substring match (case-insensitive) so DB
    // names like "Used Vinyl", "CDs (Used)", "7\", 45 RPM" all hit the
    // right bucket. Order matters - check sealed variants first because
    // "sealed cd" also contains "cd".
    $rfCatClass = function ($name) {
        $n = strtolower(trim((string) $name));
        if ($n === '') return '';
        if (str_contains($n, 'sealed vinyl') || str_contains($n, 'new vinyl')) return 'cat-vinyl-sealed';
        if (str_contains($n, 'vinyl'))                                          return 'cat-vinyl-used';
        if (str_contains($n, '7"') || str_contains($n, '45 rpm') || str_contains($n, '7 inch')) return 'cat-7inch';
        if (str_contains($n, '8 track') || str_contains($n, '8-track') || str_contains($n, 'eight track')) return 'cat-8track';
        if (str_contains($n, 'sealed cd') || str_contains($n, 'cd (sealed)') || str_contains($n, 'new cd')) return 'cat-cd-sealed';
        if (str_contains($n, 'cd'))                                             return 'cat-cd-used';
        if (str_contains($n, 'sealed cassette') || str_contains($n, 'cassettes - sealed') || str_contains($n, 'new cassette')) return 'cat-cassette-sealed';
        if (str_contains($n, 'cassette'))                                       return 'cat-cassette-used';
        if (str_contains($n, 'vhs'))                                            return 'cat-vhs';
        if (str_contains($n, 'laser'))                                          return 'cat-laserdisc';
        if (str_contains($n, 'dvd') || str_contains($n, 'blu'))                 return 'cat-dvd';
        if (str_contains($n, 'movie'))                                          return 'cat-movies';
        if (str_contains($n, 'book') || str_contains($n, 'magazine'))           return 'cat-books';
        if (str_contains($n, 'trading'))                                        return 'cat-trading';
        if (str_contains($n, 'apparel') || str_contains($n, 'clothing'))        return 'cat-apparel';
        if (str_contains($n, 'video game'))                                     return 'cat-vgame';
        if (str_contains($n, 'record player') || str_contains($n, 'audio gear'))return 'cat-gear';
        if (str_contains($n, 'gift') || str_contains($n, 'toy'))                return 'cat-gift';
        if (str_contains($n, 'poster') || str_contains($n, 'picture'))          return 'cat-poster';
        if (str_contains($n, 'accessor') || str_contains($n, 'novelt'))         return 'cat-accessory';
        return '';
    };
@endphp

<section class="content-header" style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
    <h1 style="margin:0;">Recent Sales Feed</h1>
    {{-- Sarah 2026-07-03: let me hide the global shift-progress strip on this
         page when I want to. Per-browser preference (localStorage), no server. --}}
    <button type="button" id="rf-toggle-shift-strip"
            style="padding:6px 12px; background:#fff; border:1px solid #DFD2B3; border-radius:7px; color:#5A5045; font-size:12px; font-weight:600; cursor:pointer;">Hide shift bar</button>
</section>
<script>
(function(){
    var KEY = 'rf_hide_shift_strip';
    var btn = document.getElementById('rf-toggle-shift-strip');
    function apply(){
        var strip = document.querySelector('.st-strip');
        var hidden = localStorage.getItem(KEY) === '1';
        if (strip) strip.style.display = hidden ? 'none' : '';
        if (btn) btn.textContent = hidden ? 'Show shift bar' : 'Hide shift bar';
    }
    if (btn) btn.addEventListener('click', function(){
        localStorage.setItem(KEY, localStorage.getItem(KEY) === '1' ? '0' : '1');
        apply();
    });
    apply(); // strip is rendered by the layout above this point, so it exists now
})();
</script>

@if(!empty($tz_debug))
<section class="content">
    <div style="background:#FFF8E1; border:1px solid #E6D58A; border-radius:8px; padding:12px 14px; font-family:ui-monospace,Menlo,monospace; font-size:11px; color:#5A5045; line-height:1.5;">
        <div style="font-weight:700; font-size:12px; color:#1F1B16; margin-bottom:6px;">TZ diagnostic</div>
        <div>config(app.timezone) = <strong>{{ $tz_debug['app_tz'] }}</strong> · PHP default = <strong>{{ $tz_debug['php_default_tz'] }}</strong></div>
        <div>now (LA) = <strong>{{ $tz_debug['now_la'] }}</strong> · now (app TZ) = <strong>{{ $tz_debug['now_in_app_tz'] }}</strong></div>
        <div>Today filter (in app TZ): <strong>{{ $tz_debug['today_filter_start'] }}</strong> → <strong>{{ $tz_debug['today_filter_end'] }}</strong></div>
        <div>Rows matching today filter: <strong>{{ $tz_debug['today_bucket_count'] }}</strong></div>
        <div style="margin-top:8px; font-weight:700; color:#1F1B16;">Most recent 8 clover_payments rows (regardless of date):</div>
        @foreach($tz_debug['samples'] as $i => $s)
            <div style="margin-top:4px; padding-left:6px; border-left:2px solid #E6D58A;">
                <div>#{{ $i + 1 }} paid_at = <strong>{{ $s['paid_at_raw'] }}</strong> · paid_on = <strong>{{ $s['paid_on_raw'] }}</strong> · loc={{ $s['loc_id'] ?? '(null)' }} · $${{ $s['amount'] }}</div>
                <div style="padding-left:14px;">createdTime (Clover, UTC unix-ms) = {{ $s['createdMs'] ?: '-' }} → {{ $s['createdUtc'] ?: '-' }} → {{ $s['createdLa'] ?: '-' }}</div>
                <div style="padding-left:14px;">parse(paid_at, appTz) → LA = <strong>{{ $s['parsedAsAppTz'] }}</strong></div>
            </div>
        @endforeach
    </div>
</section>
@endif

<section class="content">
    @php
        $byStore = $today_by_store ?? [];
        $totErp = 0; $totErpCount = 0; $totClover = 0; $totCloverCount = 0;
        $totWhatnot = 0; $totWhatnotCount = 0;
        foreach ($byStore as $s) {
            $totErp           += $s['erp_net'];
            $totErpCount      += $s['erp_count'] ?? 0;
            $totClover        += $s['clover'];
            $totCloverCount   += $s['clover_count'] ?? 0;
            $totWhatnot       += $s['whatnot_net'] ?? 0;
            $totWhatnotCount  += $s['whatnot_count'] ?? 0;
        }
        $totDiff = round($totClover - $totErp, 2);
        $totMatched = abs($totDiff) < 0.01;
        $totPct = $totClover > 0 ? abs($totDiff) / $totClover : 0;
        $todayLabel = \Carbon\Carbon::now('America/Los_Angeles')->format('l, M j');
    @endphp
    {{-- Sarah 2026-05-13: shout when a cashier left the register open.
         Triggered when a shift was carried overnight or when a second
         cashier opened on top at the same store. Informational only -
         no "close their register" button (typing someone else's closing
         count is a theft risk). The cashier closes their own shift; if
         they can't, the system auto-closes at 12h; admin's escape hatch
         is /admin/force-close-registers (snapshot + undo). --}}
    @if(!empty($stale_open_registers))
        <div style="background:#FDECCB; border:2px solid #E0A93A; border-radius:10px; padding:14px 18px; margin-bottom:14px;">
            <div style="font-size:12px; font-weight:800; letter-spacing:.12em; text-transform:uppercase; color:#7A4E0A; margin-bottom:8px;">
                ⚠ Register left open
            </div>
            @foreach($stale_open_registers as $r)
                <div style="margin-top:6px; font-size:14px; color:#3A2E0F; line-height:1.5;">
                    <strong>{{ $r['cashier'] }}</strong>
                    @if($r['reason'] === 'auto_closed')
                        opened at <strong>{{ $r['location'] }}</strong>
                        on {{ $r['opened_at'] }} - system auto-closed at {{ $r['closed_at'] }}
                        because the shift went past 12h with no manual close.
                        <span style="display:inline-block; margin-left:6px; padding:2px 8px; background:#F2C9C9; color:#6B1F1F; border-radius:6px; font-size:11px; font-weight:700;">
                            Count not recorded
                        </span>
                    @else
                        opened the register at <strong>{{ $r['location'] }}</strong>
                        on {{ $r['opened_at'] }} and never closed it
                        @if($r['reason'] === 'opened_on_top')
                            - another cashier opened on top, so this shift's closing cash + safe drop weren't recorded.
                        @else
                            - the shift was carried overnight.
                        @endif
                        @if(!empty($r['auto_close_at']))
                            <span style="display:inline-block; margin-left:6px; padding:2px 8px; background:#FBE3A6; color:#5C3F08; border-radius:6px; font-size:11px; font-weight:700;">
                                Auto-closes {{ $r['auto_close_at'] }}
                            </span>
                        @endif
                    @endif
                </div>
            @endforeach
            <div style="margin-top:10px; font-size:12px; color:#6B5418;">
                Have the cashier close their own shift. If they can't, the system auto-closes at 12h.
            </div>
        </div>
    @endif

    {{-- Sync-status flash banner. After a manual "Sync Clover Now" the
         user sees confirmation here. Auto-fades after 8s via the inline JS. --}}
    @if(session('status') || session('error'))
        <div id="rf-sync-flash" style="display:flex; align-items:center; gap:10px; padding:10px 16px; margin-bottom:10px; border-radius:8px; font-size:13px; font-weight:600; background:{{ session('error') ? '#FDF1F1' : '#E8F3EA' }}; color:{{ session('error') ? '#8B2C2C' : '#1F5A2E' }}; border:1px solid {{ session('error') ? '#E6B5B5' : '#B5DCB8' }};">
            <span>{{ session('error') ?: session('status') }}</span>
        </div>
        <script>setTimeout(function(){var el=document.getElementById('rf-sync-flash');if(el)el.style.display='none';},8000);</script>
    @endif

    {{-- Daily reconciliation guide - for whoever is reconciling the feed
         (Fatteen / admins). Gated to the same audience as the per-cashier
         reconciliation below: it names theft signals, so cashiers working
         the feed must not see it. Collapsible so it stays out of the way
         once known. Goal: every sale in BOTH ERP (inventory) and Clover (money). --}}
    @if($can_see_reconciliation ?? false)
    <details style="margin-bottom:14px; background:#FFF7E0; border:2px solid #C99A2A; border-radius:10px; box-shadow:0 1px 4px rgba(201,154,42,.18);">
        <summary style="cursor:pointer; padding:15px 18px; list-style:none; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
            <span style="background:#C99A2A; color:#fff; font-size:11px; font-weight:800; letter-spacing:.06em; text-transform:uppercase; padding:3px 9px; border-radius:5px;">Start here</span>
            <span style="font-size:17px; font-weight:800; color:#1F1B16;">How to reconcile the feed</span>
            <span style="font-size:13px; font-weight:600; color:#8A6A12; margin-left:auto;">Click to open the daily steps ▾</span>
        </summary>
        <div style="padding:8px 18px 18px 18px; font-size:14px; color:#3A3128; line-height:1.5;">
            @php
                // Compact number badge used down the left of each step.
                $rfBadge = 'flex:0 0 auto; width:24px; height:24px; border-radius:50%; background:#C99A2A; color:#fff; font-weight:800; font-size:13px; display:inline-flex; align-items:center; justify-content:center; margin-top:1px;';
                $rfDo    = 'color:#1F5A2E; font-weight:800;';
            @endphp

            {{-- Goal + cadence: two short cards, side by side --}}
            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:16px;">
                <div style="flex:1 1 240px; padding:10px 12px; background:#fff; border:1px solid #E8DCB8; border-radius:8px;">
                    <span style="font-weight:800; color:#1F1B16;">The goal</span><br>
                    Every sale should be in <strong>both</strong> ERP (inventory) <strong>and</strong> Clover (the money). Your job: find any sale that made it into only one, and get it into both.
                </div>
                <div style="flex:1 1 240px; padding:10px 12px; background:#fff; border:1px solid #E8DCB8; border-radius:8px;">
                    <span style="font-weight:800; color:#1F1B16;">When</span><br>
                    Every couple of hours. <strong>Under 15¢ off = fine</strong> (rounding / bag fees - it won't flag).
                </div>
            </div>

            {{-- Step 1: the filter --}}
            <div style="display:flex; gap:12px; margin-bottom:14px; align-items:flex-start;">
                <span style="{{ $rfBadge }}">1</span>
                <div>
                    <div style="font-weight:800; color:#1F1B16;">Set the filter to “Any discrepancy”</div>
                    <div style="color:#5A5045;">Clean sales disappear - only rows that need attention stay. Fix each one:</div>
                </div>
            </div>

            {{-- Steps 2–4: the three fixes --}}
            <div style="display:flex; gap:12px; margin-bottom:12px; align-items:flex-start;">
                <span style="{{ $rfBadge }}">2</span>
                <div>
                    <div style="font-weight:800; color:#1F1B16;">In ERP, not in Clover - and it was a cash sale</div>
                    <div style="color:#5A5045;">Cashier rang the cash in ERP but not on Clover.</div>
                    <div><span style="{{ $rfDo }}">Do:</span> remind them every cash sale must be rung on Clover too.</div>
                </div>
            </div>
            <div style="display:flex; gap:12px; margin-bottom:12px; align-items:flex-start;">
                <span style="{{ $rfBadge }}">3</span>
                <div>
                    <div style="font-weight:800; color:#1F1B16;">In ERP, not in Clover - card sale</div>
                    <div style="color:#5A5045;">It was a card, so it should have hit the terminal.</div>
                    <div><span style="{{ $rfDo }}">Do:</span> ask the cashier what happened - did the card run? Find where the money is.</div>
                </div>
            </div>
            <div style="display:flex; gap:12px; margin-bottom:12px; align-items:flex-start;">
                <span style="{{ $rfBadge }}">4</span>
                <div>
                    <div style="font-weight:800; color:#1F1B16;">In Clover, not in ERP <span style="font-weight:600; color:#7B3FA0;">(purple cards)</span></div>
                    <div style="color:#5A5045;">Money collected, but inventory wasn’t touched.</div>
                    <div><span style="{{ $rfDo }}">Do:</span> ask what items sold, then ring the sale in ERP so inventory updates.</div>
                </div>
            </div>

            {{-- Step 5: the drawer / theft check --}}
            <div style="display:flex; gap:12px; margin-bottom:12px; align-items:flex-start;">
                <span style="{{ $rfBadge }}; background:#B91C1C;">5</span>
                <div>
                    <div style="font-weight:800; color:#1F1B16;">Cash drawer - opening must match yesterday’s close</div>
                    <div style="color:#5A5045;">Check each register below: today’s <strong>opening cash</strong> = what it <strong>closed with yesterday</strong>.</div>
                    <div><span style="color:#B91C1C; font-weight:800;">If it doesn’t match, cash went missing overnight - this is how we catch theft.</span> Flag it.</div>
                </div>
            </div>

            {{-- Legend for the per-cashier rows --}}
            <div style="margin-top:14px; padding:10px 12px; background:#F3ECD9; border-radius:8px; color:#5A5045;">
                <div style="font-weight:800; color:#1F1B16; margin-bottom:4px;">Reading the rows below</div>
                <strong>ERP</strong> = rang up · <strong>Clover</strong> = actually swiped - they should match.<br>
                <strong>Diff / Over-swipe</strong> = Clover took more than was rung (the theft tell).<br>
                <strong>Drawer</strong> = opening + cash − buys vs. what was counted at close.<br>
                <strong>⚑ flags</strong> call out anything weird - over-swipes, drawer shorts, or missing Clover.
            </div>

            {{-- Tender fix + done --}}
            <div style="margin-top:12px; padding-top:10px; border-top:1px solid #E8DCB8; color:#5A5045;">
                <strong>Wrong tender?</strong> (card rang as cash, or vice-versa) - open <strong>“Fix sale (date / method)”</strong> under the sale and set it right. Only <strong>Sarah, Jon, or Fatteen</strong> can change it; it’s undoable.
            </div>
            <div style="margin-top:10px; color:#2E6F40; font-weight:700;">
                ✓ Done when nothing’s left under the filter except sub-dollar cent differences.
            </div>
        </div>
    </details>
    @endif

    {{-- Date navigation: prev / today / next day + Sync Now button in day
         mode, or prev / this-month / next month in month mode. Always
         visible so the user can step back through periods even when the
         current period's banner is empty (no activity yet). --}}
    <div style="display:flex; align-items:center; gap:12px; margin-bottom:12px;">
        @if($is_month_mode)
            <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['month' => $prev_month, 'location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
               style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#FFFFFF; border:1px solid #DFD2B3; border-radius:8px; color:#1F1B16; font-weight:600; font-size:13px; text-decoration:none;">
                ← Previous month
            </a>
            <div style="flex:1; text-align:center;">
                <div style="font-size:18px; font-weight:700; color:#1F1B16;">{{ $month_label }}</div>
                <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">
                    <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                       style="color:#8B6A1A; text-decoration:underline;">Switch to daily view</a>
                </div>
            </div>
            @if($allow_next_month)
                <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['month' => $next_month, 'location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                   style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#FFFFFF; border:1px solid #DFD2B3; border-radius:8px; color:#1F1B16; font-weight:600; font-size:13px; text-decoration:none;">
                    Next month →
                </a>
            @else
                <span style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#F7F1E3; border:1px solid #ECE3CF; border-radius:8px; color:#BFB096; font-weight:600; font-size:13px; cursor:not-allowed;" title="Already on the current month">
                    Next month →
                </span>
            @endif
        @else
            <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['date' => $prev_date, 'location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
               style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#FFFFFF; border:1px solid #DFD2B3; border-radius:8px; color:#1F1B16; font-weight:600; font-size:13px; text-decoration:none;">
                ← Previous day
            </a>
            @if($is_today)
                <form method="POST" action="{{ action('SellPosController@cloverSyncNow') }}" style="margin:0;">
                    @csrf
                    <button type="submit" title="Pull the latest Clover charges into our DB right now (the cron runs every 5 min during business hours, but click this if you just rang something and want to see it immediately)"
                            style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#1F1B16; color:#fff; border:none; border-radius:8px; font-weight:700; font-size:13px; cursor:pointer;">
                        ↻ Sync Clover Now
                    </button>
                </form>
            @endif
            <div style="flex:1; text-align:center;">
                <div style="font-size:18px; font-weight:700; color:#1F1B16;">{{ $day_label }}</div>
                @if($is_today)
                    <div style="font-size:11px; color:#2E6F40; font-weight:700; letter-spacing:.06em; text-transform:uppercase; margin-top:2px;">● Live · auto-refresh 30s</div>
                @else
                    <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">
                        <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                           style="color:#8B6A1A; text-decoration:underline;">Jump to today</a>
                    </div>
                @endif
                <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">
                    <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['month' => \Carbon\Carbon::parse($dateStr)->format('Y-m'), 'location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                       style="color:#8B6A1A; text-decoration:underline;">View this month</a>
                </div>
            </div>
            @if($allow_next)
                <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['date' => $next_date, 'location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                   style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#FFFFFF; border:1px solid #DFD2B3; border-radius:8px; color:#1F1B16; font-weight:600; font-size:13px; text-decoration:none;">
                    Next day →
                </a>
            @else
                <span style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; background:#F7F1E3; border:1px solid #ECE3CF; border-radius:8px; color:#BFB096; font-weight:600; font-size:13px; cursor:not-allowed;" title="Already on the most recent day">
                    Next day →
                </span>
            @endif
        @endif
    </div>

    @if(!empty($byStore))
        @php
            // Sarah 2026-05-12: pre-compute per-store status tiers so the
            // banner can shout when any store is off. Tiers:
            //   matched   $0.00 exact - green ✓
            //   rounding  $0.01-$0.99 - yellow ◐ (tax/fee dust, low concern)
            //   off       ≥$1.00      - RED ⚠ (real keying error, fix it)
            // Threshold aligns with Sarah's 429d301 "≥\$1 = keying error" rule.
            //
            // Grace period: Clover charges in the last 10 min that have no
            // ERP ring yet (pending) are subtracted from the diff before
            // tier classification - cashiers often run the card a beat
            // before they ring the sale. The raw Diff column still shows
            // the un-adjusted number so Sarah sees the live state.
            $storeStatus = [];
            $offStores = [];
            $roundingStores = [];
            $pendingStores = [];
            foreach ($byStore as $sk => $sv) {
                // Headline Diff uses the per-store "true diff" from
                // dayByStoreTotals - auto-picks gross-vs-gross (Pico) or
                // Clover-net-vs-ERP (HW) so tax-accounting differences
                // don't fire false "STORE OFF" alarms. Falls back to the
                // raw gross diff if the helper hasn't populated 'diff'.
                $rawDiff = isset($sv['diff'])
                    ? (float) $sv['diff']
                    : round($sv['clover'] - $sv['erp_net'], 2);
                $pendAmt = (float) ($pending_amount_by_store[$sk] ?? 0);
                $pendCnt = (int) ($pending_count_by_store[$sk] ?? 0);
                $adjDiff = round($rawDiff - $pendAmt, 2);
                if ($pendCnt > 0) {
                    $pendingStores[] = ['name' => $sv['name'], 'amount' => $pendAmt, 'count' => $pendCnt];
                }
                if (abs($adjDiff) < 0.01) {
                    $tier = 'matched';
                } elseif (abs($adjDiff) < 1.00) {
                    $tier = 'rounding';
                    $roundingStores[] = $sv['name'];
                } else {
                    $tier = 'off';
                    $offStores[] = ['name' => $sv['name'], 'diff' => $adjDiff];
                }
                $storeStatus[$sk] = [
                    'tier'     => $tier,
                    'diff'     => $rawDiff,
                    'adj_diff' => $adjDiff,
                    'pending'  => $pendAmt,
                    'pending_n'=> $pendCnt,
                ];
            }
            $anyOff = !empty($offStores);
            $anyPending = !empty($pendingStores);
        @endphp

        <div style="background:#FFFFFF; border:1px solid {{ $anyOff ? '#D94B4B' : '#ECE3CF' }}; border-width:{{ $anyOff ? '2px' : '1px' }}; border-radius:12px; padding:0; margin-bottom:16px; box-shadow:0 1px 3px rgba(31,27,22,.08); overflow:hidden;">

            {{-- ALARM STRIP - only shown when ≥$1 discrepancy exists. Sized
                 big and red so Sarah can't miss it. Lists which stores are
                 off and by how much before she reads any other number. Diff
                 used here is *after* subtracting pending Clover so the
                 10-min grace doesn't trip false red alarms. --}}
            @if($anyOff)
                <div style="background:#D94B4B; color:#FFFFFF; padding:10px 20px; font-size:14px; font-weight:700; letter-spacing:.02em; display:flex; gap:14px; align-items:center; flex-wrap:wrap;">
                    <span style="font-size:18px;">⚠</span>
                    <span style="text-transform:uppercase; letter-spacing:.08em;">{{ count($offStores) }} store{{ count($offStores) === 1 ? '' : 's' }} off{{ $is_today ? ' today' : '' }}</span>
                    <span style="opacity:.85; font-weight:600;">·</span>
                    @foreach($offStores as $os)
                        <span style="font-variant-numeric:tabular-nums;">{{ $os['name'] }} {{ $os['diff'] > 0 ? '+' : '' }}${{ number_format($os['diff'], 2) }}</span>
                        @if(!$loop->last)<span style="opacity:.85;">·</span>@endif
                    @endforeach
                </div>
            @elseif(!empty($roundingStores) || $totErp > 0 || $totClover > 0)
                <div style="background:#E8F3EA; color:#1F5A2E; padding:8px 20px; font-size:13px; font-weight:700; letter-spacing:.02em; display:flex; gap:10px; align-items:center;">
                    <span style="font-size:16px;">✓</span>
                    <span style="text-transform:uppercase; letter-spacing:.06em;">All stores reconciled{{ empty($roundingStores) ? '' : ' (minor rounding only)' }}</span>
                </div>
            @endif

            {{-- PENDING strip - shown whenever there's a Clover charge in the
                 last 10 min with no ERP ring yet. Lives below any alarm/✓
                 strip so it's always visible. Yellow ⏱ to signal "soft hold,
                 not a problem yet". --}}
            @if($anyPending)
                <div style="background:#FDF2D7; color:#7A5A12; padding:8px 20px; font-size:13px; font-weight:700; letter-spacing:.02em; display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <span style="font-size:16px;">⏱</span>
                    <span style="text-transform:uppercase; letter-spacing:.06em;">Pending - give it a minute:</span>
                    @foreach($pendingStores as $ps)
                        <span style="font-variant-numeric:tabular-nums;">{{ $ps['name'] }} ${{ number_format($ps['amount'], 2) }} ({{ $ps['count'] }})</span>
                        @if(!$loop->last)<span style="opacity:.7;">·</span>@endif
                    @endforeach
                    <span style="opacity:.7; font-weight:600;">- last-10-min Clover, alarm held off</span>
                </div>
            @endif

            <div style="padding:18px 24px;">
                {{-- Per-store rows. Tinted + left-bordered by reconcile
                     status so discrepancies pop at a glance. --}}
                <div>
                    @foreach($byStore as $sk => $s)
                        @php
                            $stat = $storeStatus[$sk];
                            $sDiff = $stat['diff'];
                            $sTier = $stat['tier'];
                            $sPct = $s['clover'] > 0 ? abs($sDiff) / $s['clover'] : 0;
                            $sWhatnot = (float) ($s['whatnot_net'] ?? 0);
                            $sWhatnotCount = (int) ($s['whatnot_count'] ?? 0);
                            // Visual treatment per tier.
                            $accent  = $sTier === 'off' ? '#D94B4B' : ($sTier === 'rounding' ? '#C99A2A' : '#2E6F40');
                            $rowBg   = $sTier === 'off' ? '#FDF1F1' : ($sTier === 'rounding' ? '#FDF9EC' : 'transparent');
                            $badgeBg = $sTier === 'off' ? '#D94B4B' : ($sTier === 'rounding' ? '#C99A2A' : '#2E6F40');
                            $badgeIcon = $sTier === 'off' ? '⚠' : ($sTier === 'rounding' ? '◐' : '✓');
                            $badgeText = $sTier === 'off'
                                ? 'OFF BY ' . ($sDiff > 0 ? '+' : '') . '$' . number_format($sDiff, 2)
                                : ($sTier === 'rounding' ? 'ROUNDING' : 'MATCHED');
                        @endphp
                        <div style="display:flex; gap:24px; align-items:center; flex-wrap:wrap; padding:14px 14px 14px 16px; margin:0 -8px 6px -8px; border-left:5px solid {{ $accent }}; background:{{ $rowBg }}; border-radius:6px;">
                            <div style="min-width:160px;">
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    <span style="font-size:14px; font-weight:700; color:#1F1B16; text-transform:uppercase; letter-spacing:.06em;">{{ $s['name'] }}</span>
                                </div>
                                <div style="margin-top:4px;">
                                    <span style="display:inline-block; background:{{ $badgeBg }}; color:#FFFFFF; font-size:11px; font-weight:700; letter-spacing:.04em; padding:3px 8px; border-radius:4px; font-variant-numeric:tabular-nums;">{{ $badgeIcon }} {{ $badgeText }}</span>
                                </div>
                            </div>
                            <div style="flex:1; min-width:140px;">
                                <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">ERP Sales</div>
                                <div style="font-size:26px; font-weight:700; color:#1F1B16; font-variant-numeric: tabular-nums;">${{ number_format($s['erp_net'], 2) }}</div>
                                <div style="font-size:11px; color:#8A7C6A;">{{ $s['erp_count'] ?? 0 }} sale{{ ($s['erp_count'] ?? 0) === 1 ? '' : 's' }}</div>
                            </div>
                            @php
                                // When the per-store Diff is on pre-tax
                                // basis (HW pattern), show Clover net-of-tax
                                // here too so the math reconciles by eye:
                                // ERP Sales − Clover Sales = Diff. Gross
                                // total stays visible as a small footnote.
                                $cloverDisplayBasis = $s['diff_basis'] ?? 'gross';
                                $cloverDisplay = $cloverDisplayBasis === 'pre-tax'
                                    ? ($s['clover'] - (float) ($s['clover_tax'] ?? 0))
                                    : $s['clover'];
                            @endphp
                            <div style="flex:1; min-width:140px;">
                                <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">Clover Sales</div>
                                <div style="font-size:26px; font-weight:700; color:#1F1B16; font-variant-numeric: tabular-nums;">${{ number_format($cloverDisplay, 2) }}</div>
                                <div style="font-size:11px; color:#8A7C6A;">{{ $s['clover_count'] ?? 0 }} charge{{ ($s['clover_count'] ?? 0) === 1 ? '' : 's' }}</div>
                                @if($cloverDisplayBasis === 'pre-tax')
                                    <div style="font-size:10px; color:#8A7C6A; margin-top:2px;" title="Clover charged ${{ number_format($s['clover'], 2) }} gross to customers; ${{ number_format((float)($s['clover_tax'] ?? 0), 2) }} of that is sales tax the terminal added on top. Shown here net of tax so it lines up with ERP final_total.">
                                        gross ${{ number_format($s['clover'], 2) }} − ${{ number_format((float)($s['clover_tax'] ?? 0), 2) }} tax
                                    </div>
                                @endif
                            </div>
                            <div style="flex:1; min-width:140px;">
                                <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">Diff</div>
                                @if($sTier === 'matched')
                                    <div style="font-size:26px; font-weight:700; color:#2E6F40; font-variant-numeric: tabular-nums;">$0.00</div>
                                    <div style="font-size:11px; color:#2E6F40; font-weight:600;">✓ Matched</div>
                                @else
                                    <div style="font-size:26px; font-weight:800; color:{{ $accent }}; font-variant-numeric: tabular-nums;">{{ $sDiff > 0 ? '+' : '' }}${{ number_format($sDiff, 2) }}</div>
                                    <div style="font-size:11px; color:{{ $accent }}; font-weight:700;">{{ $sDiff > 0 ? 'Clover ahead' : 'ERP ahead' }} · {{ number_format($sPct * 100, 1) }}%</div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                {{-- Sarah 2026-05-12: dedicated Whatnot row(s). Same big-number
                     layout as ERP/Clover rows but only the ERP column -
                     Whatnot doesn't hit Clover, so no Diff to compute. One
                     row per store with Whatnot activity that day. Purple
                     accent so it reads as a separate channel from the main
                     ERP-vs-Clover reconciliation. --}}
                @php
                    $whatnotStores = [];
                    foreach ($byStore as $sk => $sv) {
                        if ((int) ($sv['whatnot_count'] ?? 0) > 0) {
                            $whatnotStores[$sk] = $sv;
                        }
                    }
                @endphp
                @if(!empty($whatnotStores))
                    <div style="margin-top:10px; padding-top:10px; border-top:1px dashed #ECE3CF;">
                        @foreach($whatnotStores as $sk => $s)
                            <div style="display:flex; gap:24px; align-items:center; flex-wrap:wrap; padding:14px 14px 14px 16px; margin:0 -8px 6px -8px; border-left:5px solid #7B3FA0; background:#FAF4FF; border-radius:6px;">
                                <div style="min-width:160px;">
                                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                        <span style="font-size:14px; font-weight:700; color:#1F1B16; text-transform:uppercase; letter-spacing:.06em;">Whatnot · {{ $s['name'] }}</span>
                                    </div>
                                    <div style="margin-top:4px;">
                                        <span style="display:inline-block; background:#7B3FA0; color:#FFFFFF; font-size:11px; font-weight:700; letter-spacing:.04em; padding:3px 8px; border-radius:4px;">📺 LIVESTREAM</span>
                                    </div>
                                </div>
                                <div style="flex:1; min-width:140px;">
                                    <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">ERP Sales</div>
                                    <div style="font-size:26px; font-weight:700; color:#1F1B16; font-variant-numeric: tabular-nums;">${{ number_format($s['whatnot_net'] ?? 0, 2) }}</div>
                                    <div style="font-size:11px; color:#8A7C6A;">{{ (int) ($s['whatnot_count'] ?? 0) }} sale{{ ((int) ($s['whatnot_count'] ?? 0)) === 1 ? '' : 's' }}</div>
                                </div>
                                <div style="flex:1; min-width:140px;">
                                    <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">Clover Sales</div>
                                    <div style="font-size:20px; font-weight:600; color:#BFB096; font-variant-numeric: tabular-nums;">-</div>
                                    <div style="font-size:11px; color:#8A7C6A; font-style:italic;">paid through Whatnot</div>
                                </div>
                                <div style="flex:1; min-width:140px;">
                                    <div style="font-size:11px; color:#5A5045; font-weight:600; text-transform:uppercase; letter-spacing:.06em;">Diff</div>
                                    <div style="font-size:20px; font-weight:600; color:#BFB096; font-variant-numeric: tabular-nums;">N/A</div>
                                    <div style="font-size:11px; color:#8A7C6A; font-style:italic;">inventory-only channel</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if(count($byStore) > 1)
                    @php $allStoresAccent = abs($totDiff) >= 1.00 ? '#D94B4B' : (abs($totDiff) >= 0.01 ? '#C99A2A' : '#2E6F40'); @endphp
                    <div style="margin-top:8px; padding:10px 14px; border-top:2px solid #ECE3CF; display:flex; gap:24px; align-items:baseline; flex-wrap:wrap; font-size:12px; color:#5A5045; background:#FAF6EE; border-radius:6px;">
                        <div style="min-width:160px; font-weight:700; color:#1F1B16; text-transform:uppercase; letter-spacing:.06em; font-size:12px;">All stores</div>
                        <div style="flex:1; min-width:140px; font-variant-numeric:tabular-nums;">ERP <strong style="color:#1F1B16;">${{ number_format($totErp, 2) }}</strong> · {{ $totErpCount }}</div>
                        <div style="flex:1; min-width:140px; font-variant-numeric:tabular-nums;">Clover <strong style="color:#1F1B16;">${{ number_format($totClover, 2) }}</strong> · {{ $totCloverCount }}</div>
                        <div style="flex:1; min-width:140px; font-variant-numeric:tabular-nums; font-weight:800; color:{{ $allStoresAccent }}; font-size:14px;">
                            Diff {{ $totMatched ? '$0.00 ✓' : (($totDiff > 0 ? '+' : '') . '$' . number_format($totDiff, 2)) }}
                        </div>
                    </div>
                @endif


            @php $anyCharges = false; foreach ($byStore as $_s) { if (!empty($_s['clover_charges'])) { $anyCharges = true; break; } } @endphp
            @if($anyCharges)
                <details style="margin-top:12px;">
                    <summary style="cursor:pointer; font-size:12px; color:#8A7C6A; list-style:none;">▸ Show every Clover charge today ({{ $totCloverCount }})</summary>
                    <div style="margin-top:10px;">
                        @foreach($byStore as $s)
                            @if(!empty($s['clover_charges']))
                                <div style="margin-top:8px; border-top:1px dashed #ECE3CF; padding-top:8px;">
                                    <div style="font-weight:600; color:#1F1B16; margin-bottom:4px; font-size:12px;">
                                        {{ $s['name'] }} · {{ count($s['clover_charges']) }} charge{{ count($s['clover_charges']) === 1 ? '' : 's' }}
                                        <span style="color:#8A7C6A; font-weight:400;">(gross ${{ number_format(array_sum(array_column($s['clover_charges'], 'amount')), 2) }})</span>
                                    </div>
                                    <table style="width:100%; font-size:11px; font-variant-numeric:tabular-nums; border-collapse:collapse;">
                                        <thead>
                                            <tr style="color:#8A7C6A; text-align:left;">
                                                <th style="padding:2px 6px; font-weight:500;">Time</th>
                                                <th style="padding:2px 6px; font-weight:500; text-align:right;">Gross</th>
                                                <th style="padding:2px 6px; font-weight:500; text-align:right;">Net</th>
                                                <th style="padding:2px 6px; font-weight:500;">Clover employee</th>
                                                <th style="padding:2px 6px; font-weight:500;">Card</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($s['clover_charges'] as $c)
                                                <tr>
                                                    <td style="padding:2px 6px; color:#5A5045;">{{ \Carbon\Carbon::parse($c['paid_at'])->format('g:i a') }}</td>
                                                    <td style="padding:2px 6px; text-align:right;">${{ number_format($c['amount'], 2) }}</td>
                                                    <td style="padding:2px 6px; text-align:right; color:#5A5045;">${{ number_format($c['net'], 2) }}</td>
                                                    <td style="padding:2px 6px; color:#5A5045;">{{ $c['employee'] ?: '-' }}</td>
                                                    <td style="padding:2px 6px; color:#5A5045;">{{ $c['card'] ?: '-' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </details>
            @endif
            </div>{{-- /inner padding wrapper --}}
        </div>
    @endif
</section>

{{-- Per-cashier daily reconciliation (Sarah 2026-05-13: moved from
     /reports/clover-eod-reconciliation onto this page so the daily-cash
     flow lives in one place). Skipped in month-mode and when the
     controller couldn't compute the breakdown (empty array). --}}
@if(!empty($employee_breakdown_by_day))
<section class="content">
    <div class="rf-wrap">
        <div style="margin-bottom:10px;">
            <h3 style="margin:0; font-size:18px; font-weight:700; color:#1F1B16;">Per-cashier reconciliation</h3>
        </div>
        @include('report._eod_per_cashier_cards')
    </div>
</section>
@endif

<section class="content">
    <div class="rf-wrap">
        <form method="GET" action="{{ action('SellPosController@recentSalesFeed') }}" class="rf-filters">
            {{-- Persist the chosen date / month through filter changes so
                 picking a different employee doesn't bounce back to today,
                 and the Export CSV button scopes to the month when in
                 monthly view (was dropping back to single-day export). --}}
            @if($is_month_mode && !empty($monthStr))
                <input type="hidden" name="month" value="{{ $monthStr }}">
            @else
                <input type="hidden" name="date" value="{{ $dateStr }}">
            @endif
            <div style="min-width: 180px;">
                <label for="rf-location">Store</label>
                <select name="location_id" id="rf-location" class="form-control" onchange="this.form.submit()">
                    <option value="">All stores</option>
                    @foreach($business_locations as $id => $name)
                        <option value="{{ $id }}" {{ (string)$location_id === (string)$id ? 'selected' : '' }}>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div style="min-width: 200px;">
                <label for="rf-employee">Employee</label>
                <select name="created_by" id="rf-employee" class="form-control" onchange="this.form.submit()">
                    <option value="">All employees</option>
                    @foreach($employees as $id => $name)
                        <option value="{{ $id }}" {{ (string)$created_by === (string)$id ? 'selected' : '' }}>{{ trim($name) }}</option>
                    @endforeach
                </select>
            </div>
            {{-- Sarah 2026-05-12: limit dropdown removed in day-mode rework
                 (the page now shows the full day). Field kept hidden so
                 deep links carrying ?limit=N still parse. --}}
            <input type="hidden" name="limit" value="{{ $limit }}">
            <div style="min-width: 220px; flex: 1 1 240px;">
                <label for="rf-search">Search</label>
                <input type="text" id="rf-search" class="form-control" autocomplete="off"
                       placeholder="Invoice, customer, cashier, item…"
                       onkeydown="if(event.key === 'Enter'){ event.preventDefault(); }">
            </div>
            <div style="min-width: 220px;">
                <label for="rf-discrepancy">Clover sync</label>
                <select name="discrepancy" id="rf-discrepancy" class="form-control" onchange="this.form.submit()">
                    <option value=""           {{ $discrepancy === ''           ? 'selected' : '' }}>All sales + Clover orphans</option>
                    <option value="any"        {{ $discrepancy === 'any'        ? 'selected' : '' }}>Any discrepancy</option>
                    <option value="mismatch"   {{ $discrepancy === 'mismatch'   ? 'selected' : '' }}>Mismatches only (ERP ≠ Clover)</option>
                    <option value="no_clover"  {{ $discrepancy === 'no_clover'  ? 'selected' : '' }}>ERP only (no Clover match)</option>
                    <option value="no_erp"     {{ $discrepancy === 'no_erp'     ? 'selected' : '' }}>Clover only (no ERP match)</option>
                </select>
            </div>
            @php
                $cloverShown = $show_clover_only ? $unclaimed_clover_payments->count() : 0;
                $rowsShown = $sales->count() + $cloverShown;
            @endphp
            <div class="rf-count">
                <span id="rf-count-base">{{ $rowsShown }} row{{ $rowsShown === 1 ? '' : 's' }}@if($cloverShown > 0) <span style="color:#8B6A1A;">({{ $cloverShown }} Clover-only)</span>@endif</span>
                <span id="rf-search-count" style="display:none;"></span>
            </div>
            <button type="submit" class="rf-export"
                    formaction="{{ action('SellPosController@recentSalesFeedExport') }}"
                    title="Download these sales as CSV (one row per item)">
                Export CSV
            </button>
        </form>

        {{-- Discrepancy summary across the scanned pool. Always shown so the user
             knows whether it's worth flipping the filter on, and whether to widen
             the date range / cashier filter. Reset link clears the filter. --}}
        @if($scanned_count > 0 || $no_erp_count > 0)
            @php
                $matched_count = max(0, $scanned_count - $mismatch_count - $no_clover_count);
                $isFiltered = $discrepancy !== '';
            @endphp
            <div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;
                        background:{{ $isFiltered ? '#FFF3E0' : '#F7F1E3' }};
                        border:1px solid {{ $isFiltered ? '#E6B98A' : '#DFD2B3' }};
                        border-radius:8px;padding:8px 14px;margin-bottom:14px;
                        font-size:12px;color:#5A5045;">
                <span><strong>{{ number_format($scanned_count) }}</strong> sale{{ $scanned_count === 1 ? '' : 's' }} on {{ $day_label }}:</span>
                <span><span style="color:#1F8B3F;font-weight:700;">{{ number_format($matched_count) }}</span> matched</span>
                <span><span style="color:#B0451A;font-weight:700;">{{ number_format($mismatch_count) }}</span> mismatch{{ $mismatch_count === 1 ? '' : 'es' }}</span>
                <span><span style="color:#8B6A1A;font-weight:700;">{{ number_format($no_clover_count) }}</span> ERP only (no Clover)</span>
                <span><span style="color:#7B3FA0;font-weight:700;">{{ number_format($no_erp_count) }}</span> Clover only (no ERP)</span>
                @if(!empty($orphan_by_loc) || ($orphan_null_loc ?? 0) > 0)
                    @php
                        $parts = [];
                        if (($orphan_null_loc ?? 0) > 0) {
                            $parts[] = '<span style="color:#8B2C2C;font-weight:700;">' . number_format($orphan_null_loc) . ' null-loc</span> <span style="color:#8A7C6A;">(historical sync, backfillable)</span>';
                        }
                        foreach (($orphan_by_loc ?? []) as $lid => $n) {
                            $name = $business_locations[$lid] ?? ('loc ' . $lid);
                            $parts[] = '<strong>' . number_format($n) . '</strong> at ' . e($name);
                        }
                    @endphp
                    <span style="width:100%;color:#5A5045;font-size:11px;padding-left:2px;">
                        ↳ orphan breakdown: {!! implode(' · ', $parts) !!}
                    </span>
                @endif
                @if($isFiltered)
                    <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['location_id' => $location_id, 'created_by' => $created_by, 'limit' => $limit])) }}"
                       style="margin-left:auto;color:#8B6A1A;text-decoration:underline;font-weight:600;">
                        Clear discrepancy filter
                    </a>
                @endif
            </div>
        @endif

        @if(!empty($clover_debug))
            <div style="background:#FFF8E1;border:1px solid #E6D58A;border-radius:8px;padding:12px 14px;margin-bottom:14px;font-family:ui-monospace,Menlo,monospace;font-size:11px;color:#5A5045;line-height:1.5;">
                <div style="font-weight:700;font-size:12px;color:#1F1B16;margin-bottom:6px;">Clover match diagnostics</div>
                <div>Visible sales: <strong>{{ $clover_debug['sale_count'] }}</strong> · Clover payments in window: <strong>{{ $clover_debug['clover_payment_count'] }}</strong> · Matched: <strong>{{ $clover_debug['matched_tx_count'] }}</strong></div>
                <div>Clover data spans: <strong>{{ $clover_debug['clover_window_min'] }}</strong> → <strong>{{ $clover_debug['clover_window_max'] }}</strong></div>
                <div style="margin-top:4px;color:#8A7C6A;">Match rule: same store + same dollar amount (±$0.01 tolerance for tax rounding). Closest-time-to-the-ERP-sale is the tiebreaker. Cashier tender is ignored.</div>
                @if(!empty($clover_debug['unclaimed_sales']))
                    <div style="margin-top:10px;font-weight:700;color:#1F1B16;">Unmatched sales (newest first), 3 closest Clover candidates from the same day:</div>
                    @foreach($clover_debug['unclaimed_sales'] as $u)
                        <div style="margin-top:6px;padding-left:4px;border-left:2px solid #E6D58A;">
                            <div><strong>ERP</strong> ${{ number_format($u['amount'], 2) }} · {{ $u['ts'] }} · #{{ $u['invoice_no'] }} · loc {{ $u['loc_id'] }}</div>
                            @if(empty($u['closest_clover']))
                                <div style="color:#B0451A;">→ no Clover payments at all on the same day (probably real cash)</div>
                            @else
                                @foreach($u['closest_clover'] as $c)
                                    <div style="padding-left:14px;color:{{ $c['why'] === 'WOULD MATCH' ? '#1F8B3F' : '#8A7C6A' }};">
                                        → ${{ number_format($c['amount'], 2) }} · {{ $c['paid_at'] }} · loc {{ $c['loc_id'] ?? '(none)' }} · {{ $c['card'] ?: '(no card)' }} · <em>{{ $c['why'] }}</em>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    @endforeach
                @endif
                @if(!empty($clover_debug['unclaimed_clover']))
                    <div style="margin-top:10px;font-weight:700;color:#1F1B16;">Unclaimed Clover payments (charges with no matching ERP sale, newest first, top 20):</div>
                    @foreach($clover_debug['unclaimed_clover'] as $c)
                        <div style="padding-left:4px;">• ${{ number_format($c['amount'], 2) }} · {{ $c['paid_at'] }} · loc {{ $c['loc_id'] ?? '(none)' }} · {{ $c['card'] ?: '(no card)' }}</div>
                    @endforeach
                @endif
            </div>
        @endif

        {{-- Month mode renders the totals banner + per-cashier breakdown
             only; per-transaction listings (2k+ rows) would blow the page's
             memory budget and aren't useful at monthly granularity anyway.
             Reviewers click "Switch to daily view" or a specific day in the
             per-cashier breakdown below to drill down. --}}
        @if($is_month_mode)
            <div style="background:#F7F1E3; border:1px solid #DFD2B3; border-radius:10px; padding:14px 16px; margin-bottom:14px; font-size:13px; color:#5A5045;">
                <strong style="color:#1F1B16;">Monthly summary view.</strong>
                Per-transaction listings are hidden so the page can render across {{ number_format($scanned_count) }}+ sales.
                For per-row ERP-vs-Clover detail, click a specific day in the per-cashier breakdown below, or
                <a href="{{ action('SellPosController@recentSalesFeed', array_filter(['location_id' => $location_id, 'created_by' => $created_by, 'discrepancy' => $discrepancy])) }}"
                   style="color:#8B6A1A; text-decoration:underline; font-weight:600;">switch to daily view</a>.
            </div>

            {{-- Sarah 2026-05-13: break the "Clover-only" count into the
                 buckets that aren't actually missed sales - Clover refunds
                 pair with ERP sell_returns (not sells, so the matcher
                 misses them); voided/failed Clover rows aren't real
                 charges; rows with no location_id can never match because
                 the matcher requires same-store. Only the "needs ERP
                 entry" count is a true cashier-miss signal. --}}
            @if($no_erp_count > 0)
                <div style="background:#FFFFFF; border:1px solid #DFD2B3; border-radius:10px; padding:14px 16px; margin-bottom:14px; font-size:13px; color:#5A5045;">
                    <div style="font-weight:700; color:#1F1B16; margin-bottom:8px;">Clover-only breakdown ({{ number_format($no_erp_count) }} total)</div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px;">
                        <div style="padding:10px 12px; background:#F7F1E3; border-radius:8px;">
                            <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">Unpaired Clover charges</div>
                            <div style="font-size:22px; font-weight:700; color:#B0451A; font-variant-numeric:tabular-nums;">{{ number_format(max(0, $orphan_real_count - $orphan_null_loc)) }}</div>
                            <div style="font-size:11px; color:#5A5045; margin-top:2px;">Includes real missed entries AND pairs the matcher couldn't reconcile (±$0.20 / ±12h thresholds). Compare to ERP-only count above - if both are non-zero, many are paired-but-not-matched.</div>
                        </div>
                        @if($orphan_refund_count > 0)
                            <div style="padding:10px 12px; background:#F7F1E3; border-radius:8px;">
                                <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">Refunds (match sell_returns)</div>
                                <div style="font-size:22px; font-weight:700; color:#5A5045; font-variant-numeric:tabular-nums;">{{ number_format($orphan_refund_count) }}</div>
                                <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">negative-amount Clover rows</div>
                            </div>
                        @endif
                        @if($orphan_voided_count > 0)
                            <div style="padding:10px 12px; background:#F7F1E3; border-radius:8px;">
                                <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">Voided / failed</div>
                                <div style="font-size:22px; font-weight:700; color:#5A5045; font-variant-numeric:tabular-nums;">{{ number_format($orphan_voided_count) }}</div>
                                <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">result ≠ SUCCESS/APPROVED</div>
                            </div>
                        @endif
                        @if($orphan_null_loc > 0)
                            <div style="padding:10px 12px; background:#F7F1E3; border-radius:8px;">
                                <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">No location stamped</div>
                                <div style="font-size:22px; font-weight:700; color:#5A5045; font-variant-numeric:tabular-nums;">{{ number_format($orphan_null_loc) }}</div>
                                <div style="font-size:11px; color:#8A7C6A; margin-top:2px;">historical sync - can't match</div>
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Sarah 2026-05-13: "is this sync or matcher?" diagnostic.
                 If a big chunk of orphans have a near-match in the ERP-only
                 pool, the matcher's ±$0.20/±12h thresholds are too tight -
                 loosening them would close most of the gap without
                 touching the sync. If the cluster count is non-zero, the
                 sync is generating real near-duplicates worth checking. --}}
            @if($no_erp_count > 0 && (isset($orphan_nearmatch_count) || isset($orphan_dup_cluster_count)))
                <div style="background:#FFF8E1; border:1px solid #E6D58A; border-radius:10px; padding:14px 16px; margin-bottom:14px; font-size:13px; color:#5A5045;">
                    <div style="font-weight:700; color:#1F1B16; margin-bottom:8px;">Where is the gap actually coming from?</div>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:10px;">
                        <div style="padding:10px 12px; background:#FFFFFF; border-radius:8px; border:1px solid #ECE3CF;">
                            <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">Orphans with a near-match in ERP-only</div>
                            <div style="font-size:22px; font-weight:700; color:{{ $orphan_nearmatch_count > 50 ? '#8B6A1A' : '#1F1B16' }}; font-variant-numeric:tabular-nums;">{{ number_format($orphan_nearmatch_count) }} <span style="font-size:13px; color:#8A7C6A; font-weight:500;">of {{ number_format($no_erp_count) }}</span></div>
                            <div style="font-size:11px; color:#5A5045; margin-top:2px;">Same store, ±$2, ±60min. High count = matcher thresholds too tight, not a sync issue.</div>
                        </div>
                        <div style="padding:10px 12px; background:#FFFFFF; border-radius:8px; border:1px solid #ECE3CF;">
                            <div style="font-size:11px; color:#8A7C6A; text-transform:uppercase; letter-spacing:.04em;">Near-duplicate clusters</div>
                            <div style="font-size:22px; font-weight:700; color:{{ $orphan_dup_cluster_count > 0 ? '#B0451A' : '#1F8B3F' }}; font-variant-numeric:tabular-nums;">{{ number_format($orphan_dup_cluster_count) }}</div>
                            <div style="font-size:11px; color:#5A5045; margin-top:2px;">Orphan groups sharing (amount, minute, card last4). Non-zero = the sync probably is inserting dupes - {{ number_format($orphan_dup_cluster_rows) }} rows affected.</div>
                        </div>
                    </div>
                    <div style="margin-top:10px; font-size:12px; color:#5A5045;">
                        <strong>Read:</strong>
                        @if($orphan_dup_cluster_count > 0)
                            sync IS producing near-duplicates ({{ number_format($orphan_dup_cluster_rows) }} suspicious rows).
                        @elseif($orphan_nearmatch_count > ($no_erp_count / 2))
                            sync looks fine. Most orphans have a near-match in ERP-only - the matcher is too strict.
                        @else
                            sync looks clean, near-match rate is low - the orphans are mostly real missed entries.
                        @endif
                    </div>
                </div>
            @endif
        @else
        {{-- Sarah 2026-05-12: 2-column day-mode layout. Each active store
             gets its own column with its sales + Clover orphans interleaved
             chronologically. LA-normalized epoch sort, same as before - see
             parseCloverPaidAtLa for the mixed-TZ background. --}}
        @php
            // Build per-store $feedItems collections. Stores with no
            // activity show an empty-state card instead of being hidden.
            $store_feeds = [];
            $store_id_list = (isset($store_order) && is_array($store_order))
                ? $store_order
                : array_keys($business_locations);
            // Filter out catch-all '0' bucket from headers, but keep its
            // items in a virtual "Unattributed" column if any rows live there.
            $visible_store_ids = [];
            foreach ($store_id_list as $sid) {
                $hasSales = isset($sales_by_store[$sid]) && $sales_by_store[$sid]->isNotEmpty();
                $hasOrph  = isset($orphans_by_store[$sid]) && $orphans_by_store[$sid]->isNotEmpty();
                $hasPend  = isset($pending_by_store[$sid]) && $pending_by_store[$sid]->isNotEmpty();
                if ($sid === 0 && !$hasOrph && !$hasPend) continue;
                $visible_store_ids[] = $sid;
            }
            // If a location_id filter is active, show only that store.
            if (!empty($location_id)) {
                $visible_store_ids = array_values(array_filter($visible_store_ids, fn($s) => (int) $s === (int) $location_id));
            }
            foreach ($visible_store_ids as $sid) {
                $items = collect();
                foreach (($sales_by_store[$sid] ?? collect()) as $s) {
                    // Apply discrepancy filter at render time so a "mismatch
                    // only" filter still uses the same per-store buckets.
                    // Store-credit-adjusted expectation (see controller):
                    // compare Clover to the card portion, not final_total, and
                    // against gross OR net-of-tax (HW pre-tax) - whichever fits.
                    $sExpectedCents = isset($clover_expected_cents[$s->id])
                        ? (int) $clover_expected_cents[$s->id]
                        : (int) round((float) $s->final_total * 100);
                    $sGap = function ($info) use ($sExpectedCents) {
                        $gross = (int) ($info['amount_cents'] ?? 0);
                        $net   = $gross - (int) ($info['tax_cents'] ?? 0);
                        return min(abs($gross - $sExpectedCents), abs($net - $sExpectedCents));
                    };
                    if ($discrepancy === 'mismatch') {
                        $info = $clover_by_transaction[$s->id] ?? null;
                        $isMismatch = $info !== null && $sGap($info) > 15;
                        if (!$isMismatch) continue;
                    } elseif ($discrepancy === 'no_clover') {
                        if (isset($clover_by_transaction[$s->id]) || $sExpectedCents <= 0) continue;
                    } elseif ($discrepancy === 'any') {
                        $info = $clover_by_transaction[$s->id] ?? null;
                        $isMismatch = $info !== null && $sGap($info) > 15;
                        $isNoClover = $info === null && $sExpectedCents > 0;
                        if (!$isMismatch && !$isNoClover) continue;
                    } elseif ($discrepancy === 'no_erp') {
                        continue; // Hide all ERP rows in no_erp mode
                    }
                    $erpTs = 0;
                    try { $erpTs = \Carbon\Carbon::parse($s->transaction_date)->getTimestamp(); } catch (\Throwable $e) {}
                    $items->push(['type' => 'erp', 'sale' => $s, 'ts' => $erpTs]);
                }
                if ($show_clover_only) {
                    foreach (($orphans_by_store[$sid] ?? collect()) as $cp) {
                        $cpTs = 0;
                        try { $cpTs = \App\Http\Controllers\SellPosController::parseCloverPaidAtLa($cp)->getTimestamp(); } catch (\Throwable $e) {}
                        $items->push(['type' => 'clover', 'cp' => $cp, 'ts' => $cpTs, 'pending' => false]);
                    }
                    foreach (($pending_by_store[$sid] ?? collect()) as $cp) {
                        $cpTs = 0;
                        try { $cpTs = \App\Http\Controllers\SellPosController::parseCloverPaidAtLa($cp)->getTimestamp(); } catch (\Throwable $e) {}
                        $items->push(['type' => 'clover', 'cp' => $cp, 'ts' => $cpTs, 'pending' => true]);
                    }
                }
                $store_feeds[$sid] = $items->sortByDesc('ts')->values();
            }
        @endphp

        @if(count($visible_store_ids) === 0)
            <div class="rf-day-empty">No sales or Clover activity for {{ $day_label }}.</div>
        @else
        <div class="rf-day-grid" style="{{ count($visible_store_ids) === 1 ? 'grid-template-columns: 1fr; max-width: 860px; margin: 0 auto;' : '' }}">
        @foreach($visible_store_ids as $sid)
            @php
                $colItems = $store_feeds[$sid] ?? collect();
                $colName = $sid === 0 ? '(Unattributed)' : ($business_locations[$sid] ?? ('loc ' . $sid));
                $colSales = $sales_by_store[$sid] ?? collect();
                $colOrphans = $orphans_by_store[$sid] ?? collect();
                $colPending = $pending_by_store[$sid] ?? collect();
            @endphp
            <div class="rf-day-col">
                <div class="rf-day-col-head">
                    <span class="rf-day-store-name">{{ $colName }}</span>
                    <span class="rf-day-col-summary">
                        {{ $colSales->count() }} sale{{ $colSales->count() === 1 ? '' : 's' }}
                        @if($colOrphans->count() > 0)
                            · <strong style="color:#7B3FA0;">{{ $colOrphans->count() }} Clover-only</strong>
                        @endif
                        @if($colPending->count() > 0)
                            · <strong style="color:#C99A2A;">{{ $colPending->count() }} pending</strong>
                        @endif
                    </span>
                </div>

        @forelse($colItems as $item)
        @if($item['type'] === 'clover')
            @php
                $cp = $item['cp'];
                // Pass the full row, not just $cp->paid_at: parseCloverPaidAtLa
                // prefers raw_payload.createdTime (canonical UTC unix-ms from
                // Clover) and only reaches it when handed the row object.
                // Passing the string falls through to a heuristic against a
                // mixed-TZ-stored paid_at that bunches charges into wrong
                // wall-clock clusters. (Sarah 2026-05-12: 6 charges from
                // different times appearing at "9:51pm" because the heuristic
                // saw the same string for all of them.)
                $cpDt = \App\Http\Controllers\SellPosController::parseCloverPaidAtLa($cp);
                $cpWhen = $cpDt->isToday() ? $cpDt->format('g:i a') : $cpDt->format('M j · g:i a');
                $cpStore = $cp->location_id && isset($business_locations[$cp->location_id])
                    ? $business_locations[$cp->location_id]
                    : '-';
                $cpAmount = (float) $cp->amount;
                $cpCardBrand = $cp->card_type ? strtoupper($cp->card_type) : '';
                $cpCardLast4 = $cp->card_last4 ? '••' . $cp->card_last4 : '';
                $cpCardLabel = trim($cpCardBrand . ' ' . $cpCardLast4);
                $cpTax = (int) ($cp->tax_cents ?? 0);
                $cpTip = (int) ($cp->tip_cents ?? 0);
                $orphanCashierId = $cashier_for_orphan[$cp->id] ?? null;
                $orphanCashierName = $orphanCashierId ? ($cashierNameById[$orphanCashierId] ?? null) : null;
                $isPending = !empty($item['pending']);
                $dupOfTxId = $orphan_duplicate_of[$cp->id] ?? null;
                $rfSearchText = strtolower(implode(' ', array_filter([
                    $isPending ? 'pending' : 'clover only',
                    $cpStore,
                    $cpCardLabel,
                    $orphanCashierName ?: ($cp->employee_name ?? null),
                    $cp->clover_order_id ?? null,
                ])));
            @endphp
            <div class="rf-card {{ $isPending ? 'rf-clover-pending' : 'rf-clover-orphan' }}" data-search="{{ $rfSearchText }}">
                <div class="rf-head">
                    <div class="rf-head-left">
                        @if($isPending)
                            <span class="rf-invoice"><span class="rf-orphan-tag">⏱ Pending</span></span>
                        @elseif($dupOfTxId)
                            <span class="rf-invoice"><span class="rf-orphan-tag" style="background:#A88032;color:#fff;">⚠ DUPLICATE</span></span>
                        @else
                            <span class="rf-invoice"><span class="rf-orphan-tag">Clover only</span></span>
                        @endif
                        <span class="rf-time">{{ $cpWhen }}</span>
                        <span class="rf-store-badge">{{ $cpStore }}</span>
                        @if($cpCardLabel)<span class="rf-customer">· {{ $cpCardLabel }}</span>@endif
                        @if($orphanCashierName)
                            <span class="rf-cashier" title="Cashier whose pos_duty was 'cashier' at this store within 8h of the charge">· <strong>Cashier: {{ $orphanCashierName }}</strong></span>
                        @elseif(!empty($cp->employee_name))
                            <span class="rf-cashier" style="color:#7c2d12;" title="Fell back to Clover's own employee pin - no ERP pos_duty=cashier event found for this store in the 8h before the swipe. If this name is wrong, the cashier needs to set their duty in /pos/select-duty at shift start.">· <strong>Clover clock: {{ $cp->employee_name }}</strong></span>
                        @else
                            <span class="rf-cashier" style="color:#8A7C6A;" title="No ERP pos_duty=cashier event at this store in the 8h before the swipe, and Clover didn't record a terminal pin either.">· cashier unknown</span>
                        @endif
                    </div>
                </div>
                <div class="rf-orphan-note">
                    @if($isPending)
                        Clover charged <strong>${{ number_format($cpAmount, 2) }}</strong> in the last few minutes - ERP ring not in yet. Please give it a minute.
                    @elseif($dupOfTxId)
                        Clover charged <strong>${{ number_format($cpAmount, 2) }}</strong> - same Clover order as paired sale <a href="{{ url('sells/' . $dupOfTxId) }}" style="color:#1F1B16;text-decoration:underline;">#{{ $dupOfTxId }}</a>. Likely a sync-side duplicate (Clover API returned 2 payment records for one logical sale). Not a missed ring-up.
                    @else
                        Clover charged <strong>${{ number_format($cpAmount, 2) }}</strong> - no matching ERP ring.
                    @endif
                </div>
                @if(!empty($cp->clover_order_id))
                    <div style="margin:0 16px 6px 16px; font-size:11px; color:#8A7C6A;">
                        Clover order <code style="background:#F7F1E3;border:1px solid #DFD2B3;border-radius:3px;padding:1px 4px;font-size:11px;">{{ $cp->clover_order_id }}</code>
                    </div>
                @endif

                @php $nearMatches = $orphan_near_matches[$cp->clover_payment_id] ?? []; @endphp
                <div style="margin: 6px 16px 8px 16px; padding: 8px 10px; background:#FAF6EE; border:1px dashed #DFD2B3; border-radius:6px; font-size: 12px;">
                    @if(!empty($nearMatches))
                        <div style="color:#5A5045; font-weight:600; margin-bottom:4px;">Unmatched ERP sale candidates:</div>
                        @foreach($nearMatches as $nm)
                            @php
                                $nmDt = \Carbon\Carbon::parse($nm['ts']);
                                $nmLabel = $nmDt->format('Y-m-d') === $dateStr ? $nmDt->format('g:i a') : $nmDt->format('M j · g:i a');
                            @endphp
                            <div style="display:flex; gap:10px; padding:2px 0; color:#3A3128; align-items:center;">
                                <a href="{{ url('sells/' . $nm['tx_id']) }}" style="color:#1F1B16; text-decoration:underline;">#{{ $nm['invoice_no'] }}</a>
                                <span style="color:#5A5045;">{{ $nmLabel }}</span>
                                <span style="font-variant-numeric: tabular-nums;">${{ number_format($nm['amount'], 2) }}</span>
                                <span style="color:{{ $nm['why'] === 'WOULD MATCH' ? '#8B2C2C' : '#5A5045' }}; font-style:italic;">{{ $nm['why'] }}</span>
                                <form method="POST" action="{{ route('pos.cloverManualMatch') }}" style="margin:0 0 0 auto;" onsubmit="return confirm('Manually pair this Clover charge with ERP #{{ $nm['invoice_no'] }}? It will show as a mismatch.');">
                                    @csrf
                                    <input type="hidden" name="clover_payment_id" value="{{ $cp->id }}">
                                    <input type="hidden" name="transaction_id" value="{{ $nm['tx_id'] }}">
                                    <button type="submit" style="padding:3px 10px; background:#1F1B16; color:#fff; border:none; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer;">↔ Match</button>
                                </form>
                            </div>
                        @endforeach
                    @else
                        @php $askName = $orphanCashierName ?: (!empty($cp->employee_name) ? $cp->employee_name : null); @endphp
                        <div style="color:#7A5A12; font-weight:600;">This sale isn't in the ERP. Please ask {{ $askName ?: 'the cashier' }} what this sale was for so we can update our inventory.</div>
                    @endif

                    {{-- One-click "create the missing ERP ring + pair it"
                         action - covers cases where the cashier created a
                         sales_order hold (excluded from the candidate
                         finder) or never finalized the sale at all.
                         Sarah 2026-05-15: needed for Manolo's $73.15
                         Hollywood Discogs swipe. --}}
                    <form method="POST" action="{{ route('pos.ringFromClover') }}" style="margin-top:8px; padding-top:8px; border-top:1px dashed #DFD2B3;" onsubmit="return confirm('Create a new ERP ring at $' + ({{ (float) $cpAmount }}).toFixed(2) + ' on channel `' + this.channel.value + '` and pair it with this Clover swipe? Snapshot saved for undo.');">
                        @csrf
                        <input type="hidden" name="clover_payment_id" value="{{ $cp->id }}">
                        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                            <label style="font-size:11px; color:#5A5045;">Channel
                                <select name="channel" style="padding:3px 6px; font-size:11px; border:1px solid #DFD2B3; border-radius:4px;">
                                    <option value="in_store" selected>in_store</option>
                                    <option value="discogs">discogs</option>
                                    <option value="ebay">ebay</option>
                                </select>
                            </label>
                            <input type="text" name="item_name" placeholder="Item name (optional)" style="flex:1; min-width:160px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:5px; font-size:11px;">
                            <button type="submit" style="padding:5px 12px; background:#1F5A2E; color:#fff; border:none; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer; white-space:nowrap;">+ Ring this in ERP</button>
                        </div>
                    </form>

                    {{-- Pair to an ERP invoice that already exists - for the
                         case where the cashier rang the sale (correct total,
                         maybe wrong day or method) but the auto-matcher
                         can't see it because it's outside the ±1h same-day
                         window. Sarah 2026-05-15: needed to pair Fatteen's
                         VHS backfill ring (today) to Luis's 5/13 swipe. --}}
                    <form method="POST" action="{{ route('pos.cloverManualMatch') }}" style="margin-top:8px; padding-top:8px; border-top:1px dashed #DFD2B3;" onsubmit="return confirm('Manually pair this Clover charge with ERP invoice #' + this.invoice_no.value + '? Cross-day or method mismatches will be flagged.');">
                        @csrf
                        <input type="hidden" name="clover_payment_id" value="{{ $cp->id }}">
                        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                            <label style="font-size:11px; color:#5A5045;">Or pair to ERP invoice #</label>
                            <input type="text" name="invoice_no" placeholder="e.g. 18748" required style="width:110px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:5px; font-size:11px;">
                            <button type="submit" style="padding:5px 12px; background:#1F1B16; color:#fff; border:none; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer; white-space:nowrap;">↔ Match</button>
                        </div>
                    </form>
                </div>
                <div class="rf-foot">
                    <div class="rf-foot-meta">
                        @if(!empty($cp->clover_payment_id))
                            Clover ID <code style="background:#F7F1E3;border:1px solid #DFD2B3;border-radius:3px;padding:1px 4px;font-size:11px;">{{ $cp->clover_payment_id }}</code>
                        @endif
                        @if(!empty($cp->employee_name))
                            <span style="color:#8A7C6A;" title="Clover time-clock / terminal pin - can differ from who was on the ERP"> · Clover clock: {{ $cp->employee_name }}</span>
                        @endif
                    </div>
                    <div class="rf-recon">
                        <div class="rf-recon-col rf-recon-erp">
                            <div class="lbl">ERP</div>
                            <div class="amt" style="color:#8A7C6A;">-</div>
                        </div>
                        <div class="rf-recon-col rf-recon-clover">
                            <div class="lbl">Clover</div>
                            <div class="amt">${{ number_format($cpAmount, 2) }}</div>
                            <div class="sub">
                                @if($cpTax > 0)Tax ${{ number_format($cpTax / 100, 2) }}@endif
                                @if($cpTip > 0) · Tip ${{ number_format($cpTip / 100, 2) }}@endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @else
            @php
                $sale = $item['sale'];
                $dt = \Carbon\Carbon::parse($sale->transaction_date);
                $isToday = $dt->isToday();
                $when = $isToday ? $dt->format('g:i a') : $dt->format('M j · g:i a');
                $customer = optional($sale->contact)->name ?: 'Walk-In Customer';
                $store = optional($sale->location)->name ?: '-';
                // Off-register marketplace sales decrement stock at a real store,
                // but on the feed they read as their channel, not the physical
                // store - so a Discogs sale shows "discogs", not "hollywood".
                $saleChan = strtolower(trim((string) ($sale->channel ?? '')));
                $saleNoteLc = strtolower(trim((string) ($sale->staff_note ?? $sale->additional_notes ?? '')));
                if ($saleChan === 'discogs' || strpos($saleNoteLc, 'discogs order') === 0) {
                    $store = 'discogs';
                } elseif ($saleChan === 'ebay' || strpos($saleNoteLc, 'ebay order') === 0) {
                    $store = 'ebay';
                } elseif ($saleChan === 'web' || strtolower((string) $customer) === 'website customer' || strpos($saleNoteLc, 'website order') === 0) {
                    $store = 'website';
                } elseif (!empty($web_paid_ids[$sale->id])) {
                    // Off-register / paid-online sale with no channel tag (e.g. an
                    // online order rung as tender 'other'). It's not a real
                    // walk-in at the physical store, so label it "online" rather
                    // than Hollywood/Pico. The cashier who rang it is still shown.
                    $store = 'online';
                }
                // sales_person -> User via created_by (who saved the sale in ERP)
                $cashier = optional($sale->sales_person)->user_full_name;
                $cashier = $cashier ? trim($cashier) : null;
                if ($cashier === null || $cashier === '') {
                    $cashier = optional($sale->sales_person)->username;
                    $cashier = $cashier ? trim((string) $cashier) : null;
                }
                $total = (float) $sale->final_total;
                $discount = (float) ($sale->discount_amount ?? 0);
                // discount_amount is a PERCENT when discount_type = 'percentage'
                // (20 = 20% off), so turn it into dollars off the pre-tax total.
                $discountPct = ($sale->discount_type ?? '') === 'percentage' ? $discount : null;
                if ($discountPct !== null) {
                    $discount = round((float) $sale->total_before_tax * $discountPct / 100, 2);
                }

                // Tender the cashier picked at checkout. Per-payment-row method
                // ('cash' / 'card' / 'bank_transfer' / 'cheque' / 'custom_pay_*' /
                // 'other'). Note (memory, 2026-04-28): Nivessa cashiers ring nearly
                // every sale as 'cash' even when the customer paid by card -
                // they manually re-enter on Clover. So this shows what the
                // cashier *chose*, which is mostly 'Cash'; the Clover column
                // tells you what actually ran.
                $methods = $sale->payment_lines->pluck('method')->filter()->unique()->values();
                // Friendly label for a single method. 'advance' is the ERP tender
                // for store credit (the customer's advance balance), so surface it
                // as "Store Credit" rather than the raw "Advance".
                $labelFor = function ($m) {
                    if ($m === 'cash') return 'Cash';
                    if ($m === 'card') return 'Card';
                    if ($m === 'advance') return 'Store Credit';
                    if ($m === 'custom_pay_2') return 'Gift Card';
                    if ($m === 'custom_pay_3') return 'Zelle';
                    if ($m === 'custom_pay_4') return 'Venmo';
                    return ucfirst(str_replace('_', ' ', $m));
                };
                $tenderClass = 'tender-other';
                $tenderLabel = '-';
                if ($methods->contains('advance')) {
                    // Any store-credit use wins the badge so it's never hidden inside
                    // a "Split". Show what it was combined with, if anything.
                    $tenderClass = 'tender-credit';
                    $others = $methods->reject(fn($m) => $m === 'advance')->map($labelFor);
                    $tenderLabel = $others->isEmpty()
                        ? 'Store Credit'
                        : 'Store Credit + ' . $others->implode(' + ');
                } elseif ($methods->count() > 1) {
                    $tenderClass = 'tender-mixed';
                    $tenderLabel = 'Split';
                } elseif ($methods->count() === 1) {
                    $m = $methods->first();
                    if ($m === 'cash') { $tenderClass = 'tender-cash'; $tenderLabel = 'Cash'; }
                    elseif ($m === 'card') { $tenderClass = 'tender-card'; $tenderLabel = 'Card'; }
                    else { $tenderLabel = $labelFor($m); }
                }
                $rfItemNames = $sale->sell_lines->map(function ($line) {
                    $product = $line->product;
                    $itemName = $product->name ?? ($line->product_name ?? '');
                    if ($product && !empty($product->artist) && is_string($product->artist)) {
                        $itemName = $product->artist . ' ' . $itemName;
                    } elseif (!empty($line->product_artist)) {
                        $itemName = $line->product_artist . ' ' . $itemName;
                    }
                    return $itemName;
                })->filter()->implode(' ');
                $rfSearchText = strtolower(implode(' ', array_filter([
                    $sale->invoice_no, $customer, $cashier, $store, $rfItemNames,
                ])));
            @endphp
            <div class="rf-card" data-search="{{ $rfSearchText }}">
                <div class="rf-head">
                    <div class="rf-head-left">
                        <span class="rf-invoice">
                            <a href="{{ action('SellController@show', [$sale->id]) }}">#{{ $sale->invoice_no }}</a>
                        </span>
                        <span class="rf-time">{{ $when }}</span>
                        <span class="rf-store-badge">{{ $store }}</span>
                        <span class="rf-tender {{ $tenderClass }}" title="Tender the cashier selected at checkout (cashiers usually pick Cash even for card sales - see Clover column for what actually ran)">{{ $tenderLabel }}</span>
                        <span class="rf-customer">· {{ $customer }}</span>
                        @if(in_array($store, ['website', 'discogs', 'ebay'], true))
                            {{-- Only channel-TAGGED sales (real website/Discogs/eBay
                                 orders) are auto-created by the API sync user - shows
                                 as whoever holds the token (e.g. Jon), not a cashier.
                                 Label the channel instead of mis-attributing it.
                                 A plain tender-'other' ring with no channel tag is a
                                 real cashier off-register sale - keep the cashier. --}}
                            <span class="rf-cashier" title="Auto-created from the {{ $store }} order sync - not a cashier sale">· {{ $store }} sync</span>
                        @elseif($store === 'online' && $cashier)
                            {{-- Off-register online order handled by shipments (Nick).
                                 Frame it as shipments with their name, not a register
                                 cashier sale. --}}
                            <span class="rf-cashier" title="Online order handled by shipments">· shipments · <strong>{{ $cashier }}</strong></span>
                        @elseif($cashier)<span class="rf-cashier" title="User who created this sale in the ERP (POS)">· ERP: <strong>{{ $cashier }}</strong></span>@endif
                    </div>
                </div>

                @if($sale->sell_lines->isEmpty())
                    <div class="rf-line"><span class="rf-line-name" style="color:#8A7C6A;">(no items)</span></div>
                @else
                    @php
                        // Aggregate identical sell_lines so 5 chips quick-add
                        // clicks render as "5× Chips $7.50" instead of five
                        // copies of "Chips $1.50" - each preset click adds a
                        // new line at qty=1, which made it look like Mariah's
                        // $8 ring was a single $1.50 sale. Group by
                        // (product_id|name, variation_id, unit price, discount).
                        $rfGroups = [];
                        foreach ($sale->sell_lines as $line) {
                            $product = $line->product;
                            $baseName = $product->name ?? ($line->product_name ?? 'Manual item');
                            $baseArtist = null;
                            if ($product && !empty($product->artist) && is_string($product->artist)) {
                                $baseArtist = $product->artist;
                            } elseif (!empty($line->product_artist)) {
                                $baseArtist = $line->product_artist;
                            }
                            $unit = (float) ($line->unit_price_inc_tax ?: $line->unit_price);
                            // unit_price / unit_price_inc_tax are already AFTER the
                            // line discount (unit_price_before_discount holds the
                            // sticker price) - don't subtract the discount again.
                            // Sale #35620: $2.00 -20% = $1.60 charged, feed showed $1.28.
                            $disc = 0;
                            $key = ($product->id ?? ('m:' . $baseName))
                                . '|' . ($line->variation_id ?? '')
                                . '|' . round($unit, 2)
                                . '|' . round($disc, 2);
                            if (!isset($rfGroups[$key])) {
                                $rfGroups[$key] = [
                                    'product'    => $product,
                                    'name'       => $baseArtist ? ($baseArtist . ' - ' . $baseName) : $baseName,
                                    'isManual'   => empty($product),
                                    'catName'    => optional($product)->category->name ?? null,
                                    'subCatName' => optional($product)->sub_category->name ?? null,
                                    'qty'        => 0.0,
                                    'unit'       => $unit,
                                    'lineDisc'   => $disc,
                                    'lineTotal'  => 0.0,
                                ];
                            }
                            $rfGroups[$key]['qty']       += (float) $line->quantity;
                            $rfGroups[$key]['lineTotal'] += ($unit - $disc) * (float) $line->quantity;
                        }
                    @endphp
                    <ul class="rf-lines">
                    @foreach($rfGroups as $g)
                        @php
                            $qty       = $g['qty'];
                            $name      = $g['name'];
                            $isManual  = $g['isManual'];
                            $catName   = $g['catName'];
                            $subCatName= $g['subCatName'];
                            $unit      = $g['unit'];
                            $lineTotal = $g['lineTotal'];
                        @endphp
                        <li class="rf-line">
                            <span class="rf-line-name">
                                @if($qty > 1)<span class="qty">{{ rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') }}×</span>@endif
                                {{ $name }}
                                @if($qty > 1)<span class="qty" style="color:#8A7C6A; font-weight:400; margin-left:6px;">@ ${{ number_format($unit, 2) }}</span>@endif
                                @if($isManual)<span class="rf-manual-tag" title="Manual item (not from inventory)">manual</span>@endif
                                @if($catName)
                                    <span class="rf-line-cat {{ $rfCatClass($catName) }}">{{ $catName }}@if($subCatName)<span class="sub">› {{ $subCatName }}</span>@endif</span>
                                @endif
                            </span>
                            <span class="rf-line-price">${{ number_format($lineTotal, 2) }}</span>
                        </li>
                    @endforeach
                    </ul>
                @endif

                @php
                    // Sarah 2026-05-14: surface staff_note / additional_notes
                    // inline as small italic gray text under the line items.
                    // No green box, no form - just the note. Lets the Apply
                    // action drop contextual one-liners ("cashier rang $14
                    // on Clover, sticker was $15", "exchange - return
                    // pending", etc.) without bringing back the chip UI.
                    $saleNoteText = trim((string) ($sale->staff_note ?? ''));
                    if ($saleNoteText === '') {
                        $saleNoteText = trim((string) ($sale->additional_notes ?? ''));
                    }
                @endphp
                @if($saleNoteText !== '')
                    <div style="margin:0 16px 4px 16px; font-size:11px; color:#8A7C6A; font-style:italic; white-space:pre-wrap; line-height:1.45;">{{ $saleNoteText }}</div>
                @endif
                @php
                    $cloverInfo = $clover_by_transaction[$sale->id] ?? null;
                    // Expected Clover charge = ERP total MINUS any store credit
                    // (advance) applied - that's what actually hit the card.
                    // Comparing Clover to the full final_total made store-credit
                    // sales read as a mismatch / MISSING even when they were
                    // entered correctly. (Mica, 2026-06-30.)
                    $saleCents     = (int) round($total * 100);
                    $expectedCents = isset($clover_expected_cents[$sale->id]) ? (int) $clover_expected_cents[$sale->id] : $saleCents;
                    $storeCreditCents = max(0, $saleCents - $expectedCents);
                    // Mismatch = expected card amount ≠ Clover, on whichever
                    // basis fits: gross (Pico, tax-inclusive) or net-of-tax (HW,
                    // rings pre-tax + Clover adds tax on top). Tip is separate.
                    // Integer cents so 1¢ float drift ($X.20 − $X.19) isn't lost.
                    $cloverGrossCents = $cloverInfo ? (int) $cloverInfo['amount_cents'] : 0;
                    $cloverNetCents   = $cloverInfo ? ($cloverGrossCents - (int) ($cloverInfo['tax_cents'] ?? 0)) : 0;
                    // Signed diff on whichever basis is closer to expected.
                    $cloverDiffCents = 0;
                    $cloverMismatch = false;
                    if ($cloverInfo) {
                        $cloverDiffCents = (abs($cloverGrossCents - $expectedCents) <= abs($cloverNetCents - $expectedCents))
                            ? ($cloverGrossCents - $expectedCents)
                            : ($cloverNetCents - $expectedCents);
                        // Sarah 2026-07-03: within 15¢ counts as reconciled (bag
                        // fee / tax rounding). Only bigger gaps flag as mismatch.
                        $cloverMismatch = abs($cloverDiffCents) > 15;
                    }
                @endphp
                <div class="rf-foot">
                    <div class="rf-foot-meta">
                        {{ ucfirst(str_replace('_', ' ', $sale->payment_status ?? '')) }}
                        @if($discount > 0) · @if($discountPct !== null){{ rtrim(rtrim(number_format($discountPct, 2), '0'), '.') }}% off (−${{ number_format($discount, 2) }})@else discount −${{ number_format($discount, 2) }}@endif @endif
                    </div>
                    {{-- Sarah 2026-05-12: always show ERP amount. When there's
                         no Clover pair, render the Clover column as "-" so the
                         layout stays consistent and "did this ring in ERP" is
                         answerable at a glance for every row. --}}
                    <div class="rf-recon {{ $cloverInfo && $cloverMismatch ? 'is-mismatch' : '' }}">
                        <div class="rf-recon-col rf-recon-erp">
                            <div class="lbl">ERP</div>
                            <div class="amt">${{ number_format($total, 2) }}</div>
                            @php $saleTax = (float) ($sale->tax_amount ?? 0); @endphp
                            @if($saleTax > 0.005)
                                {{-- Show the sales tax baked into the ERP total so
                                     the number reconciles: subtotal + this tax =
                                     total. Stickers are pre-tax; tax is added at
                                     the register. --}}
                                <div class="sub" style="color:#8A7C6A;">incl. ${{ number_format($saleTax, 2) }} tax</div>
                            @endif
                            @if($storeCreditCents > 0)
                                {{-- Store credit covered part of the total - only
                                     the remainder hit the card on Clover. --}}
                                <div class="sub" style="color:#8A7C6A;">−${{ number_format($storeCreditCents / 100, 2) }} store credit · card ${{ number_format($expectedCents / 100, 2) }}</div>
                            @endif
                        </div>
                        <div class="rf-recon-col rf-recon-clover">
                            <div class="lbl">
                                Clover
                                @if($cloverInfo && $cloverMismatch)<span class="rf-recon-mismatch-tag" title="Clover charged ≠ ERP total">mismatch</span>@endif
                            </div>
                            @if($cloverInfo)
                                <div class="amt">${{ number_format($cloverInfo['amount_cents'] / 100, 2) }}</div>
                                <div class="sub">
                                    @if($cloverInfo['tax_cents'] > 0)Tax ${{ number_format($cloverInfo['tax_cents'] / 100, 2) }}@endif
                                    @if($cloverInfo['tip_cents'] > 0) · Tip ${{ number_format($cloverInfo['tip_cents'] / 100, 2) }}@endif
                                    @if(!empty($cloverInfo['cards']))<div>{{ implode(' · ', $cloverInfo['cards']) }}</div>@endif
                                    @if(!empty($cloverInfo['clover_payment_ids']))
                                        <div style="margin-top:2px;">
                                            @foreach($cloverInfo['clover_payment_ids'] as $cpid)
                                                <code style="background:#F7F1E3;border:1px solid #DFD2B3;border-radius:3px;padding:0 4px;font-size:11px;">{{ $cpid }}</code>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @elseif($expectedCents <= 0)
                                {{-- Fully covered by store credit - $0 hit the
                                     card, so there's nothing to enter on Clover. --}}
                                <div class="amt" style="color:#8A7C6A; font-weight:700;">-</div>
                                <div class="sub" style="color:#8A7C6A; font-weight:600;">store credit · none due</div>
                            @elseif(!empty($web_paid_ids[$sale->id]))
                                {{-- Paid off the Clover terminal, so no swipe is
                                     expected and this is not a missed entry.
                                     'web'   = nivessa.com order (Stripe online).
                                     'offreg' = Discogs / eBay marketplace order
                                     rung as tender 'other' just to decrement
                                     inventory - paid on the marketplace. --}}
                                <div class="amt" style="color:#8A7C6A; font-weight:700;">-</div>
                                @if(($web_paid_reason[$sale->id] ?? 'web') === 'p2p')
                                    @foreach($sale->payment_lines->whereIn('method', ['custom_pay_3', 'custom_pay_4']) as $p2pLine)
                                    <div class="sub" style="color:#3B6E47; font-weight:600;">{{ $p2pLine->note ?: 'Zelle / Venmo' }}</div>
                                    @endforeach
                                @elseif(($web_paid_reason[$sale->id] ?? 'web') === 'offreg')
                                    <div class="sub" style="color:#3B6E47; font-weight:600;">off-register · paid online</div>
                                @else
                                    <div class="sub" style="color:#3B6E47; font-weight:600;">website · paid online</div>
                                @endif
                            @else
                                {{-- Cashiers ring EVERY sale on Clover at
                                     Nivessa - cash + card. Any ERP sale
                                     without a paired Clover swipe is a
                                     missed entry on the terminal. --}}
                                <div class="amt" style="color:#8B2C2C; font-weight:700;">⚠ MISSING</div>
                                <div class="sub" style="color:#8B2C2C; font-weight:600;">not in Clover</div>
                            @endif
                        </div>
                        {{-- Sarah 2026-05-13: per-sale Diff column. Shows every
                             gap (including 1¢ tax-rounding) so Sarah can add
                             them up by eye against the headline. Skipped when
                             there's no Clover pair - MISSING already conveys
                             ERP-is-ahead-by-full-amount. --}}
                        @if($cloverInfo)
                            @php
                                // Diff against the expected card amount (total −
                                // store credit), on whichever basis (gross/net)
                                // is closer - computed above as $cloverDiffCents.
                                $perSaleDiffCents = (int) $cloverDiffCents;
                                $perSaleDiffAbs   = number_format(abs($perSaleDiffCents) / 100, 2);
                                if ($perSaleDiffCents === 0) {
                                    $diffColor = '#8A7C6A';
                                    $diffStr   = '$0.00';
                                } elseif (abs($perSaleDiffCents) <= 15) {
                                    // Sarah 2026-07-03: ≤15¢ is reconciled - keep it calm/grey.
                                    $diffColor = '#8A7C6A';
                                    $diffStr   = ($perSaleDiffCents > 0 ? '+' : '−') . '$' . $perSaleDiffAbs;
                                } else {
                                    $diffColor = '#B0451A';
                                    $diffStr   = ($perSaleDiffCents > 0 ? '+' : '−') . '$' . $perSaleDiffAbs;
                                }
                            @endphp
                            <div class="rf-recon-col" style="min-width:70px;">
                                <div class="lbl">Diff</div>
                                <div class="amt" style="color:{{ $diffColor }};">{{ $diffStr }}</div>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Mark-reconciled: for a MISSING / mismatch row that Sarah has
                     already squared away, one click acknowledges it so it drops
                     out of the discrepancy filter (and the banner counts).
                     Reversible - reconciled rows show a green badge + undo in
                     the default view. Admin-only. --}}
                @php
                    $isReconciled     = isset($clover_reconciled) && isset($clover_reconciled[$sale->id]);
                    $isWebPaidRow     = !empty($web_paid_ids[$sale->id]);
                    // Web orders are paid online - never a Clover discrepancy,
                    // so they never nag for a "Mark reconciled" acknowledgement.
                    $isNoCloverRow    = !$isWebPaidRow && !$cloverInfo && $expectedCents > 0;
                    $isMismatchRow    = $cloverInfo && $cloverMismatch;
                    $isDiscrepancyRow = $isNoCloverRow || $isMismatchRow;
                @endphp
                @if(($can_see_reconciliation ?? false) && ($isDiscrepancyRow || $isReconciled))
                    <div style="margin:0 16px 8px 16px; display:flex; align-items:center; gap:10px;">
                        @if($isReconciled)
                            <span style="display:inline-flex; align-items:center; gap:5px; font-size:12px; color:#1F5A2E; font-weight:700;">✓ Reconciled</span>
                            <form method="POST" action="{{ route('pos.cloverMarkReconciled') }}" style="margin:0;" onsubmit="return confirm('Reopen #{{ $sale->invoice_no }} as a discrepancy?');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <button type="submit" style="padding:2px 6px; background:none; border:none; color:#8A7C6A; font-size:11px; text-decoration:underline; cursor:pointer;">undo</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('pos.cloverMarkReconciled') }}" style="margin:0;" onsubmit="return confirm('Mark #{{ $sale->invoice_no }} as reconciled? It will drop out of the discrepancy filter.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <button type="submit" style="padding:5px 12px; background:#1F5A2E; color:#fff; border:none; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer;">✓ Mark reconciled</button>
                            </form>
                        @endif
                    </div>
                @endif

                {{-- Admin-only "Fix sale" controls for reconciling backfilled
                     rings - set the right transaction date (so the sale
                     lands on the day the Clover swipe happened) and override
                     the payment method (cash↔card) when the cashier rang
                     the wrong tender. Both routes snapshot to admin-snapshots/
                     before writing so /admin/admin-action-history can undo. --}}
                @if($can_see_reconciliation ?? false)
                    @php
                        $saleDtLocal = \Carbon\Carbon::parse($sale->transaction_date)->setTimezone(config('app.timezone') ?: 'America/Los_Angeles');
                        $saleDtInput = $saleDtLocal->format('Y-m-d\TH:i');
                        $currentMethod = $methods->count() === 1 ? strtolower((string) $methods->first()) : '';
                    @endphp
                    <details style="margin:0 16px 8px 16px;">
                        <summary style="cursor:pointer; font-size:11px; color:#6b7280; font-weight:600; text-transform:uppercase; letter-spacing:.04em; list-style:none; padding:4px 0;">▸ Fix sale (date / method) - admin</summary>
                        <div style="margin-top:6px; padding:8px 10px; background:#FFFBF2; border:1px solid #E8DCB8; border-radius:6px; display:flex; flex-direction:column; gap:8px;">
                            <form method="POST" action="{{ route('pos.backdateSale') }}" style="margin:0; display:flex; gap:6px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Move #{{ $sale->invoice_no }} to the new date? Old date will be snapshotted for undo.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <label style="font-size:11px; color:#6b7280; font-weight:600; margin:0;">Date</label>
                                <input type="datetime-local" name="new_transaction_date" value="{{ $saleDtInput }}" required
                                    style="font-size:12px; padding:4px 6px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <input type="text" name="reason" placeholder="reason (optional)"
                                    style="flex:1; min-width:140px; font-size:12px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <button type="submit" style="padding:5px 10px; background:#1F1B16; color:#fff; border:none; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Set date</button>
                            </form>
                            @if($can_fix_payment_method ?? false)
                            <form method="POST" action="{{ route('pos.overridePaymentMethod') }}" style="margin:0; display:flex; gap:6px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Override payment method on #{{ $sale->invoice_no }}? Old method will be snapshotted for undo.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <label style="font-size:11px; color:#6b7280; font-weight:600; margin:0;">Method</label>
                                <select name="method" style="font-size:12px; padding:4px 6px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                    <option value="cash" {{ $currentMethod === 'cash' ? 'selected' : '' }}>Cash</option>
                                    <option value="card" {{ $currentMethod === 'card' ? 'selected' : '' }}>Card</option>
                                </select>
                                <input type="text" name="reason" placeholder="reason (optional)"
                                    style="flex:1; min-width:140px; font-size:12px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <button type="submit" style="padding:5px 10px; background:#1F1B16; color:#fff; border:none; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Set method</button>
                            </form>
                            <form method="POST" action="{{ route('pos.splitStoreCredit') }}" style="margin:0; display:flex; gap:6px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Move this store credit amount off the card on #{{ $sale->invoice_no }}? Snapshot saved for undo.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <label style="font-size:11px; color:#6b7280; font-weight:600; margin:0;">Store credit $</label>
                                <input type="number" step="0.01" min="0.01" name="store_credit" required
                                    style="width:90px; font-size:12px; padding:4px 6px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <input type="text" name="reason" placeholder="reason (optional)"
                                    style="flex:1; min-width:140px; font-size:12px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <button type="submit" style="padding:5px 10px; background:#1F1B16; color:#fff; border:none; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Split card</button>
                            </form>
                            <form method="POST" action="{{ route('pos.voidDuplicateSale') }}" style="margin:0; display:flex; gap:6px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Void #{{ $sale->invoice_no }} as a duplicate? It is kept as a draft and its stock goes back. Snapshot saved for undo.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <input type="text" name="reason" placeholder="duplicate of #..."
                                    style="flex:1; min-width:140px; font-size:12px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <button type="submit" style="padding:5px 10px; background:#8A2A1F; color:#fff; border:none; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Void duplicate (unpaid only)</button>
                            </form>
                            <form method="POST" action="{{ route('pos.moveSaleLocation') }}" style="margin:0; display:flex; gap:6px; align-items:center; flex-wrap:wrap;" onsubmit="return confirm('Move #{{ $sale->invoice_no }} to the selected store? Stock moves with it. Snapshot saved for undo.');">
                                @csrf
                                <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                <select name="new_location_id" required style="font-size:12px; padding:4px 6px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                    @foreach($business_locations as $blId => $blName)
                                        @if((int) $blId !== (int) $sale->location_id)
                                            <option value="{{ $blId }}">{{ $blName }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                <input type="text" name="reason" placeholder="reason (optional)"
                                    style="flex:1; min-width:140px; font-size:12px; padding:4px 8px; border:1px solid #DFD2B3; border-radius:4px; background:#fff;">
                                <button type="submit" style="padding:5px 10px; background:#1F1B16; color:#fff; border:none; border-radius:4px; font-size:11px; font-weight:700; cursor:pointer;">Move to store</button>
                            </form>
                            @else
                                <div style="font-size:11px; color:#8A7C6A;">Payment method (cash↔card) can only be changed by Sarah, Jon, or Fatteen.</div>
                            @endif
                            <div style="font-size:11px; color:#8A7C6A;">Currently: {{ $saleDtLocal->format('M j · g:i a') }} · {{ $currentMethod ? strtoupper($currentMethod) : ($methods->count() > 1 ? 'split' : '-') }}</div>
                        </div>
                    </details>
                @endif

                @php $erpPairCands = $erp_only_pair_candidates[$sale->id] ?? []; @endphp
                @if(!empty($erpPairCands))
                    <div style="margin:0 16px 8px 16px; padding:8px 10px; background:#FDF2D7; border:1px dashed #D9B95C; border-radius:6px; font-size:12px;">
                        <div style="color:#7A5A12; font-weight:600; margin-bottom:4px;">Probable Clover match for this ERP-only sale:</div>
                        @foreach($erpPairCands as $pc)
                            @php
                                $pcDt = \Carbon\Carbon::createFromTimestamp($pc['ts'])->setTimezone('America/Los_Angeles');
                                $saleDay = \Carbon\Carbon::parse($sale->transaction_date)->setTimezone('America/Los_Angeles')->format('Y-m-d');
                                $pcLabel = $pcDt->format('Y-m-d') === $saleDay ? $pcDt->format('g:i a') : $pcDt->format('M j · g:i a');
                            @endphp
                            <div style="display:flex; gap:10px; padding:2px 0; color:#3A3128; align-items:center;">
                                <code style="background:#F7F1E3;border:1px solid #DFD2B3;border-radius:3px;padding:0 4px;font-size:11px;">{{ $pc['cp_id'] }}</code>
                                <span style="color:#5A5045;">{{ $pcLabel }}</span>
                                <span style="font-variant-numeric: tabular-nums;">${{ number_format($pc['amount'], 2) }}</span>
                                <span style="color:{{ $pc['why'] === 'LIKELY MATCH' ? '#1F5A2E' : '#7A5A12' }}; font-style:italic; font-weight:600;">{{ $pc['why'] }}</span>
                                <form method="POST" action="{{ route('pos.cloverManualMatch') }}" style="margin:0 0 0 auto;" onsubmit="return confirm('Manually pair this Clover charge with ERP #{{ $sale->invoice_no }}? It will show as a mismatch.');">
                                    @csrf
                                    <input type="hidden" name="clover_payment_id" value="{{ $pc['cp_db_id'] }}">
                                    <input type="hidden" name="transaction_id" value="{{ $sale->id }}">
                                    <button type="submit" style="padding:3px 10px; background:#1F1B16; color:#fff; border:none; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer;">↔ Match</button>
                                </form>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
        @empty
            <div class="rf-empty" style="background:#FFFFFF; border:1px dashed #DFD2B3; border-radius:10px; padding:18px; text-align:center; color:#8A7C6A; font-size:13px;">
                @if($discrepancy === 'mismatch')
                    No mismatches for this store on {{ $day_label }}.
                @elseif($discrepancy === 'no_clover')
                    Every {{ $colName }} sale paired to Clover.
                @elseif($discrepancy === 'no_erp')
                    No Clover-only orphans at {{ $colName }}.
                @elseif($discrepancy === 'any')
                    No discrepancies at {{ $colName }} on {{ $day_label }}.
                @else
                    No sales at {{ $colName }} on {{ $day_label }}.
                @endif
            </div>
        @endforelse
            </div>{{-- /rf-day-col --}}
        @endforeach
        </div>{{-- /rf-day-grid --}}
        @endif
        @endif {{-- /is_month_mode skip --}}
    </div>
</section>

<script>
(function () {
    // Client-side search over already-rendered cards - the page has no
    // pagination (full day/month in one load), so filtering in place is
    // instant and doesn't need a server round trip. Matches against
    // data-search, a lowercased blob of invoice/customer/cashier/store/
    // item text baked in per-card by the Blade loop above.
    var input = document.getElementById('rf-search');
    var baseCount = document.getElementById('rf-count-base');
    var searchCount = document.getElementById('rf-search-count');
    if (!input) return;

    function apply() {
        var needle = input.value.trim().toLowerCase();
        var cards = document.querySelectorAll('.rf-card');
        var shown = 0;

        cards.forEach(function (card) {
            var match = !needle || (card.dataset.search || '').indexOf(needle) !== -1;
            card.style.display = match ? '' : 'none';
            if (match) shown++;
        });

        document.querySelectorAll('.rf-day-col').forEach(function (col) {
            var visibleCards = col.querySelectorAll('.rf-card:not([style*="display: none"])');
            var empty = col.querySelector('.rf-day-col-empty-search');
            if (needle && visibleCards.length === 0) {
                if (!empty) {
                    empty = document.createElement('div');
                    empty.className = 'rf-day-empty rf-day-col-empty-search';
                    empty.style.marginTop = '0';
                    empty.textContent = 'No matches for "' + input.value.trim() + '" here.';
                    col.appendChild(empty);
                }
            } else if (empty) {
                empty.remove();
            }
        });

        if (needle) {
            searchCount.textContent = shown + ' match' + (shown === 1 ? '' : 'es') + ' for "' + input.value.trim() + '"';
            searchCount.style.display = '';
            baseCount.style.display = 'none';
        } else {
            searchCount.style.display = 'none';
            baseCount.style.display = '';
        }
    }

    input.addEventListener('input', apply);
})();
</script>

@endsection

{{-- Per-cashier reconciliation handlers (Sarah 2026-05-13: same POST
     endpoints that powered /reports/clover-eod-reconciliation, just
     wired up on this page too). POSTs land on the existing
     /reports/clover-eod/* routes so nothing on the server side moved.
     Must live in @section('javascript') so it renders AFTER jQuery; if
     inlined inside @section('content') the `$` symbol is undefined and
     none of the recon/notes/recat handlers bind. --}}
@section('javascript')
@if(!empty($employee_breakdown_by_day))
<script>
$(function () {
    // ✓ Reconciled checkbox on each per-cashier card.
    $('body').on('change', '.eod-loc-card .eod-recon-checkbox', function () {
        var $card = $(this).closest('.eod-loc-card');
        var $lbl = $card.find('.eod-recon-label');
        var $stamp = $card.find('.eod-recon-stamp, .eod-recon-notes-status').first();
        var $toggle = $card.find('.eod-recon-toggle');
        $lbl.text('Saving…');
        $.ajax({
            url: '/reports/clover-eod/mark-reconciled',
            method: 'POST',
            dataType: 'json',
            data: {
                _token: $('meta[name="csrf-token"]').attr('content'),
                day: $card.data('day'),
                location_id: $card.data('location-id'),
                employee_key: $card.data('employee-key') || ''
            }
        }).done(function (r) {
            if (!r.success) { $lbl.text('Mark reconciled'); alert(r.msg || 'Could not save.'); return; }
            if (r.reconciled) {
                $lbl.text('✓ Reconciled');
                $toggle.css('color', '#166534');
                $stamp.text('Reconciled' + (r.reconciled_by ? ' by ' + r.reconciled_by : '') + ' · ' + (r.reconciled_at || ''));
                $card.addClass('cc-collapsed');
            } else {
                $lbl.text('Mark reconciled');
                $toggle.css('color', '#374151');
                $stamp.text('');
                $card.removeClass('cc-collapsed');
            }
        }).fail(function () {
            $lbl.text('Mark reconciled');
            alert('Network error - try again.');
        });
    });

    // Click a collapsed card (except the checkbox label, which stops
    // propagation) to re-expand it.
    $('body').on('click', '.eod-loc-card.cc-collapsed', function () {
        $(this).removeClass('cc-collapsed');
    });

    // Notes - debounced autosave on input + immediate save on blur.
    (function () {
        var timers = new WeakMap();
        $('body').on('input', '.eod-loc-card .eod-recon-notes', function () {
            var el = this;
            var $status = $(el).siblings('.eod-recon-notes-status');
            $status.text('Typing…').css('color', '#9ca3af');
            if (timers.get(el)) clearTimeout(timers.get(el));
            timers.set(el, setTimeout(function () { saveNotes(el); }, 900));
        });
        $('body').on('blur', '.eod-loc-card .eod-recon-notes', function () {
            if (timers.get(this)) clearTimeout(timers.get(this));
            saveNotes(this);
        });
        function saveNotes(el) {
            var $el = $(el);
            var $card = $el.closest('.eod-loc-card');
            var $status = $el.siblings('.eod-recon-notes-status');
            $status.text('Saving…').css('color', '#9ca3af');
            $.ajax({
                url: '/reports/clover-eod/save-notes',
                method: 'POST',
                dataType: 'json',
                data: {
                    _token: $('meta[name="csrf-token"]').attr('content'),
                    day: $card.data('day'),
                    location_id: $card.data('location-id'),
                    employee_key: $card.data('employee-key') || '',
                    notes: $el.val()
                }
            }).done(function (r) {
                $status.text(r.success ? ('Saved ' + (r.saved_at || '')) : 'Save failed').css('color', r.success ? '#166534' : '#b91c1c');
            }).fail(function () {
                $status.text('Save failed - will retry on blur').css('color', '#b91c1c');
            });
        }
    })();

    // "→ in-store" reclassify button on Other-channels rows.
    $('body').on('click', '.cc-recat-btn', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $row = $(this).closest('.cc-recat-row');
        var $btn = $(this);
        var txnId = $row.data('txn-id');
        if (!txnId) return;
        if (!confirm('Move this sale back to in-store?\nIt will count toward the cashier\'s drawer math.')) return;
        $btn.prop('disabled', true).text('saving…');
        $.ajax({
            url: '/reports/clover-eod/recategorize-channel',
            method: 'POST',
            dataType: 'json',
            data: {
                _token: $('meta[name="csrf-token"]').attr('content'),
                transaction_id: txnId,
                channel: 'in_store'
            }
        }).done(function (r) {
            if (r.success) {
                $btn.text('✓ moved');
                setTimeout(function () { window.location.reload(); }, 600);
            } else {
                alert(r.msg || 'Could not save.');
                $btn.prop('disabled', false).text('→ in-store');
            }
        }).fail(function () {
            alert('Network error - try again.');
            $btn.prop('disabled', false).text('→ in-store');
        });
    });
});
</script>
@endif
@endsection
