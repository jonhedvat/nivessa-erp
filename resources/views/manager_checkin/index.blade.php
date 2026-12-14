@extends('layouts.app')
@section('title', 'Manager Check-ins')

@section('content')
@php
    $old = function ($k, $d = '') { return old($k, $d); };
    // Escape text, then turn each URL into a short named link chip instead
    // of a long raw address (Sarah 11/12: raw links made the page hard to read).
    $ciLinks = function ($t) {
        $names = [
            'pos/create' => 'Open POS', 'products/sealed-barcodes' => 'Sealed barcodes',
            'bug-fixes' => 'Bug Fixes', 'reports/barcode-misses' => 'Barcode misses',
            'reports/reorder' => 'Reorder report', 'website-orders' => 'Website Orders',
            'customer-pickups' => 'Customer Pickups',
        ];
        return preg_replace_callback('~(https?://[^\s<]*[^\s<.,;:)!?])~', function ($m) use ($names) {
            $url  = html_entity_decode($m[1]);
            $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
            if (strpos($url, 'github.com') !== false) {
                $label = 'See the fix';
            } elseif (isset($names[$path])) {
                $label = $names[$path];
            } else {
                $label = ucwords(str_replace(['-', '_', '/'], ' ', basename($path) ?: 'Open link'));
            }
            return '<a class="ci-chip" href="' . e($url) . '" target="_blank" rel="noopener">' . e($label) . '</a>';
        }, e($t));
    };
    // Answers that can turn into a task, and the "Make a task" link for them.
    $taskable = ['projects'];
    $taskLink = function ($r, $key, $label) use ($erpOwnerId) {
        $text  = trim((string) ($r[$key] ?? ''));
        $first = trim(strtok($text, "\n"));
        $owner = ($key === 'erp' && $erpOwnerId) ? $erpOwnerId : $r['employee_id'];
        return url('/tasks/create') . '?' . http_build_query([
            'prefill'     => 1,
            'title'       => mb_substr($first, 0, 150),
            'description' => $text . "\n\nFrom " . $r['manager_name'] . "'s check-in with " . $r['employee_name'] . ' on ' . $r['date'] . ' (' . $label . ').',
            'store'       => ($r['store'] ?? 'hw') === 'pico' ? 'pico' : 'hollywood',
            'assignees'   => [$owner],
        ]);
    };
@endphp
{{-- Cream / pastel-yellow look to match /pos/create and /manager-checklist. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap" media="print" onload="this.media='all'">
<noscript>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap">
</noscript>

<style>
.open-shell {
    --d-bg: #FAF6EE;
    --d-surface: #FFFFFF;
    --d-surface-2: #F7F1E3;
    --d-ink: #1F1B16;
    --d-ink-2: #5A5045;
    --d-ink-3: #8E8273;
    --d-line: #ECE3CF;
    --d-line-2: #DFD2B3;
    --d-accent: #FFF2B3;
    --d-accent-deep: #E8CF68;
    --d-accent-soft: #FFF9DB;
    --d-accent-text: #5A4410;
    --d-good: #2E7D32;
    --d-bad: #B3261E;
    --d-radius: 12px;
    --d-radius-sm: 10px;

    font-family: "Inter Tight", system-ui, sans-serif;
    color: var(--d-ink);
    -webkit-font-smoothing: antialiased;
    background: var(--d-bg);
    max-width: 820px;
    margin: 12px auto 48px;
    padding: 0 16px;
}
.open-shell *, .open-shell *::before, .open-shell *::after { box-sizing: border-box; }
.open-shell .open-header { margin: 12px 4px 16px; display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
.open-shell .open-header h1 { font-size: 26px; font-weight: 800; letter-spacing: -.01em; margin: 0; line-height: 1.2; }
.open-shell .open-header p { font-size: 14px; color: var(--d-ink-3); margin: 6px 0 0; line-height: 1.5; }
.open-shell .card {
    background: var(--d-surface); border: 1px solid var(--d-line);
    border-radius: var(--d-radius); box-shadow: 0 1px 2px rgba(31,27,22,.06);
    padding: 18px 20px; margin-bottom: 16px;
}
.open-shell .flash { border-radius: var(--d-radius-sm); padding: 12px 16px; margin-bottom: 16px; font-weight: 600; font-size: 14px; }
.open-shell .flash.ok { background: var(--d-accent-soft); border: 1px solid var(--d-accent-deep); color: var(--d-accent-text); }
.open-shell .flash.warn { background: #FBEAE5; border: 1px solid #E0A99B; color: #8A2C12; }
.open-shell .row2 { display: flex; gap: 12px; flex-wrap: wrap; }
.open-shell .row2 > div { flex: 1 1 220px; }
.open-shell label.q { display: block; font-weight: 800; font-size: 14px; margin: 14px 0 4px; }
.open-shell .hint { font-size: 12.5px; color: var(--d-ink-3); font-weight: 500; margin-left: 4px; }
.open-shell select, .open-shell input[type=date], .open-shell textarea {
    width: 100%; font: inherit; font-size: 14.5px; color: var(--d-ink);
    border: 1px solid var(--d-line-2); border-radius: var(--d-radius-sm);
    padding: 9px 11px; background: #fff;
}
.open-shell textarea { min-height: 64px; resize: vertical; }
.open-shell .pills { display: flex; gap: 8px; flex-wrap: wrap; }
.open-shell .pills input { position: absolute; opacity: 0; pointer-events: none; }
.open-shell .pills label {
    border: 1px solid var(--d-line-2); border-radius: 999px; padding: 8px 16px;
    font-weight: 700; font-size: 14px; cursor: pointer; background: #fff; margin: 0;
}
.open-shell .pills input:checked + label { background: var(--d-accent); border-color: var(--d-accent-deep); color: var(--d-accent-text); }
.open-shell .btn-save {
    margin-top: 18px; background: var(--d-ink); color: #fff; border: 0;
    border-radius: 999px; padding: 11px 22px; font: inherit; font-weight: 800; font-size: 15px; cursor: pointer;
}
.open-shell .list-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin: 24px 0 10px; }
.open-shell .list-head h3 { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: var(--d-ink-2); margin: 0; }
.open-shell .list-head select { width: auto; }
.open-shell .entry-top { display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: baseline; }
.open-shell .entry-name { font-weight: 800; font-size: 16px; }
.open-shell .entry-meta { font-size: 12.5px; color: var(--d-ink-3); font-weight: 600; }
.open-shell .rating { border-radius: 999px; padding: 3px 10px; font-size: 12.5px; font-weight: 800; background: var(--d-surface-2); }
.open-shell .rating.great { background: #E6F2E7; color: var(--d-good); }
.open-shell .rating.needs_work { background: #FBEAE8; color: var(--d-bad); }
.open-shell .ans { margin-top: 10px; font-size: 14px; line-height: 1.5; white-space: pre-wrap; }
.open-shell .ans b { display: block; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--d-ink-2); }
.open-shell .store-toggle { display: inline-flex; background: var(--d-surface-2); border: 1px solid var(--d-line-2); border-radius: 999px; padding: 4px; margin-bottom: 16px; }
.open-shell .store-toggle a {
    padding: 8px 22px; border-radius: 999px; font-weight: 800; font-size: 15px;
    color: var(--d-ink-2); text-decoration: none;
}
.open-shell .store-toggle a.on { background: var(--d-accent); color: var(--d-accent-text); box-shadow: 0 1px 2px rgba(31,27,22,.12); }
.open-shell .work { display: none; margin-top: 14px; background: var(--d-surface-2); border: 1px solid var(--d-line); border-radius: var(--d-radius-sm); padding: 12px 14px; font-size: 14px; }
.open-shell .work.show { display: block; }
.open-shell .ci-stats { display: none; margin-top: 14px; background: var(--d-surface-2); border: 1px solid var(--d-line); border-radius: var(--d-radius-sm); padding: 12px 14px; font-size: 14px; }
.open-shell .ci-stats.show { display: block; }
.open-shell .ci-stats h4 { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--d-ink-2); margin: 12px 0 6px; }
.open-shell .ci-stats h4:first-child { margin-top: 0; }
.open-shell .ci-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 8px; }
.open-shell .ci-tile { background: #fff; border: 1px solid var(--d-line); border-radius: 8px; padding: 8px 10px; }
.open-shell .ci-tile b { display: block; font-size: 20px; line-height: 1.2; }
.open-shell .ci-tile span { font-size: 12px; color: var(--d-ink-3); }
.open-shell .ci-shifts { max-height: 260px; overflow: auto; border: 1px solid var(--d-line); border-radius: 8px; background: #fff; }
.open-shell .ci-shifts table { width: 100%; border-collapse: collapse; font-size: 13px; }
.open-shell .ci-shifts th, .open-shell .ci-shifts td { padding: 5px 8px; border-bottom: 1px solid var(--d-line); text-align: left; white-space: nowrap; }
.open-shell .ci-shifts th { position: sticky; top: 0; background: var(--d-surface-2); font-size: 12px; }
.open-shell .ci-shifts td.n { text-align: right; }
.open-shell .ci-bar { display: inline-block; height: 8px; background: var(--d-ink-3); border-radius: 4px; vertical-align: middle; margin-left: 6px; opacity: .5; }
.open-shell .ci-stats ul { margin: 0; padding-left: 18px; }
.open-shell .ci-stats .st, .open-shell .ci-stats .none { font-size: 12px; color: var(--d-ink-3); font-weight: 600; }
.open-shell .ci-stats a { color: var(--d-ink); }
.open-shell .ci-tabs { display: flex; gap: 6px; margin-bottom: 10px; flex-wrap: wrap; }
.open-shell .ci-tabs button { border: 1px solid var(--d-line); background: #fff; border-radius: 999px; padding: 5px 12px; font-size: 13px; font-weight: 700; color: var(--d-ink-2); cursor: pointer; }
.open-shell .ci-tabs button.on { background: var(--d-ink); color: #fff; border-color: var(--d-ink); }
.open-shell .ci-stats .note { font-size: 12px; color: var(--d-ink-3); margin-top: 4px; }
.open-shell .work h4 { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--d-ink-2); margin: 8px 0 4px; }
.open-shell .work h4:first-child { margin-top: 0; }
.open-shell .work ul { margin: 0; padding-left: 18px; }
.open-shell .work li { margin: 2px 0; }
.open-shell .work a { color: var(--d-ink); }
.open-shell .work .st { font-size: 12px; color: var(--d-ink-3); font-weight: 600; }
.open-shell .work .none { color: var(--d-ink-3); }
.open-shell .mk-task { font-size: 12.5px; font-weight: 700; color: var(--d-accent-text); background: var(--d-accent-soft); border: 1px solid var(--d-accent-deep); border-radius: 999px; padding: 2px 10px; text-decoration: none; margin-left: 6px; white-space: nowrap; }
.open-shell .empty { color: var(--d-ink-3); font-size: 14px; }
.open-shell .ci-chip { display: inline-block; background: #E8F0F8; color: #13507a !important; border: 1px solid #1b6ca8; border-radius: 999px; padding: 1px 10px; font-size: 13px; font-weight: 700; text-decoration: none !important; white-space: nowrap; margin: 0 2px; }
.open-shell .ci-chip:hover { background: #d7e6f4; }
.open-shell .ci-sec { padding: 18px 20px; }
.open-shell .ci-sec-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 10px; }
.open-shell .ci-sec-head h2 { font-size: 17px; font-weight: 800; margin: 0; }
.open-shell .ci-sec-head .meta { font-size: 13px; color: #2B2620; font-weight: 600; }
.open-shell .ci-small-btn { background: #fff; border: 1px solid #E1D7C4; color: #1F1B16; border-radius: 999px; padding: 5px 14px; font: inherit; font-weight: 700; font-size: 13px; cursor: pointer; white-space: nowrap; }
.open-shell .jon-notes .body { font-size: 14.5px; line-height: 1.55; color: #1F1B16; }
.open-shell .jon-notes .body h4 { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: #2B2620; margin: 14px 0 4px; }
.open-shell .jon-notes .body h4:first-child { margin-top: 0; }
.open-shell .jon-notes .body ul { margin: 0; padding-left: 18px; }
.open-shell .jon-notes .body li { margin: 3px 0; }
.open-shell .jon-notes .body p { margin: 4px 0; }
.open-shell .jon-notes .jn-help { font-size: 13px; color: #2B2620; margin: 0 0 6px; }
.open-shell .jon-notes textarea { min-height: 260px; font-size: 14px; line-height: 1.5; }
.open-shell .jon-notes .jn-actions { display: flex; gap: 10px; align-items: center; margin-top: 10px; }
.open-shell .jon-notes .jn-actions .btn-save { margin-top: 0; }
.open-shell .upd-person { display: grid; grid-template-columns: 150px 1fr; gap: 12px; border-top: 1px solid var(--d-line); padding: 12px 0; }
.open-shell .upd-person:first-of-type { border-top: 0; padding-top: 4px; }
.open-shell .upd-person .who { font-weight: 800; font-size: 14.5px; padding-top: 2px; }
.open-shell .upd-item { display: flex; gap: 10px; align-items: flex-start; font-size: 14.5px; line-height: 1.5; padding: 3px 0; color: #1F1B16; }
.open-shell .upd-item .txt { flex: 1; }
.open-shell .upd-item .st { flex: 0 0 auto; font-size: 12px; font-weight: 800; border-radius: 999px; padding: 2px 9px; margin-top: 2px; white-space: nowrap; }
.open-shell .upd-item .st.todo { background: #FFF9DB; color: #5A4410; border: 1px solid #E8CF68; }
.open-shell .upd-item .st.done { background: #E6F2E7; color: #2E7D32; border: 1px solid #9CCB9F; }
.open-shell .upd-item.done .txt { color: #2B2620; }
.open-shell .upd-del { background: none; border: 0; color: #7A1F1F; font: inherit; font-size: 12.5px; font-weight: 700; cursor: pointer; padding: 0 0 0 6px; }
.open-shell .upd-add { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; padding-top: 12px; border-top: 1px solid var(--d-line); }
.open-shell .upd-add select { flex: 0 1 190px; }
.open-shell .upd-add input[type=text] { flex: 1 1 260px; font: inherit; font-size: 14.5px; border: 1px solid var(--d-line-2); border-radius: var(--d-radius-sm); padding: 9px 11px; }
.open-shell .upd-add .btn-save { margin-top: 0; padding: 9px 18px; font-size: 14px; }
.open-shell .share-box { margin-top: 14px; border: 1px solid #1b6ca8; background: #F3F8FC; border-radius: var(--d-radius-sm); padding: 12px 14px; display: none; }
.open-shell .share-box.show { display: block; }
.open-shell .share-box h4 { font-size: 12.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #13507a; margin: 0 0 6px; }
.open-shell .share-box label { display: flex; gap: 10px; align-items: flex-start; font-size: 14.5px; line-height: 1.45; font-weight: 500; margin: 6px 0; cursor: pointer; }
.open-shell .share-box input[type=checkbox] { width: 18px; height: 18px; margin-top: 2px; flex: 0 0 18px; }
.open-shell .shared-list { margin-top: 10px; font-size: 14px; }
.open-shell .shared-list b { display: block; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin-bottom: 2px; }
.open-shell .ci-added { display: flex; gap: 24px; align-items: flex-end; flex-wrap: wrap; }
.open-shell .ci-wk-tiles { display: flex; gap: 22px; flex-wrap: wrap; margin-bottom: 14px; }
.open-shell .ci-wk-tiles > div { min-width: 140px; }
.open-shell .ci-wk-tiles b { font-size: 26px; line-height: 1; }
.open-shell .ci-wk-tiles .up { color: #2E7D32; font-weight: 800; margin-left: 6px; font-size: 13px; }
.open-shell .ci-wk-tiles .down { color: #B3261E; font-weight: 800; margin-left: 6px; font-size: 13px; }
.open-shell .ci-wk-tiles .meta { font-size: 13px; color: #2B2620; margin-top: 4px; }
.open-shell .ci-wk h3 { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin: 16px 0 6px; }
.open-shell .ci-wk-tbl-wrap { overflow-x: auto; }
.open-shell .ci-wk table { width: 100%; border-collapse: collapse; font-size: 14px; }
.open-shell .ci-wk th { text-align: right; font-size: 12px; font-weight: 800; color: #2B2620; padding: 5px 8px; border-bottom: 1px solid var(--d-line); white-space: nowrap; }
.open-shell .ci-wk td { text-align: right; padding: 5px 8px; border-bottom: 1px solid var(--d-line); white-space: nowrap; }
.open-shell .ci-wk th:first-child, .open-shell .ci-wk td:first-child { text-align: left; white-space: normal; }
.open-shell .ci-wk td .up { color: #2E7D32; font-weight: 700; }
.open-shell .ci-wk td .down { color: #B3261E; font-weight: 700; }
.open-shell .ci-wk .bad { color: #B3261E; font-weight: 800; }
.open-shell .ci-wk .fmt-row { cursor: pointer; font-weight: 700; }
.open-shell .ci-wk .fmt-row .tw { display: inline-block; width: 12px; color: #8E8273; transition: transform .15s; }
.open-shell .ci-wk .fmt-row.open .tw { transform: rotate(90deg); }
.open-shell .ci-wk .sub-row { display: none; background: #FBF8F1; font-size: 13.5px; }
.open-shell .ci-wk .sub-row td:first-child { padding-left: 26px; }
.open-shell .ci-wk ul.miss { margin: 4px 0 0 18px; padding: 0; font-size: 13.5px; }
.open-shell .ci-added b { font-size: 30px; line-height: 1; }
.open-shell .ci-added .up { color: #2E7D32; font-weight: 800; margin-left: 6px; }
.open-shell .ci-added .down { color: #B3261E; font-weight: 800; margin-left: 6px; }
.open-shell .ci-added .meta { font-size: 13px; color: #2B2620; margin-top: 4px; max-width: 320px; }
.open-shell .ci-weeks { display: flex; gap: 6px; align-items: flex-end; }
.open-shell .ci-weeks .wk { display: flex; flex-direction: column; align-items: center; width: 44px; font-size: 11px; color: #2B2620; }
.open-shell .ci-weeks .wk i { display: block; width: 26px; background: #9BB8D3; border-radius: 3px 3px 0 0; margin: 2px 0; }
.open-shell .ci-weeks .wk.cur i { background: #1b6ca8; }
.open-shell .ci-weeks .v { font-weight: 700; }
.open-shell .ci-sec-card { background: #fff; border: 1px solid var(--d-line); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; }
.open-shell .ci-sec-card .t { font-weight: 800; font-size: 15px; }
.open-shell .ci-sec-card .w { font-size: 12px; color: #2B2620; }
.open-shell .ci-sec-card ul { margin-top: 6px; }
.open-shell .ci-sec-card .up { color: #2E7D32; font-weight: 700; }
.open-shell .ci-sec-card .down { color: #B3261E; font-weight: 700; }
@media (max-width: 600px) { .open-shell .upd-person { grid-template-columns: 1fr; gap: 4px; } }
/* Readable text and light-blue selected pills (Sarah's ERP rules). */
.open-shell .open-header p, .open-shell .hint, .open-shell .entry-meta, .open-shell .empty, .open-shell .work .st { color: #2B2620 !important; }
.open-shell .store-toggle a { color: #1F1B16 !important; }
.open-shell .store-toggle a.on { background: #E8F0F8; color: #13507a !important; box-shadow: inset 0 0 0 1px #1b6ca8; }
.open-shell .pills input:checked + label { background: #E8F0F8; border-color: #1b6ca8; color: #13507a; }
</style>

<div class="open-shell">
    <div class="open-header">
        <div>
            <h1>Manager Check-ins</h1>
            <p>This is their time, not a review. Ask what they are working on, listen to their ideas, and find out what would make their job easier. Write it down here so Jon sees what each person is contributing. Takes about 2 minutes.</p>
            <p>You can approve shift swaps and change or assign tasks yourself, no need to check with Jon.</p>
            <p>Last week's sales and hours for each person: <a href="{{ url('/reports/employee-leaderboard') }}?period=last_week" target="_blank">Daily Store Dashboard</a></p>
        </div>
        @include('partials.pin_button', ['pinUrl' => url('/manager-checkins'), 'pinLabel' => 'Manager Check-ins'])
    </div>

    @if(session('status') && !empty(session('status')['msg']))
        <div class="flash {{ (session('status')['success'] ?? 1) ? 'ok' : 'warn' }}">{{ session('status')['msg'] }}</div>
    @endif

    <div class="store-toggle">
        @foreach($stores as $key => $label)
            <a href="{{ url('/manager-checkins') . '?store=' . $key }}" class="{{ $store === $key ? 'on' : '' }}">{{ $label }}</a>
        @endforeach
    </div>

    @if($storeWeek || $orderMisses)
        @php
            $wk = $storeWeek;
            $chg = function ($now, $prev, $money = false) {
                $d = $now - $prev;
                if (!$prev && !$now) return '';
                $txt = ($money ? '$' . number_format(abs($d)) : number_format(abs($d))) . ($prev > 0 ? ' (' . number_format(abs($d) / $prev * 100) . '%)' : '');
                return '<span class="' . ($d >= 0 ? 'up' : 'down') . '">' . ($d >= 0 ? '&#9650; ' : '&#9660; ') . $txt . '</span>';
            };
            // Fewer misses = good, so the arrow color flips.
            $chgBad = function ($now, $prev) {
                $d = $now - $prev;
                if (!$d) return '';
                return '<span class="' . ($d > 0 ? 'down' : 'up') . '">' . ($d > 0 ? '&#9650; ' : '&#9660; ') . number_format(abs($d)) . '</span>';
            };
            $om = $orderMisses;
        @endphp
        <div class="card ci-sec ci-wk">
            <div class="ci-sec-head"><h2>{{ $stores[$store] }} this week</h2>@if($wk)<span class="meta">{{ $wk['from'] }} to {{ $wk['to'] }}, vs the 7 days before</span>@endif</div>
            <div class="ci-wk-tiles">
                @if($wk)
                    <div><b>${{ number_format($wk['amt']) }}</b>{!! $chg($wk['amt'], $wk['amt_prev'], true) !!}
                        <div class="meta">store sales. Week before: ${{ number_format($wk['amt_prev']) }}</div></div>
                    <div><b>{{ number_format($wk['units']) }}</b>{!! $chg($wk['units'], $wk['units_prev']) !!}
                        <div class="meta">items sold in {{ number_format($wk['sales']) }} sales. Week before: {{ number_format($wk['units_prev']) }}</div></div>
                    <div><b>{{ number_format($wk['added']) }}</b>
                        <div class="meta">barcoded this week, {{ number_format($wk['added_sold']) }} of them already sold{{ $wk['added'] > 0 ? ' (' . round(min($wk['added_sold'], $wk['added']) / $wk['added'] * 100) . '% conversion)' : '' }}</div></div>
                @endif
                @if($om)
                    <div><b class="{{ $om['discogs_cancelled'] ? 'bad' : '' }}">{{ number_format($om['discogs_cancelled']) }}</b>{!! $chgBad($om['discogs_cancelled'], $om['discogs_cancelled_prev']) !!}
                        <div class="meta">Discogs orders cancelled. Week before: {{ number_format($om['discogs_cancelled_prev']) }}</div></div>
                    <div><b class="{{ $om['cant_find'] ? 'bad' : '' }}">{{ number_format($om['cant_find']) }}</b>{!! $chgBad($om['cant_find'], $om['cant_find_prev']) !!}
                        <div class="meta">website orders "Can't Find". Week before: {{ number_format($om['cant_find_prev']) }}</div></div>
                @endif
            </div>

            @if($wk && $wk['formats'])
                <h3>What sold, by format <span class="meta" style="text-transform:none;letter-spacing:0;font-weight:600;">tap a format to see its genres</span></h3>
                <div class="ci-wk-tbl-wrap"><table>
                    <tr><th>Format</th><th>Sold</th><th>Sales $</th><th>vs week before</th><th>Barcoded this week</th><th>Of those, sold</th><th>Conversion</th></tr>
                    @foreach($wk['formats'] as $fi => $f)
                        <tr class="fmt-row" data-fmt="{{ $fi }}"><td><span class="tw">&#9656;</span> {{ $f['label'] }}</td><td>{{ number_format($f['sold']) }}</td><td>${{ number_format($f['amt']) }}</td>
                            <td>{!! $chg($f['amt'], $f['amt_prev'], true) ?: '&ndash;' !!}</td>
                            <td>{{ number_format($f['added']) }}</td><td>{{ number_format($f['added_sold']) }}</td><td>{{ isset($f['conv']) && $f['conv'] !== null ? $f['conv'] . '%' : '–' }}</td></tr>
                        @foreach(($f['subs'] ?? []) as $g)
                            <tr class="sub-row" data-sub="{{ $fi }}"><td>{{ $g['label'] }}</td><td>{{ number_format($g['sold']) }}</td><td>${{ number_format($g['amt']) }}</td>
                                <td>{!! $chg($g['amt'], $g['amt_prev'], true) ?: '&ndash;' !!}</td>
                                <td>{{ number_format($g['added']) }}</td><td>{{ number_format($g['added_sold']) }}</td><td>{{ $g['conv'] !== null ? $g['conv'] . '%' : '–' }}</td></tr>
                        @endforeach
                    @endforeach
                </table></div>
                <script>
                document.querySelectorAll('.ci-wk .fmt-row').forEach(function (r) {
                    r.addEventListener('click', function () {
                        var open = r.classList.toggle('open');
                        document.querySelectorAll('.ci-wk .sub-row[data-sub="' + r.dataset.fmt + '"]').forEach(function (x) { x.style.display = open ? 'table-row' : 'none'; });
                    });
                });
                </script>
            @endif

            @if($wk && $wk['sections'])
                <h3>By section</h3>
                <div class="ci-wk-tbl-wrap"><table>
                    <tr><th>Section</th><th>Sold</th><th>Sales $</th><th>vs week before</th><th>Barcoded this week</th><th>Of those, sold</th><th>Conversion</th></tr>
                    @foreach($wk['sections'] as $sx)
                        <tr><td>{{ $sx['name'] }}</td><td>{{ number_format($sx['sold']) }}</td><td>${{ number_format($sx['amt']) }}</td>
                            <td>{!! $chg($sx['sold'], $sx['sold_prev']) ?: '&ndash;' !!}</td>
                            <td>{{ number_format($sx['added']) }}</td><td>{{ number_format($sx['added_sold']) }}</td><td>{{ isset($sx['conv']) && $sx['conv'] !== null ? $sx['conv'] . '%' : '–' }}</td></tr>
                    @endforeach
                </table></div>
            @elseif($wk)
                <p class="meta" style="margin-top:10px;">No sections set up for {{ $stores[$store] }} yet. Add them on the Manager Dashboard to see each section here.</p>
            @endif

            @if($om && ($om['discogs_list'] || $om['cant_find_list']))
                @if($om['discogs_list'])
                    <h3>Discogs cancelled ({{ implode(', ', array_map(function ($k, $v) { return $k . ' ' . $v; }, array_keys($om['discogs_reasons']), $om['discogs_reasons'])) }})</h3>
                    <ul class="miss">
                        @foreach($om['discogs_list'] as $m)
                            <li>{{ date('m/d', strtotime($m['date'])) }} #{{ $m['order'] }}: {{ implode(', ', array_filter($m['items'])) ?: 'item' }} <span class="meta">({{ $m['reason'] }})</span></li>
                        @endforeach
                    </ul>
                @endif
                @if($om['cant_find_list'])
                    <h3>Website "Can't Find"</h3>
                    <ul class="miss">
                        @foreach($om['cant_find_list'] as $m)
                            <li>{{ date('m/d', strtotime($m['date'])) }} #{{ $m['order'] }}: {{ implode(', ', array_filter($m['items'])) ?: 'item' }}</li>
                        @endforeach
                    </ul>
                @endif
            @endif
            <p class="meta" style="margin-top:10px;">Sales = this store's register, returns taken off. Barcoded = items added to the ERP at this store. Conversion = of the items barcoded this week, the share that already sold. Cancelled and Can't Find count orders placed in each week, by the store the item pulls from.</p>
        </div>
    @endif

    @if($storeAdded)
        @php
            $sa = $storeAdded;
            $lc = $sa['last_checkin'] ?? null;
            $cmp = $lc ? $lc['items'] : $sa['prev7'];
            $diff = $sa['last7'] - $cmp;
            $maxWk = max(1, max(array_column($sa['weeks'], 'items')));
        @endphp
        <div class="card ci-sec">
            <div class="ci-sec-head"><h2>Items {{ $stores[$store] }} added to the ERP</h2></div>
            <div class="ci-added">
                <div><b>{{ number_format($sa['last7']) }}</b>
                    @if($cmp > 0 || $sa['last7'] > 0)
                        <span class="{{ $diff >= 0 ? 'up' : 'down' }}">{!! $diff >= 0 ? '&#9650;' : '&#9660;' !!} {{ number_format(abs($diff)) }}{{ $cmp > 0 ? ' (' . number_format(abs($diff) / $cmp * 100) . '%)' : '' }}</span>
                    @endif
                    <div class="meta">in the last 7 days, whole store. {{ $lc ? 'Last check-in (' . date('m/d', strtotime($lc['date'])) . '): ' . number_format($lc['items']) . ' in its 7 days.' : 'The 7 days before: ' . number_format($sa['prev7']) . '.' }}</div>
                </div>
                <div class="ci-weeks" title="Items added per week (Mon to Sun)">
                    @foreach($sa['weeks'] as $w)
                        <div class="wk {{ $w['current'] ? 'cur' : '' }}"><span class="v">{{ number_format($w['items']) }}</span><i style="height:{{ max(2, round($w['items'] / $maxWk * 46)) }}px"></i><span class="d">{{ $w['week'] }}</span></div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    @if($showNotes)
        @php
            $notesText = $jonNotes['text'] ?? '';
            // Render the plain text: ALL CAPS lines = section headings,
            // "- " lines = bullets, bare links clickable. Escaped first.
            $linkify = $ciLinks;
            $notesHtml = '';
            $inList = false;
            foreach (preg_split('/\r?\n/', $notesText) as $line) {
                $line = trim($line);
                $isItem = strpos($line, '- ') === 0;
                if ($inList && !$isItem) { $notesHtml .= '</ul>'; $inList = false; }
                if ($line === '') { continue; }
                if ($isItem) {
                    if (!$inList) { $notesHtml .= '<ul>'; $inList = true; }
                    $notesHtml .= '<li>' . $linkify(substr($line, 2)) . '</li>';
                } elseif (preg_match('/[A-Z]/', $line) && strtoupper($line) === $line) {
                    $notesHtml .= '<h4>' . e(ucfirst(strtolower(rtrim($line, ':')))) . '</h4>';
                } else {
                    $notesHtml .= '<p>' . $linkify($line) . '</p>';
                }
            }
            if ($inList) { $notesHtml .= '</ul>'; }
            $hasNotes = trim($notesText) !== '';
        @endphp
        <div class="card ci-sec jon-notes" id="jon-notes">
            <div class="ci-sec-head">
                <h2>Jon's 1:1 with {{ $notesManager }} @if($oneOnOneTime)<span class="meta" style="font-weight:700;">{{ $oneOnOneTime }}</span>@endif</h2>
                <div>
                    @if(!empty($jonNotes['updated_at']))<span class="meta">Updated {{ date('m/d/y', strtotime($jonNotes['updated_at'])) }}</span>@endif
                    @if($isAdmin)
                        <button type="button" class="ci-small-btn" id="jn-edit-btn" style="margin-left:8px;">{{ $hasNotes ? 'Edit' : 'Add notes' }}</button>
                    @endif
                </div>
            </div>
            <div class="body" id="jn-view">
                @if($hasNotes)
                    {!! $notesHtml !!}
                @else
                    <p class="empty">No notes yet.</p>
                @endif
            </div>
            @if($isAdmin)
                <form method="POST" action="{{ url('/manager-checkins/notes') }}" id="jn-form" style="display:none;">
                    {{ csrf_field() }}
                    <input type="hidden" name="store" value="{{ $store }}">
                    <p class="jn-help">Headings in CAPITALS, bullets start with "- ", links can be pasted as they are.</p>
                    <textarea name="notes" placeholder="Notes for {{ $notesManager }}">{{ $notesText }}</textarea>
                    <div class="jn-actions">
                        <button type="submit" class="btn-save">Save notes</button>
                        <button type="button" class="ci-small-btn" id="jn-cancel">Cancel</button>
                    </div>
                </form>
                <script>
                (function () {
                    var btn = document.getElementById('jn-edit-btn'),
                        form = document.getElementById('jn-form'),
                        view = document.getElementById('jn-view'),
                        cancel = document.getElementById('jn-cancel');
                    if (!btn || !form) return;
                    function show(edit) {
                        form.style.display = edit ? '' : 'none';
                        view.style.display = edit ? 'none' : '';
                        btn.style.display = edit ? 'none' : '';
                        if (edit) form.querySelector('textarea').focus();
                    }
                    btn.addEventListener('click', function () { show(true); });
                    cancel.addEventListener('click', function () { show(false); });
                })();
                </script>
            @endif
        </div>
    @endif

    @if($showNotes)
        <div class="card ci-sec" id="ci-1on1">
            <div class="ci-sec-head">
                <h2>Past 1:1s with {{ $notesManager }}</h2>
                @if($isAdmin)
                    <button type="button" class="ci-small-btn" id="oo-add-btn">Log a 1:1</button>
                @endif
            </div>
            @if($isAdmin)
                <form method="POST" action="{{ url('/manager-checkins/one-on-one') }}" id="oo-form" style="display:none;margin-bottom:12px;">
                    {{ csrf_field() }}
                    <input type="hidden" name="store" value="{{ $store }}">
                    <div class="row2">
                        <div style="flex:0 1 200px;">
                            <label class="q" for="oo-date">Date</label>
                            <input type="date" name="date" id="oo-date" value="{{ date('Y-m-d') }}" required>
                        </div>
                    </div>
                    <label class="q" for="oo-text">What you talked about and decided</label>
                    <textarea name="text" id="oo-text" maxlength="5000" required style="min-height:120px;"></textarea>
                    <button type="submit" class="btn-save">Save 1:1</button>
                </form>
                <script>
                (function () {
                    var b = document.getElementById('oo-add-btn'), f = document.getElementById('oo-form');
                    if (b && f) b.addEventListener('click', function () { f.style.display = ''; b.style.display = 'none'; document.getElementById('oo-text').focus(); });
                })();
                </script>
            @endif
            @forelse($oneOnOnes as $o)
                <div class="upd-person">
                    <div class="who">{{ date('m/d/y', strtotime($o['date'])) }} @if(!empty($o['created_at'])) <span style="font-weight:600;">(saved {{ date('m/d/y g:i A', strtotime($o['created_at'])) }})</span> @endif</div>
                    <div class="ans" style="margin-top:0;">{!! $ciLinks($o['text']) !!}</div>
                </div>
            @empty
                <p class="empty">No 1:1s logged yet.</p>
            @endforelse
        </div>
    @endif

    @php
        $linkifyUpd = $ciLinks;
        $updByPerson = [];
        foreach ($updates as $u) { $updByPerson[$u['employee_name']][] = $u; }
        ksort($updByPerson);
    @endphp
    @if($isAdmin || !empty($updates))
    <div class="card ci-sec upd-card" id="ci-updates">
        <div class="ci-sec-head">
            <h2>Share at each person's next check-in</h2>
        </div>
        @forelse($updByPerson as $name => $list)
            <div class="upd-person">
                <div class="who">{{ $name }}</div>
                <div>
                    @foreach($list as $u)
                        <div class="upd-item {{ !empty($u['shared_at']) ? 'done' : '' }}">
                            @if(!empty($u['shared_at']))
                                <span class="st done">Shared {{ date('m/d/y', strtotime($u['shared_at'])) }}</span>
                            @else
                                <span class="st todo">To share</span>
                            @endif
                            <span class="txt">{!! $linkifyUpd($u['text']) !!}
                                @if($isAdmin)
                                    <form method="POST" action="{{ url('/manager-checkins/updates/delete') }}" style="display:inline;">
                                        {{ csrf_field() }}
                                        <input type="hidden" name="store" value="{{ $store }}">
                                        <input type="hidden" name="id" value="{{ $u['id'] }}">
                                        <button type="submit" class="upd-del" title="Remove this update">Remove</button>
                                    </form>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @empty
            <p class="empty">Nothing to share yet.</p>
        @endforelse
        @if($isAdmin)
            <form method="POST" action="{{ url('/manager-checkins/updates') }}" class="upd-add">
                {{ csrf_field() }}
                <input type="hidden" name="store" value="{{ $store }}">
                <select name="employee_id" required>
                    <option value="">Pick someone</option>
                    @foreach($employees as $e)
                        <option value="{{ $e->id }}">{{ trim($e->first_name . ' ' . $e->last_name) }}</option>
                    @endforeach
                </select>
                <input type="text" name="text" maxlength="1000" placeholder="Update to share, for example: The bag fee glitch is fixed" required>
                <button type="submit" class="btn-save">Add</button>
            </form>
        @endif
    </div>
    @endif

    <form method="POST" action="{{ url('/manager-checkins') }}" class="card">
        {{ csrf_field() }}
        <input type="hidden" name="store" value="{{ $store }}">
        <div class="row2">
            <div>
                <label class="q" for="ci-employee">Employee</label>
                <select name="employee_id" id="ci-employee" required>
                    <option value="">Pick someone</option>
                    @foreach($employees as $e)
                        <option value="{{ $e->id }}" {{ (string) $old('employee_id') === (string) $e->id ? 'selected' : '' }}>{{ trim($e->first_name . ' ' . $e->last_name) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="q" for="ci-date">Date</label>
                <input type="date" name="date" id="ci-date" value="{{ $old('date', date('Y-m-d')) }}" required>
            </div>
        </div>

        <div class="work" id="ci-work"></div>
        <div class="ci-stats" id="ci-stats"></div>

        <div class="share-box" id="ci-share">
            <h4>Tell them, then tick what you shared</h4>
            <div id="ci-share-list"></div>
        </div>

        <label class="q">How is their week going?</label>
        <div class="pills">
            @foreach($ratings as $key => $label)
                <input type="radio" name="rating" id="ci-r-{{ $key }}" value="{{ $key }}" {{ $old('rating') === $key ? 'checked' : '' }} required>
                <label for="ci-r-{{ $key }}">{{ $label }}</label>
            @endforeach
        </div>

        @foreach($questions as $key => $q)
            <label class="q" for="ci-{{ $key }}">{{ $q[0] }} <span class="hint">{{ $q[1] }}</span>
                @if(in_array($key, $taskable, true))
                    <a href="#" class="mk-task js-mk-task" data-key="{{ $key }}" data-label="{{ $q[0] }}">Make a task</a>
                @endif
            </label>
            <textarea name="{{ $key }}" id="ci-{{ $key }}" maxlength="2000">{{ $old($key) }}</textarea>
        @endforeach

        <button type="submit" class="btn-save">Save check-in</button>
    </form>

    <div class="list-head">
        <h3>{{ $stores[$store] }} - {{ $isAdmin ? 'all check-ins' : 'your check-ins' }} ({{ count($rows) }})</h3>
        <form method="GET" action="{{ url('/manager-checkins') }}">
            <input type="hidden" name="store" value="{{ $store }}">
            <select name="employee_id" onchange="this.form.submit()">
                <option value="">Everyone</option>
                @foreach($employees as $e)
                    <option value="{{ $e->id }}" {{ $filterEmployee === (int) $e->id ? 'selected' : '' }}>{{ trim($e->first_name . ' ' . $e->last_name) }}</option>
                @endforeach
            </select>
        </form>
    </div>

    @forelse($rows as $r)
        <div class="card">
            <div class="entry-top">
                <div>
                    <span class="entry-name">{{ $r['employee_name'] }}</span>
                    <span class="rating {{ $r['rating'] }}">{{ $ratings[$r['rating']] ?? $r['rating'] }}</span>
                </div>
                <div class="entry-meta">{{ \Carbon\Carbon::parse($r['date'])->format('m/d/y') }} - by {{ $r['manager_name'] }} @if(!empty($r['created_at'])) - saved {{ \Carbon\Carbon::parse($r['created_at'])->format('m/d/y g:i A') }} @endif
                    @if($isAdmin)
                        <form method="POST" action="{{ url('/manager-checkins/delete') }}" style="display:inline;" onsubmit="return window.confirm('Delete this check-in?');">
                            {{ csrf_field() }}
                            <input type="hidden" name="store" value="{{ $store }}">
                            <input type="hidden" name="id" value="{{ $r['id'] }}">
                            <button type="submit" class="upd-del">Delete</button>
                        </form>
                    @endif
                </div>
            </div>
            {{-- 'notes' was dropped from the form 2026-09-28; still shown on older entries. --}}
            @if(isset($r['store_added_7d']) && $r['store_added_7d'] !== null)
                <div class="entry-meta" style="margin-top:4px;">Store added {{ number_format($r['store_added_7d']) }} items to the ERP in the 7 days up to this check-in</div>
            @endif
            @if(!empty($sharedByCheckin[$r['id']]))
                <div class="shared-list"><b>Updates shared</b>
                    @foreach($sharedByCheckin[$r['id']] as $t)
                        <div class="upd-item done"><span class="st done">Shared</span><span class="txt">{!! $linkifyUpd($t) !!}</span></div>
                    @endforeach
                </div>
            @endif
            @foreach($questions + ['notes' => ['Anything else for Jon', '']] as $key => $q)
                @if(!empty($r[$key]))
                    <div class="ans"><b>{{ $q[0] }} @if(in_array($key, $taskable, true))<a class="mk-task" href="{{ $taskLink($r, $key, $q[0]) }}" target="_blank" rel="noopener">Make a task</a>@endif</b>{{ $r[$key] }}</div>
                @endif
            @endforeach
        </div>
    @empty
        <p class="empty">No check-ins yet.</p>
    @endforelse
</div>
<script>
(function () {
    var work = @json($work);
    var sel = document.getElementById('ci-employee');
    var box = document.getElementById('ci-work');
    var labels = { not_started: 'not started', in_progress: 'in progress', complete: 'done' };
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function list(items) {
        if (!items.length) { return '<div class="none">None</div>'; }
        return '<ul>' + items.map(function (i) {
            return '<li><a href="' + i.url + '" target="_blank" rel="noopener">' + esc(i.title) + '</a> <span class="st">' + (i.project ? 'project, ' : '') + (labels[i.status] || i.status) + '</span></li>';
        }).join('') + '</ul>';
    }
    function render() {
        var w = work[sel.value];
        if (!w) { box.className = 'work'; box.innerHTML = ''; return; }
        box.innerHTML = '<h4>Their projects</h4>' + list(w.projects)
            + '<h4>Open tasks</h4>' + list(w.tasks)
            + '<h4>Done in the last 2 weeks</h4>' + list(w.done);
        box.className = 'work show';
    }
    sel.addEventListener('change', render);
    render();

    // Their numbers: shifts, items priced + value, sold, per-shift history, tasks done.
    var statsBox = document.getElementById('ci-stats');
    var statsUrl = @json(url('/manager-checkins/stats'));
    var statsReq = 0;
    function money(v) { return '$' + Math.round(v || 0).toLocaleString(); }
    function num(v) { return (v || 0).toLocaleString(); }
    function tile(big, small) { return '<div class="ci-tile"><b>' + big + '</b><span>' + small + '</span></div>'; }
    function renderStats() {
        var id = sel.value, req = ++statsReq;
        if (!id) { statsBox.className = 'ci-stats'; statsBox.innerHTML = ''; return; }
        statsBox.className = 'ci-stats show';
        statsBox.innerHTML = '<div class="note">Loading their numbers…</div>';
        fetch(statsUrl + '?employee_id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (req !== statsReq) { return; }
                if (d.error) { statsBox.innerHTML = '<div class="note">' + esc(d.error) + '</div>'; return; }
                statsData = d;
                drawStats();
            })
            .catch(function () { if (req === statsReq) { statsBox.innerHTML = '<div class="note">Could not load their numbers.</div>'; } });
    }
    var statsData = null, statsTab = 'two';
    function shiftTable(rows, clean) {
        if (!rows.length) { return '<div class="none">No shifts on record</div>'; }
        var k = clean ? 'items_x' : 'items', kv = clean ? 'value_x' : 'value';
        var max = Math.max.apply(null, rows.map(function (s) { return s[k]; }).concat([1]));
        return '<div class="ci-shifts"><table><thead><tr><th>Shift</th><th>Store</th><th>Hrs</th><th>Items</th><th>Value</th></tr></thead><tbody>'
            + rows.map(function (s) {
                return '<tr><td>' + esc(s.date) + (s.source === 'scheduled' ? ' <span class="st">Sling</span>' : '') + (s.open ? ' <span class="st">on now</span>' : '') + '</td>'
                    + '<td>' + esc(s.where || '') + '</td><td class="n">' + s.hours + '</td>'
                    + '<td class="n">' + s[k] + '<span class="ci-bar" style="width:' + Math.round(s[k] / max * 60) + 'px"></span></td>'
                    + '<td class="n">' + money(s[kv]) + '</td></tr>';
            }).join('') + '</tbody></table></div>';
    }
    function sectionsHtml(list) {
        if (!list.length) {
            return '<h4>Their sections</h4><div class="none">Not on a section yet. Assign one on the <a href="' + @json(url('/manager-dashboard')) + '#md-sections" target="_blank">Manager Dashboard</a>.</div>';
        }
        return '<h4>Their sections: tell them how it is doing and what it needs</h4>' + list.map(function (s) {
            var x = s.stats;
            var h = '<div class="ci-sec-card"><div class="t">' + esc(s.name) + ' <span class="st">' + esc(s.store) + '</span></div><div class="w">' + esc(s.what) + '</div>';
            if (!x) { return h + '<div class="note">Could not load its numbers.</div></div>'; }
            var diff = x.sold - x.sold_prev;
            var arrow = x.sold_prev > 0 || x.sold > 0 ? ' <span class="' + (diff >= 0 ? 'up' : 'down') + '">' + (diff >= 0 ? '&#9650; ' : '&#9660; ') + Math.abs(diff) + ' vs the 4 weeks before</span>' : '';
            h += '<div class="ci-tiles" style="margin-top:8px">'
                + tile(num(x.sold) + '', 'sold in 4 weeks (' + money(x.sold_amt) + ')')
                + tile(num(x.added), 'added in 4 weeks')
                + tile(num(x.on_hand), 'on hand (' + money(x.on_hand_value) + ')')
                + tile(x.weeks_left === null ? '-' : x.weeks_left, 'weeks of stock left')
                + '</div>';
            if (arrow) { h += '<div class="note" style="margin-top:6px">Sales' + arrow + '</div>'; }
            h += '<ul>' + x.needs.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>';
            if (x.genres && x.genres.length > 1) {
                h += '<div class="note">By genre (sold 4 wks / on hand): ' + x.genres.slice(0, 8).map(function (g) { return esc(g.label) + ' ' + g.sold + '/' + g.on_hand; }).join(', ') + '</div>';
            }
            return h + '</div>';
        }).join('');
    }
    function drawStats() {
        var d = statsData;
        if (!d) { return; }
        var h = sectionsHtml(d.sections || []);
        var tabs = [['week', 'This past week'], ['two', 'Last 2 weeks'], ['all', 'Since they started']];
        h += '<div class="ci-tabs">' + tabs.map(function (t) {
            return '<button type="button" data-tab="' + t[0] + '" class="' + (statsTab === t[0] ? 'on' : '') + '">' + t[1] + '</button>';
        }).join('') + '</div>';
        if (statsTab === 'week') {
            var w = d.week;
            h += '<div class="ci-tiles">'
                + tile(num(w.clocked), 'shifts clocked in' + (w.scheduled ? ' (' + w.scheduled + ' on Sling)' : ''))
                + tile(num(w.items), 'items priced')
                + tile(money(w.value), 'value of items priced')
                + '</div><h4>Items priced per shift</h4>'
                + shiftTable(d.shifts.filter(function (s) { return s.recent && s.week; }), false);
        } else if (statsTab === 'two') {
            var t = d.two_weeks;
            var pct = t.items ? Math.round(t.sold_items / t.items * 100) : 0;
            h += '<div class="ci-tiles">'
                + tile(num(t.clocked), 'shifts clocked in' + (t.scheduled ? ' (' + t.scheduled + ' on Sling)' : ''))
                + tile(num(t.items), 'items priced')
                + tile(money(t.value), 'value of items priced')
                + tile(num(t.sold_items) + ' <small style="font-size:13px;font-weight:600">(' + pct + '%)</small>', 'of those sold already')
                + tile(money(t.sold_value), 'sold for (' + num(t.sold_units) + ' copies)')
                + tile(t.per_shift === null ? '-' : t.per_shift, 'items priced per shift')
                + '</div><div class="note">Not counted: sealed vinyl, sealed CDs, sealed cassettes, and Rockoff shirts/posters'
                + (t.excluded ? ' (' + num(t.excluded) + ' items left out)' : '') + '.</div>'
                + '<h4>Items priced per shift</h4>'
                + shiftTable(d.shifts.filter(function (s) { return s.recent; }), true);
        } else {
            var a = d.all;
            var soldPct = a.items ? Math.round(a.sold_items / a.items * 100) : 0;
            h += '<div class="ci-tiles">'
                + tile(num(a.shifts), 'shifts worked' + (d.first_day ? ' since ' + d.first_day : ''))
                + tile(num(a.items), 'items priced')
                + tile(money(a.value), 'value of items priced')
                + tile(num(a.sold_items) + ' <small style="font-size:13px;font-weight:600">(' + soldPct + '%)</small>', 'of those sold')
                + tile(money(a.sold_value), 'sold for (' + num(a.sold_units) + ' copies)')
                + tile(a.per_shift === null ? '-' : a.per_shift, 'items priced per shift')
                + '</div>';
            if (d.clock_start) {
                h += '<div class="note">Shifts from ' + d.clock_start + ' on are time-clock punches; earlier ones are their Sling schedule.' + (a.off_shift ? ' ' + num(a.off_shift) + ' items were priced outside any shift.' : '') + '</div>';
            } else if (a.shifts) {
                h += '<div class="note">Shifts are from their Sling schedule (no time-clock punches yet).</div>';
            }
            h += '<h4>Items priced per shift</h4>' + shiftTable(d.shifts, false);
        }
        h += '<h4>Tasks done in the last 2 weeks: ' + d.tasks.count + '</h4>';
        h += d.tasks.list.length ? '<ul>' + d.tasks.list.map(function (t) {
            return '<li><a href="' + t.url + '" target="_blank" rel="noopener">' + esc(t.title) + '</a>' + (t.times > 1 ? ' <span class="st">x' + t.times + '</span>' : '') + '</li>';
        }).join('') + '</ul>' : '<div class="none">None</div>';
        statsBox.innerHTML = h;
    }
    statsBox.addEventListener('click', function (e) {
        var b = e.target.closest('[data-tab]');
        if (!b) { return; }
        statsTab = b.getAttribute('data-tab');
        drawStats();
    });
    sel.addEventListener('change', renderStats);
    renderStats();

    // Updates to share with the picked person, as checkboxes (told[]).
    var openUpdates = @json($openUpdates);
    var shareBox = document.getElementById('ci-share');
    var shareList = document.getElementById('ci-share-list');
    var linkNames = { 'pos/create': 'Open POS', 'products/sealed-barcodes': 'Sealed barcodes', 'bug-fixes': 'Bug Fixes', 'reports/barcode-misses': 'Barcode misses', 'reports/reorder': 'Reorder report', 'website-orders': 'Website Orders', 'customer-pickups': 'Customer Pickups' };
    function linkify(s) {
        return esc(s).replace(/(https?:\/\/[^\s<]*[^\s<.,;:)!?])/g, function (url) {
            var raw = url.replace(/&amp;/g, '&'), path = '';
            try { path = new URL(raw).pathname.replace(/^\/+|\/+$/g, ''); } catch (e) {}
            var label = raw.indexOf('github.com') !== -1 ? 'See the fix' : (linkNames[path] || 'Open link');
            return '<a class="ci-chip" href="' + url + '" target="_blank" rel="noopener">' + esc(label) + '</a>';
        });
    }
    function renderShare() {
        var list = openUpdates[sel.value] || [];
        if (!list.length) { shareBox.className = 'share-box'; shareList.innerHTML = ''; return; }
        shareList.innerHTML = list.map(function (u) {
            return '<label><input type="checkbox" name="told[]" value="' + esc(u.id) + '"><span>' + linkify(u.text) + '</span></label>';
        }).join('');
        shareBox.className = 'share-box show';
    }
    sel.addEventListener('change', renderShare);
    renderShare();

    // "Make a task" on the form: open a new task pre-filled from what's typed.
    var erpOwner = @json($erpOwnerId);
    var store = @json($store === 'pico' ? 'pico' : 'hollywood');
    var me = @json(trim(auth()->user()->first_name . ' ' . auth()->user()->last_name));
    document.querySelectorAll('.js-mk-task').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            var key = a.getAttribute('data-key');
            var text = (document.getElementById('ci-' + key).value || '').trim();
            if (!text) { alert('Type something in this box first.'); return; }
            var who = sel.value ? sel.options[sel.selectedIndex].text : '';
            var owner = (key === 'erp' && erpOwner) ? erpOwner : sel.value;
            var p = new URLSearchParams();
            p.set('prefill', '1');
            p.set('title', text.split('\n')[0].slice(0, 150));
            p.set('description', text + '\n\nFrom ' + me + "'s check-in" + (who ? ' with ' + who : '') + ' on ' + document.getElementById('ci-date').value + ' (' + a.getAttribute('data-label') + ').');
            p.set('store', store);
            if (owner) { p.append('assignees[]', owner); }
            window.open(@json(url('/tasks/create')) + '?' + p.toString(), '_blank');
        });
    });
})();
</script>
@endsection
