@extends('layouts.app')
@section('title', 'Manager Dashboard')

@section('content')
@php
    $win = $range === 'custom' ? ['range' => 'custom', 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')] : ['range' => $range];
    $qs = function (array $over) use ($store, $win, $employeeId, $canSwitch) {
        if (isset($over['range'])) {
            $win = ['range' => $over['range']];
        }
        $p = array_merge(['store' => $canSwitch ? $store : null], $win, ['employee' => $employeeId ?: null], $over);
        return url('/manager-dashboard') . '?' . http_build_query(array_filter($p, function ($v) { return $v !== null && $v !== ''; }));
    };
    $num = function ($n) { return number_format((float) $n); };
    $hrs = function ($h) { return $h === null ? '-' : number_format((float) $h, 1) . 'h'; };
    // [category => median] in the same order as the store's biggest categories.
    $medOrder = array_keys($priced['formats'] ?? []);
    $medSort = function ($m) use ($medOrder) {
        $m = array_filter((array) $m, function ($v) { return $v !== null; });
        uksort($m, function ($a, $b) use ($medOrder) {
            $ia = array_search($a, $medOrder, true); $ib = array_search($b, $medOrder, true);
            return [$ia === false ? 999 : $ia, $a] <=> [$ib === false ? 999 : $ib, $b];
        });
        return $m;
    };
    $medMoney = function ($v) { $v = round((float) $v, 2); return '$' . (floor($v) == $v ? number_format($v) : number_format($v, 2)); };
    $lowWhole = array_filter($low, function ($l) { return $l['whole']; });
    $lowGenres = array_filter($low, function ($l) { return !$l['whole']; });
    $fail = '<div class="md-empty">Couldn\'t load this part right now. Refresh in a minute.</div>';
    $money = function ($v) { return '$' . number_format(round((float) $v)); };
    // Up / down vs the previous period, as a small colored arrow.
    $delta = function ($cur, $prev) {
        $cur = (float) $cur; $prev = (float) $prev;
        if ($prev <= 0 && $cur <= 0) return '<span class="md-d md-dim">&ndash;</span>';
        if ($prev <= 0) return '<span class="md-d md-good">&#9650; new</span>';
        $ch = ($cur - $prev) / $prev * 100;
        if (abs($ch) < 1) return '<span class="md-d md-dim">= same</span>';
        return '<span class="md-d ' . ($ch > 0 ? 'md-good' : 'md-bad') . '">' . ($ch > 0 ? '&#9650;' : '&#9660;') . ' ' . number_format(abs($ch)) . '%</span>';
    };
    // Same, for a percentage (difference in points).
    $deltaPts = function ($cur, $prev) {
        if ($cur === null || $prev === null) return '<span class="md-d md-dim">&ndash;</span>';
        $ch = $cur - $prev;
        if (abs($ch) < 0.5) return '<span class="md-d md-dim">= same</span>';
        return '<span class="md-d ' . ($ch > 0 ? 'md-good' : 'md-bad') . '">' . ($ch > 0 ? '&#9650;' : '&#9660;') . ' ' . number_format(abs($ch)) . ' pts</span>';
    };
    $ft = $flow['total'] ?? null;
    $fp = $flowPrev['total'] ?? null;
    $prevFmt = $flowPrev['formats'] ?? [];
    $prevGenre = [];
    foreach (($flowPrev['genres'] ?? []) as $g) { $prevGenre[$g['format'] . '|' . $g['genre']] = $g; }
    $weekKeys = array_keys($flow['weeks'] ?? []);
    $showWeekCols = count($weekKeys) >= 2 && count($weekKeys) <= 14;
    $dg = $discogs['all'] ?? null;
    $dgHere = $discogs[$store] ?? null;
    $stPrevPeople = $sellThroughPrev['people'] ?? [];
    $cellStyle = function ($pct, $avg) {
        $d = $pct - $avg;
        if (abs($d) < 3) return 'background:#f1efee;';
        $a = min(0.85, 0.2 + abs($d) / 25);
        return $d > 0 ? 'background:rgba(52,120,220,' . $a . ');' . ($a > 0.5 ? 'color:#fff;' : '') : 'background:rgba(220,80,80,' . $a . ');' . ($a > 0.5 ? 'color:#fff;' : '');
    };
@endphp

<style>
.md-wrap { max-width: 1180px; margin: 0 auto; padding: 8px 6px 48px; color: #1e1f21; }
.md-title { font-size: 24px; font-weight: 600; margin: 6px 0 2px; }
.md-sub { color: #6d6e6f; font-size: 13px; }
.md-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 12px 0 16px; }
.md-pill { display: inline-block; padding: 5px 12px; border: 1px solid #dcd9d7; border-radius: 16px; font-size: 13px; color: #1e1f21 !important; background: #fff; text-decoration: none !important; }
.md-pill.on { background: #1e1f21; border-color: #1e1f21; color: #fff !important; }
.md-gap { width: 12px; }
.md-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 18px; }
.md-card { background: #fff; border: 1px solid #edeae9; border-radius: 8px; padding: 14px 16px; }
.md-card .n { font-size: 26px; font-weight: 600; line-height: 1.1; }
.md-card .l { color: #6d6e6f; font-size: 13px; margin-top: 4px; }
.md-card.warn .n { color: #c0392b; }
.md-box { background: #fff; border: 1px solid #edeae9; border-radius: 8px; margin-bottom: 18px; overflow: hidden; }
.md-h { padding: 14px 16px 4px; font-size: 16px; font-weight: 600; }
.md-note { padding: 0 16px 10px; color: #6d6e6f; font-size: 12.5px; }
.md-scroll { overflow-x: auto; }
.md-t { width: 100%; border-collapse: collapse; font-size: 13.5px; }
.md-t th { text-align: left; font-weight: 500; font-size: 12px; color: #6d6e6f; padding: 8px 12px; border-top: 1px solid #edeae9; border-bottom: 1px solid #edeae9; white-space: nowrap; background: #faf9f8; }
.md-t td { padding: 8px 12px; border-bottom: 1px solid #f1efee; vertical-align: top; }
.md-t tr:last-child td { border-bottom: 0; }
.md-t .r { text-align: right; white-space: nowrap; }
.md-t .nm { font-weight: 500; white-space: nowrap; }
.md-bad { color: #c0392b; font-weight: 600; }
.md-good { color: #2e7d5b; font-weight: 600; }
.md-dim { color: #9a9897; }
.md-chip { display: inline-block; background: #f3f1f0; border-radius: 10px; padding: 2px 8px; margin: 1px 4px 1px 0; font-size: 12px; white-space: nowrap; }
.md-empty { padding: 14px 16px; color: #6d6e6f; font-size: 13px; }
.md-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 18px; }
.md-two .md-box { margin-bottom: 0; }
.md-two { margin-bottom: 18px; }
.md-dates { display: inline-flex; align-items: center; gap: 6px; padding: 2px 4px; border-radius: 18px; }
.md-dates.on { background: #1e1f21; }
.md-dates.on .md-dim { color: #ccc; }
.md-dates button.md-pill { cursor: pointer; }
.md-d { font-size: 12px; white-space: nowrap; margin-left: 4px; }
.md-card .d { margin-top: 4px; font-size: 12.5px; color: #6d6e6f; }
.md-grid td.c { text-align: center; padding: 6px 4px; min-width: 54px; }
.md-grid td.c span { display: block; border-radius: 4px; padding: 5px 2px; border: 2px solid transparent; }
.md-grid td.c span.best { border-color: #1e1f21; }
.md-grid th.c { text-align: center; white-space: normal; min-width: 54px; }
.md-key { display: flex; flex-wrap: wrap; gap: 14px; padding: 0 16px 10px; font-size: 12.5px; color: #6d6e6f; }
.md-key i { display: inline-block; width: 12px; height: 12px; border-radius: 3px; vertical-align: -1px; margin-right: 4px; }
.sec-pick { max-height: 260px; overflow-y: auto; border: 1px solid #dcd9d7; border-radius: 6px; padding: 4px 8px; background: #fff; }
.sec-pick label { display: block; font-weight: 400; font-size: 13px; margin: 2px 0; cursor: pointer; }
.md-sel { padding: 4px 8px; border: 1px solid #dcd9d7; border-radius: 6px; font-size: 13px; }
</style>

<section class="content">
<div class="md-wrap">

    <h1 class="md-title">Manager Dashboard: {{ $storeLabel }}</h1>
    <div class="md-sub">Your team and your store, {{ $from->eq($to) ? $from->format('D M j') : $from->format('M j') . ' to ' . $to->format('M j') }}. All-time numbers are marked.</div>

    @if(session('status') && !empty(session('status')['msg']))
        <div style="margin:8px 0;padding:10px 14px;border-radius:8px;font-size:14px;{{ (session('status')['success'] ?? 1) ? 'background:#E6F2E7;color:#2e7d5b;' : 'background:#FBEAE8;color:#c0392b;' }}">{{ session('status')['msg'] }}</div>
    @endif

    <div class="md-bar">
        @if($canSwitch)
            @foreach($stores as $sk => $sl)
                <a class="md-pill {{ $sk === $store ? 'on' : '' }}" href="{{ $qs(['store' => $sk, 'employee' => null]) }}">{{ $sl }}</a>
            @endforeach
            <span class="md-gap"></span>
        @endif
        @foreach($rangeChoices as $rk => $rl)
            <a class="md-pill {{ (string) $rk === $range ? 'on' : '' }}" href="{{ $qs(['range' => $rk]) }}">{{ $rl }}</a>
        @endforeach
        <form method="get" action="{{ url('/manager-dashboard') }}" class="md-dates {{ $range === 'custom' ? 'on' : '' }}">
            @if($canSwitch)<input type="hidden" name="store" value="{{ $store }}">@endif
            @if($employeeId)<input type="hidden" name="employee" value="{{ $employeeId }}">@endif
            <input type="hidden" name="range" value="custom">
            <input type="date" name="from" class="md-sel" value="{{ $from->format('Y-m-d') }}" max="{{ $today->format('Y-m-d') }}" aria-label="From">
            <span class="md-dim">to</span>
            <input type="date" name="to" class="md-sel" value="{{ $to->format('Y-m-d') }}" max="{{ $today->format('Y-m-d') }}" aria-label="To">
            <button type="submit" class="md-pill">Go</button>
        </form>
        <span class="md-gap"></span>
        <a class="md-pill" href="{{ url('/manager-checkins') . '?store=' . ($store === 'hollywood' ? 'hw' : 'pico') }}">Manager check-ins &rarr;</a>
    </div>

    <div class="md-cards">
        <div class="md-card {{ ($web && $web['orders'] > 0) ? 'warn' : '' }}">
            @if($web)
                <div class="n">{{ $money($web['amount'] ?? 0) }} <span style="font-size:15px;font-weight:500;">&middot; {{ $num($web['orders']) }} {{ $web['orders'] == 1 ? 'order' : 'orders' }}</span></div>
                <div class="l">Website orders paid, not shipped ({{ $num($web['items']) }} {{ $web['items'] == 1 ? 'item' : 'items' }}, {{ $num($web['to_pull']) }} still to pull)</div>
                @if(is_array($webAll))
                    <div class="d">Both stores: {{ $num(($webAll['pico']['orders'] ?? 0) + ($webAll['hollywood']['orders'] ?? 0)) }} orders, {{ $money(($webAll['pico']['amount'] ?? 0) + ($webAll['hollywood']['amount'] ?? 0)) }}</div>
                @endif
            @else
                <div class="n md-dim">-</div>
                <div class="l">Website orders not shipped: couldn't reach the website</div>
            @endif
        </div>
        <div class="md-card {{ ($dg && $dg['orders'] > 0) ? 'warn' : '' }}">
            @if($dg)
                <div class="n">{{ $money($dg['amount']) }} <span style="font-size:15px;font-weight:500;">&middot; {{ $num($dg['orders']) }} {{ $dg['orders'] == 1 ? 'order' : 'orders' }}</span></div>
                <div class="l">Discogs orders paid (payment received), not shipped, all stores</div>
                <div class="d">Packed at {{ $storeLabel }}: {{ $num($dgHere['orders'] ?? 0) }} ({{ $money($dgHere['amount'] ?? 0) }})@if(($dg['old_orders'] ?? 0) > 0) &middot; <span class="md-bad">{{ $num($dg['old_orders']) }} over 30 days old</span>@endif</div>
            @else
                <div class="n md-dim">-</div>
                <div class="l">Discogs orders not shipped: couldn't reach the website</div>
            @endif
        </div>
        <div class="md-card">
            @if($ft)
                <div class="n">{{ $num($ft['listed']) }}{!! $delta($ft['listed'], $fp['listed'] ?? 0) !!}</div>
                <div class="l">Items listed by the whole team, {{ $rangeLabel }} ({{ $money($ft['listed_amt']) }}{!! $delta($ft['listed_amt'], $fp['listed_amt'] ?? 0) !!})</div>
                <div class="d">vs {{ $num($fp['listed'] ?? 0) }} items, {{ $prevLabel }}</div>
            @else
                <div class="n md-dim">-</div><div class="l">Items listed: couldn't load</div>
            @endif
        </div>
        <div class="md-card">
            @if($ft)
                <div class="n">{{ $num($ft['sold']) }}{!! $delta($ft['sold'], $fp['sold'] ?? 0) !!}</div>
                <div class="l">Items sold at {{ $storeLabel }}, {{ $rangeLabel }} ({{ $money($ft['sold_amt']) }}{!! $delta($ft['sold_amt'], $fp['sold_amt'] ?? 0) !!})</div>
                <div class="d">vs {{ $num($fp['sold'] ?? 0) }} items, {{ $money($fp['sold_amt'] ?? 0) }}, {{ $prevLabel }}</div>
            @else
                <div class="n md-dim">-</div><div class="l">Items sold: couldn't load</div>
            @endif
        </div>
        <div class="md-card">
            <div class="n">{{ $num($pricedToday) }}</div>
            <div class="l">Items priced at {{ $storeLabel }} today</div>
        </div>
        <div class="md-card">
            <div class="n">{{ $num($tasks['done']) }}</div>
            <div class="l">Tasks done, {{ $rangeLabel }} ({{ $num($tasks['in_progress']) }} in progress, {{ $num($tasks['not_started']) }} not started)</div>
        </div>
        <div class="md-card {{ count($low) ? 'warn' : '' }}">
            <div class="n">{{ count($lowWhole) + count($lowGenres) }}</div>
            <div class="l">Categories low in stock (under {{ $lowWeeks }} weeks left)</div>
        </div>
    </div>

    @include('partials.store_week_card', ['storeWeek' => $storeWeek, 'orderMisses' => $orderMisses, 'storeLabel' => $storeLabel, 'wkCardClass' => 'md-box'])

    {{-- The manager's own tasks + projects --}}
    @if($mine)
    <div class="md-box">
        <div class="md-h">{{ $mine['name'] }}'s tasks and projects</div>
        <div class="md-note">Assigned to {{ $mine['name'] }} in Tasks &amp; Projects. Open ones first, then anything finished in the last 14 days. Click one to open it.</div>
        @if(empty($mine['projects']) && empty($mine['tasks']) && empty($mine['done']))
            <div class="md-empty">Nothing assigned to {{ $mine['name'] }} right now.</div>
        @else
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>What</th><th>Type</th><th>Priority</th><th>Status</th><th>Due</th></tr></thead>
            <tbody>
            @foreach(array_merge($mine['projects'], $mine['tasks']) as $w)
                <tr>
                    <td class="nm" style="white-space:normal;"><a href="{{ $w['url'] }}" target="_blank" rel="noopener">{{ $w['title'] }}</a></td>
                    <td>{{ $w['project'] ? 'Project' : 'Task' }}</td>
                    <td class="{{ $w['priority'] === 'high' ? 'md-bad' : '' }}">{{ ucfirst($w['priority']) }}</td>
                    <td>{{ $w['status'] === 'in_progress' ? 'In progress' : 'Not started' }}</td>
                    <td class="{{ $w['overdue'] ? 'md-bad' : '' }}">{{ $w['due'] ? $w['due']->format('D M j') . ($w['overdue'] ? ' (past due)' : '') : '' }}</td>
                </tr>
            @endforeach
            @foreach($mine['done'] as $w)
                <tr class="md-dim">
                    <td style="white-space:normal;"><a href="{{ $w['url'] }}" target="_blank" rel="noopener" class="md-dim">{{ $w['title'] }}</a></td>
                    <td>{{ $w['project'] ? 'Project' : 'Task' }}</td>
                    <td>{{ ucfirst($w['priority']) }}</td>
                    <td class="md-good">Done{{ $w['completed_at'] ? ' ' . $w['completed_at']->format('M j') : '' }}</td>
                    <td></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
    </div>
    @endif

    {{-- Store sections: who looks after which part of the store (Sarah 2026-12-07) --}}
    <div class="md-box" id="md-sections">
        <div class="md-h">Sections and who is on them</div>
        <div class="md-note">Split {{ $storeLabel }} into sections (Used rock, New wave vinyl, DVDs, Magazines...) and put people on them. Their section's numbers show at their check-in and on their home screen. Sold = last 4 weeks at {{ $storeLabel }} (arrow vs the 4 weeks before). Weeks left = stock on hand at the pace it sold over 90 days.</div>
        @if(!empty($errors['sections']))
            {!! $fail !!}
        @else
            @if(empty($sections))
                <div class="md-empty">No sections yet. Add the first one below.</div>
            @else
            <div class="md-scroll">
            <table class="md-t">
                <thead><tr><th>Section</th><th>Who</th><th class="r">Sold (4 wks)</th><th class="r">Added (4 wks)</th><th class="r">On hand</th><th class="r">Weeks left</th><th>What it needs</th><th></th></tr></thead>
                <tbody>
                @foreach($sections as $sec)
                    @php $ss = $sec['stats']; @endphp
                    <tr>
                        <td class="nm" style="white-space:normal;min-width:140px;">{{ $sec['name'] }}<div class="md-dim" style="font-weight:400;font-size:12px;">{{ \App\Utils\StoreSections::rulesLabel($sec['rules'], $sectionOptions) }}</div></td>
                        <td style="min-width:110px;">
                            @forelse($sec['employee_ids'] as $pid)
                                <span class="md-chip">{{ $sectionPeople[$pid] ?? ('#' . $pid) }}</span>
                            @empty
                                <span class="md-bad">Nobody yet</span>
                            @endforelse
                        </td>
                        @if($ss)
                            <td class="r">{{ $num($ss['sold']) }}{!! $delta($ss['sold'], $ss['sold_prev']) !!}<div class="md-dim">{{ $money($ss['sold_amt']) }}</div></td>
                            <td class="r">{{ $num($ss['added']) }}</td>
                            <td class="r">{{ $num($ss['on_hand']) }}<div class="md-dim">{{ $money($ss['on_hand_value']) }}</div></td>
                            <td class="r {{ $ss['weeks_left'] !== null && $ss['weeks_left'] < 8 ? 'md-bad' : '' }}">{{ $ss['weeks_left'] === null ? '-' : number_format($ss['weeks_left'], 1) }}</td>
                            <td style="white-space:normal;min-width:260px;font-size:12.5px;">
                                @foreach(array_slice($ss['needs'], 0, 3) as $nd)<div>&bull; {{ $nd }}</div>@endforeach
                            </td>
                        @else
                            <td colspan="5" class="md-dim">Couldn't load numbers</td>
                        @endif
                        <td class="r"><button type="button" class="md-pill js-sec-edit" data-sec="{{ json_encode(['id' => $sec['id'], 'name' => $sec['name'], 'rules' => $sec['rules'], 'employee_ids' => $sec['employee_ids']]) }}">Edit</button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
            <form method="POST" action="{{ url('/manager-dashboard/sections') }}" id="sec-form" style="padding:12px 16px 16px;border-top:1px solid #edeae9;">
                {{ csrf_field() }}
                <input type="hidden" name="store" value="{{ $store }}">
                <input type="hidden" name="id" id="sec-id" value="">
                <div style="font-weight:600;margin-bottom:8px;" id="sec-form-title">Add a section</div>
                <div style="margin:-2px 0 10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                    <span class="md-dim" style="font-size:12px;">Quick add:</span>
                    <button type="button" class="md-pill js-sec-quick" data-name="New arrivals - Vinyl" data-match="vinyl">+ New arrivals - Vinyl</button>
                    <button type="button" class="md-pill js-sec-quick" data-name="New arrivals - CD" data-match="cd">+ New arrivals - CD</button>
                    <span class="md-dim" style="font-size:12px;">New arrivals = items barcoded at {{ $storeLabel }} in the last {{ \App\Utils\StoreSections::NEW_DAYS }} days.</span>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;align-items:start;">
                    <div><label class="md-dim" style="font-size:12px;font-weight:500;">Name</label>
                        <input type="text" name="name" id="sec-name" class="md-sel" style="width:100%;" maxlength="80" placeholder="e.g. Used rock" required></div>
                    <div><label class="md-dim" style="font-size:12px;font-weight:500;">Categories / genres in it</label>
                        <input type="search" id="sec-filter" class="md-sel" style="width:100%;margin-bottom:4px;" placeholder="Search: rock, latin, dvd, magazine...">
                        <div class="sec-pick" id="sec-rules">
                            @foreach($sectionOptions as $ov => $ol)<label data-t="{{ strtolower($ol) }}"><input type="checkbox" name="rules[]" value="{{ $ov }}"> {{ $ol }}</label>@endforeach
                        </div>
                        <div class="md-dim" style="font-size:12px;" id="sec-picked"></div></div>
                    <div><label class="md-dim" style="font-size:12px;font-weight:500;">Who is on it</label>
                        <div class="sec-pick" id="sec-people" style="max-height:200px;">
                            @foreach($sectionPeople as $pid => $pname)<label><input type="checkbox" name="employee_ids[]" value="{{ $pid }}"> {{ $pname }}</label>@endforeach
                        </div></div>
                </div>
                <div style="margin-top:10px;display:flex;gap:8px;align-items:center;">
                    <button type="submit" class="md-pill on">Save section</button>
                    <button type="button" class="md-pill" id="sec-cancel" style="display:none;">Cancel</button>
                    <button type="submit" class="md-pill" id="sec-delete" style="display:none;color:#c0392b !important;" formaction="{{ url('/manager-dashboard/sections/delete') }}" formnovalidate onclick="return window.confirm('Remove this section?');">Remove section</button>
                </div>
            </form>
        @endif
    </div>
    <script>
    (function () {
        function init() {
            function setVals(id, vals) {
                document.querySelectorAll('#' + id + ' input[type=checkbox]').forEach(function (c) { c.checked = vals.indexOf(c.value) !== -1; });
                showPicked();
            }
            function showPicked() {
                var names = [];
                document.querySelectorAll('#sec-rules input:checked').forEach(function (c) { names.push(c.parentNode.textContent.trim()); });
                document.getElementById('sec-picked').textContent = names.length ? 'Picked: ' + names.join(', ') : '';
            }
            document.getElementById('sec-rules').addEventListener('change', showPicked);
            document.getElementById('sec-filter').addEventListener('input', function () {
                var q = this.value.toLowerCase().trim();
                document.querySelectorAll('#sec-rules label').forEach(function (l) {
                    l.style.display = !q || l.getAttribute('data-t').indexOf(q) !== -1 || l.querySelector('input').checked ? '' : 'none';
                });
            });
            document.querySelectorAll('.js-sec-edit').forEach(function (b) {
                b.addEventListener('click', function () {
                    var d = JSON.parse(b.getAttribute('data-sec'));
                    document.getElementById('sec-id').value = d.id;
                    document.getElementById('sec-name').value = d.name;
                    setVals('sec-rules', d.rules.map(String));
                    setVals('sec-people', d.employee_ids.map(String));
                    document.getElementById('sec-form-title').textContent = 'Edit "' + d.name + '"';
                    document.getElementById('sec-cancel').style.display = '';
                    document.getElementById('sec-delete').style.display = '';
                    document.getElementById('sec-form').scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
            });
            document.querySelectorAll('.js-sec-quick').forEach(function (b) {
                b.addEventListener('click', function () {
                    var re = b.getAttribute('data-match') === 'cd' ? /\bcds?\b|compact dis/i : /vinyl/i, vals = [];
                    document.querySelectorAll('#sec-rules input[type=checkbox]').forEach(function (c) {
                        if (c.value.indexOf('new:') === 0 && re.test(c.parentNode.textContent.replace('New arrivals:', '')) && !/clearance/i.test(c.parentNode.textContent)) { vals.push(c.value); }
                    });
                    document.getElementById('sec-id').value = '';
                    document.getElementById('sec-name').value = b.getAttribute('data-name');
                    setVals('sec-rules', vals); setVals('sec-people', []);
                    document.getElementById('sec-form-title').textContent = 'Add "' + b.getAttribute('data-name') + '" - pick who is on it, then Save';
                    document.getElementById('sec-cancel').style.display = '';
                    document.getElementById('sec-delete').style.display = 'none';
                    document.getElementById('sec-people').scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
            });
            document.getElementById('sec-cancel').addEventListener('click', function () {
                document.getElementById('sec-id').value = '';
                document.getElementById('sec-name').value = '';
                setVals('sec-rules', []); setVals('sec-people', []);
                document.getElementById('sec-form-title').textContent = 'Add a section';
                this.style.display = 'none';
                document.getElementById('sec-delete').style.display = 'none';
            });
            // Section Standards links here with ?section=<id>: open that one to assign people.
            var want = new URLSearchParams(location.search).get('section');
            if (want) {
                document.querySelectorAll('.js-sec-edit').forEach(function (b) {
                    if (JSON.parse(b.getAttribute('data-sec')).id === want) { b.click(); }
                });
            }
        }
        if (document.readyState === 'complete') { init(); } else { window.addEventListener('load', init); }
    })();
    </script>

    {{-- What to price next --}}
    <div class="md-box">
        <div class="md-h">Price these first</div>
        <div class="md-note">Genres that sell about once a week or more at {{ $storeLabel }} and are running short. Need = copies to price to get back to {{ $pfWeeks }} weeks on the shelf. Sells in 30 days = share of what was priced here 1 to 4 months ago that sold within 30 days.</div>
        @if(!$priceFirst)
            {!! $fail !!}
        @else
            @php $pw = $priceFirst['waiting']; $ob = $priceFirst['open_buys']; @endphp
            <div class="md-key">
                <span><strong>{{ $num($pw['items']) }}</strong> bought items waiting to be priced @if($pw['items'] > 0)({{ $num($pw['over_week']) }} over a week old, oldest {{ $num($pw['oldest_days']) }} days: @foreach($pw['types'] as $tn => $tc){{ $loop->first ? '' : ', ' }}{{ $tn }} {{ $num($tc) }}@endforeach) @endif&middot; <a href="{{ url('/price-new-buys') }}">Price New Buys &rarr;</a></span>
                @if($ob)<span><strong>{{ $num($ob['count']) }}</strong> buys not marked finished ({{ $num($ob['started']) }} in progress)@if($ob['oldest_days'] !== null), oldest {{ $num($ob['oldest_days']) }} days @endif&middot; <a href="{{ url('/buy-from-customer/storage-locations') }}?location_id={{ $location_id ?? '' }}">Where they're stored &rarr;</a></span>@endif
            </div>
            @if(!$priceFirst['first'])
                <div class="md-empty">Nothing that sells weekly is running short right now.</div>
            @else
            <div class="md-scroll">
            <table class="md-t">
                <thead><tr><th>Category</th><th>Genre</th><th class="r">Need</th><th class="r">Sells / week</th><th class="r">On shelf</th><th class="r">Weeks left</th><th class="r">Last 4 weeks listed / sold</th><th class="r">Sells in 30 days</th></tr></thead>
                <tbody>
                @foreach($priceFirst['first'] as $r)
                    <tr>
                        <td>{{ $r['format'] }}</td>
                        <td class="nm">{{ $r['genre'] ?? '(no genre)' }}</td>
                        <td class="r"><strong>{{ $num($r['need']) }}</strong></td>
                        <td class="r">{{ number_format($r['weekly'], 1) }}</td>
                        <td class="r">{{ $num($r['on_hand']) }}</td>
                        <td class="r {{ $r['weeks'] !== null && $r['weeks'] < 4 ? 'md-bad' : '' }}">{{ $r['weeks'] === null ? '-' : number_format($r['weeks'], 1) }}</td>
                        <td class="r">{{ $num($r['listed28']) }} / <span class="{{ $r['sold28'] > $r['listed28'] ? 'md-bad' : '' }}">{{ $num($r['sold28']) }}</span></td>
                        <td class="r">{{ $r['st_pct'] === null ? '-' : number_format($r['st_pct']) . '%' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
            @if($priceFirst['hold'])
            <div class="md-h" style="padding-top:18px;">Hold off on</div>
            <div class="md-note">Priced a lot here in the last 4 weeks, selling slowly, with half a year or more already on the shelf.</div>
            <div class="md-scroll">
            <table class="md-t">
                <thead><tr><th>Category</th><th>Genre</th><th class="r">Last 4 weeks listed / sold</th><th class="r">On shelf</th><th class="r">Weeks left</th><th class="r">Sells in 30 days</th></tr></thead>
                <tbody>
                @foreach($priceFirst['hold'] as $r)
                    <tr>
                        <td>{{ $r['format'] }}</td>
                        <td class="nm">{{ $r['genre'] ?? '(no genre)' }}</td>
                        <td class="r">{{ $num($r['listed28']) }} / {{ $num($r['sold28']) }}</td>
                        <td class="r">{{ $num($r['on_hand']) }}</td>
                        <td class="r">{{ $r['weeks'] === null ? 'no sales' : number_format($r['weeks']) }}</td>
                        <td class="r">{{ $r['st_pct'] === null ? '-' : number_format($r['st_pct']) . '%' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        @endif
    </div>

    {{-- Listed vs sold, week by week --}}
    @if($flow && count($flow['weeks']) >= 2)
    <div class="md-box">
        <div class="md-h">Week by week at {{ $storeLabel }}</div>
        <div class="md-note">Listed = items the whole team put into stock here. Sold = items sold at {{ $storeLabel }} (final sales, returns taken off). Weeks start Monday; arrows compare with the week before.</div>
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Week of</th><th class="r">Listed</th><th class="r">Value listed</th><th class="r">Sold</th><th class="r">Sales</th><th class="r">Shelf +/&minus;</th></tr></thead>
            <tbody>
            @php $wkList = $flow['weeks']; $wkKeys = array_keys($wkList); @endphp
            @foreach($wkList as $wk => $w)
                @php
                    $i = array_search($wk, $wkKeys, true);
                    $pw = $wkList[$wkKeys[$i + 1] ?? ''] ?? null;
                    $ws = \Carbon\Carbon::parse($wk);
                    $partial = $ws->lt($from) || $ws->copy()->addDays(6)->gt($to);
                    $net = $w['listed'] - $w['sold'];
                @endphp
                <tr>
                    <td class="nm">{{ $ws->format('M j') }}@if($partial) <span class="md-dim">(part)</span>@endif</td>
                    <td class="r">{{ $num($w['listed']) }}@if($pw){!! $delta($w['listed'], $pw['listed']) !!}@endif</td>
                    <td class="r">{{ $money($w['listed_amt']) }}</td>
                    <td class="r">{{ $num($w['sold']) }}@if($pw){!! $delta($w['sold'], $pw['sold']) !!}@endif</td>
                    <td class="r">{{ $money($w['sold_amt']) }}@if($pw){!! $delta($w['sold_amt'], $pw['sold_amt']) !!}@endif</td>
                    <td class="r {{ $net < 0 ? 'md-bad' : '' }}">{{ $net > 0 ? '+' : '' }}{{ $num($net) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @endif

    {{-- Listed vs sold by format --}}
    <div class="md-box">
        <div class="md-h">Listed vs sold by category, {{ $rangeLabel }}</div>
        <div class="md-note">Arrows compare with {{ $prevLabel }}. Shelf +/&minus; = listed minus sold: red means that category's shelf is shrinking.</div>
        @if(!$flow)
            {!! $fail !!}
        @elseif(!$flow['formats'])
            <div class="md-empty">Nothing listed or sold in this window.</div>
        @else
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Category</th><th class="r">Listed</th><th class="r">Sold</th><th class="r">Sales</th><th class="r">Shelf +/&minus;</th></tr></thead>
            <tbody>
            @foreach($flow['formats'] as $fmt => $f)
                @php $pf = $prevFmt[$fmt] ?? ['listed' => 0, 'sold' => 0, 'sold_amt' => 0]; $net = $f['listed'] - $f['sold']; @endphp
                <tr>
                    <td class="nm">{{ $fmt }}</td>
                    <td class="r">{{ $num($f['listed']) }}{!! $delta($f['listed'], $pf['listed']) !!}</td>
                    <td class="r">{{ $num($f['sold']) }}{!! $delta($f['sold'], $pf['sold']) !!}</td>
                    <td class="r">{{ $money($f['sold_amt']) }}{!! $delta($f['sold_amt'], $pf['sold_amt']) !!}</td>
                    <td class="r {{ $net < 0 ? 'md-bad' : '' }}">{{ $net > 0 ? '+' : '' }}{{ $num($net) }}</td>
                </tr>
            @endforeach
                <tr>
                    <td class="nm">All</td>
                    <td class="r"><strong>{{ $num($ft['listed']) }}</strong>{!! $delta($ft['listed'], $fp['listed'] ?? 0) !!}</td>
                    <td class="r"><strong>{{ $num($ft['sold']) }}</strong>{!! $delta($ft['sold'], $fp['sold'] ?? 0) !!}</td>
                    <td class="r"><strong>{{ $money($ft['sold_amt']) }}</strong>{!! $delta($ft['sold_amt'], $fp['sold_amt'] ?? 0) !!}</td>
                    <td class="r">{{ ($ft['listed'] - $ft['sold']) > 0 ? '+' : '' }}{{ $num($ft['listed'] - $ft['sold']) }}</td>
                </tr>
            </tbody>
        </table>
        </div>
        @endif
    </div>

    {{-- Listed vs sold by genre, each week --}}
    @if($flow && $flow['genres'])
    <div class="md-box">
        <div class="md-h">Listed vs sold by genre, {{ $rangeLabel }}</div>
        <div class="md-note">Biggest {{ count($flow['genres']) }} of {{ $num($flow['genre_count']) }} genres. Arrows compare with {{ $prevLabel }}.@if($showWeekCols) Week columns show listed / sold that week (week of Monday).@else Pick 2 weeks to 3 months to see each week.@endif</div>
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr>
                <th>Category</th><th>Genre</th><th class="r">Listed</th><th class="r">Sold</th><th class="r">Shelf +/&minus;</th>
                @if($showWeekCols)
                    @foreach(array_reverse($weekKeys) as $wk)
                        <th class="r">{{ \Carbon\Carbon::parse($wk)->format('M j') }}</th>
                    @endforeach
                @endif
            </tr></thead>
            <tbody>
            @foreach($flow['genres'] as $g)
                @php $pg = $prevGenre[$g['format'] . '|' . $g['genre']] ?? ['listed' => 0, 'sold' => 0]; $net = $g['listed'] - $g['sold']; @endphp
                <tr>
                    <td>{{ $g['format'] }}</td>
                    <td class="nm">{{ $g['genre'] }}</td>
                    <td class="r">{{ $num($g['listed']) }}{!! $delta($g['listed'], $pg['listed']) !!}</td>
                    <td class="r">{{ $num($g['sold']) }}{!! $delta($g['sold'], $pg['sold']) !!}</td>
                    <td class="r {{ $net < 0 ? 'md-bad' : '' }}">{{ $net > 0 ? '+' : '' }}{{ $num($net) }}</td>
                    @if($showWeekCols)
                        @foreach(array_reverse($weekKeys) as $wk)
                            @php $gw = $g['weeks'][$wk] ?? null; @endphp
                            <td class="r">@if($gw){{ $gw['listed'] }} <span class="md-dim">/</span> {{ $gw['sold'] }}@else<span class="md-dim">&middot;</span>@endif</td>
                        @endforeach
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @endif

    {{-- Sold within 30 days, per pricer --}}
    <div class="md-box">
        <div class="md-h">Sold within 30 days of pricing</div>
        <div class="md-note">Same footing for everyone: items each person put into stock at {{ $storeLabel }} from {{ $stStart->format('M j') }} to {{ $stEnd->copy()->subDay()->format('M j') }}, and how many sold (any store) within 30 days of being priced. People with under 20 items are left out. Arrows compare with what they priced the 90 days before that.</div>
        @if(!$sellThrough)
            {!! $fail !!}
        @elseif(!$sellThrough['people'])
            <div class="md-empty">Nothing priced here in that window.</div>
        @else
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Pricer</th><th class="r">Items added</th><th class="r">Sold within 30 days</th><th class="r">Revenue</th></tr></thead>
            <tbody>
            @foreach($sellThrough['people'] as $uid => $sp)
                @php $pp = $stPrevPeople[$uid] ?? null; @endphp
                <tr>
                    <td class="nm">{{ $sp['name'] }}</td>
                    <td class="r">{{ $num($sp['added']) }}</td>
                    <td class="r">{{ number_format($sp['pct'], 1) }}%{!! $pp ? $deltaPts($sp['pct'], $pp['pct']) : '' !!}</td>
                    <td class="r">{{ $money($sp['revenue']) }}</td>
                </tr>
            @endforeach
                <tr>
                    <td class="nm">Whole store</td>
                    <td class="r"><strong>{{ $num($sellThrough['team']['added']) }}</strong></td>
                    <td class="r"><strong>{{ number_format($sellThrough['team']['pct'], 1) }}%</strong>{!! $deltaPts($sellThrough['team']['pct'], $sellThroughPrev['team']['pct'] ?? null) !!}</td>
                    <td class="r"><strong>{{ $money($sellThrough['team']['revenue']) }}</strong></td>
                </tr>
            </tbody>
        </table>
        </div>
        @endif
    </div>

    @if($sellThrough && $sellThrough['cols'] && $sellThrough['grid'])
    <div class="md-box">
        <div class="md-h">Who sells fastest, by category</div>
        <div class="md-key">
            <span><i style="background:rgba(52,120,220,.7)"></i>Sells faster than the store average</span>
            <span><i style="background:#f1efee"></i>About average</span>
            <span><i style="background:rgba(220,80,80,.7)"></i>Slower than average</span>
            <span><i style="border:2px solid #1e1f21"></i>Best in that category</span>
        </div>
        <div class="md-scroll">
        <table class="md-t md-grid">
            <thead>
                <tr><th></th><th class="c">All</th>
                    @foreach($sellThrough['cols'] as $fmt => $c)<th class="c">{{ $fmt }}</th>@endforeach
                </tr>
                <tr><td class="md-dim">store avg</td><td class="c md-dim">{{ number_format($sellThrough['team']['pct']) }}%</td>
                    @foreach($sellThrough['cols'] as $fmt => $c)<td class="c md-dim">{{ number_format($c['avg']) }}%</td>@endforeach
                </tr>
            </thead>
            <tbody>
            @foreach($sellThrough['people'] as $uid => $sp)
                @if(isset($sellThrough['grid'][$uid]))
                <tr>
                    <td class="nm">{{ $sp['name'] }}</td>
                    <td class="c">{{ number_format($sp['pct']) }}%</td>
                    @foreach($sellThrough['cols'] as $fmt => $c)
                        @php $cell = $sellThrough['grid'][$uid][$fmt] ?? null; $isBest = ($sellThrough['best'][$fmt]['best']['uid'] ?? null) === $uid; @endphp
                        <td class="c">@if($cell)<span class="{{ $isBest ? 'best' : '' }}" style="{{ $cellStyle($cell['pct'], $c['avg']) }}" title="{{ $sp['name'] }}: {{ $cell['sold'] }} of {{ $cell['added'] }} sold within 30 days">{{ number_format($cell['pct']) }}%</span>@else<span class="md-dim">&middot;</span>@endif</td>
                    @endforeach
                </tr>
                @endif
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="md-note" style="padding-top:8px;">% of the items each person priced ({{ $stStart->format('M j') }} to {{ $stEnd->copy()->subDay()->format('M j') }}) that sold within 30 days. Blank = fewer than 25 items in that category. Hover a cell for counts.</div>
    </div>

    <div class="md-box">
        <div class="md-h">Best person for each category</div>
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Category</th><th class="r">Store avg</th><th>Best</th><th>Runner-up</th><th>Lowest</th></tr></thead>
            <tbody>
            @foreach($sellThrough['cols'] as $fmt => $c)
                @php $b = $sellThrough['best'][$fmt] ?? null; @endphp
                @if($b && $b['best'])
                <tr>
                    <td class="nm">{{ $fmt }}</td>
                    <td class="r">{{ number_format($c['avg']) }}%</td>
                    <td><span class="md-good">{{ $b['best']['name'] }}</span> ({{ number_format($b['best']['pct']) }}%)</td>
                    <td>@if($b['runner']){{ $b['runner']['name'] }} ({{ number_format($b['runner']['pct']) }}%)@else<span class="md-dim">-</span>@endif</td>
                    <td>@if($b['worst'])<span class="md-bad">{{ $b['worst']['name'] }}</span> ({{ number_format($b['worst']['pct']) }}%)@else<span class="md-dim">-</span>@endif</td>
                </tr>
                @endif
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @endif

    {{-- Team, in the picked window --}}
    <div class="md-box">
        <div class="md-h">Your team, {{ $rangeLabel }}</div>
        <div class="md-note">Shifts are clock-ins at {{ $storeLabel }}. Late = opened the ERP more than {{ $lateMin }} minutes after their scheduled start. Priced = items they put into stock here in this window, clocked in or not; arrows compare with {{ $prevLabel }}. Value listed = what those items sell for. Sold so far = what the items they priced here in this window have actually sold for (final sales, returns taken off). Median price / item = the middle sale price of what they priced in this window, per category. Fixed by shelf count = items whose stock here a shelf count changed. Shipped = items in website and Discogs orders they marked shipped in the ERP; Discogs orders shipped on Discogs.com count for Nick.@if(!$shippedOk) Shipped counts couldn't load from the website.@endif</div>
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr>
                <th>Employee</th>
                <th class="r">Shifts</th>
                <th class="r">Avg shift</th>
                <th class="r">Priced</th>
                <th class="r">Priced / shift</th>
                <th class="r">Value listed</th>
                <th class="r">Sold so far</th>
                <th>Median price / item</th>
                <th class="r">Signups</th>
                <th class="r">Signups / shift</th>
                <th class="r">Fixed by shelf count</th>
                <th class="r">Shipped web</th>
                <th class="r">Shipped Discogs</th>
                <th class="r">Tasks done</th>
                <th class="r">In progress</th>
                <th class="r">Opened late</th>
                <th class="r">Said "I did it"</th>
                <th class="r">Said "I didn't"</th>
            </tr></thead>
            <tbody>
            @forelse($people as $uid => $p)
                <tr>
                    <td class="nm">{{ $p['name'] }}</td>
                    <td class="r">{{ $p['shifts'] }}</td>
                    <td class="r">{{ $p['shifts'] ? $hrs($p['hours'] / $p['shifts']) : '-' }}</td>
                    <td class="r">{{ $num($p['priced']) }}{!! $delta($p['priced'], $p['priced_prev']) !!}</td>
                    <td class="r">{{ $p['shifts'] ? number_format($p['priced'] / $p['shifts'], 1) : '-' }}</td>
                    <td class="r">{{ $p['value'] > 0 ? '$' . number_format($p['value']) : '-' }}@if($p['value'] > 0 || $p['value_prev'] > 0){!! $delta($p['value'], $p['value_prev']) !!}@endif</td>
                    <td class="r">
                        @if($p['revenue'] === null)
                            <span class="md-dim">-</span>
                        @elseif($p['sold'] > 0)
                            ${{ number_format($p['revenue']) }} <span class="md-dim">({{ $num($p['sold']) }} items)</span>
                        @else
                            <span class="md-dim">$0</span>
                        @endif
                    </td>
                    <td>
                        @forelse($medSort($mediansWindow['people'][$uid] ?? []) as $fmt => $med)
                            <span class="md-chip">{{ $fmt }} {{ $medMoney($med) }}</span>
                        @empty
                            <span class="md-dim">-</span>
                        @endforelse
                    </td>
                    <td class="r">{{ $num($p['signups']) }}</td>
                    <td class="r">{{ $p['shifts'] ? number_format($p['signups'] / $p['shifts'], 1) : '-' }}</td>
                    <td class="r">{{ $num($p['shelf_changed']) }}</td>
                    <td class="r">{{ $p['shipped_web'] === null ? '-' : $num($p['shipped_web']) }}</td>
                    <td class="r">{{ $p['shipped_discogs'] === null ? '-' : $num($p['shipped_discogs']) }}</td>
                    <td class="r">{{ $p['tasks_done'] }}</td>
                    <td class="r">{{ $p['tasks_in_progress'] }}</td>
                    <td class="r">
                        @if($p['late'] > 0)
                            <span class="md-bad">{{ $p['late'] }}</span> <span class="md-dim">of {{ $p['scheduled'] }}</span>
                        @elseif($p['scheduled'] > 0)
                            0 <span class="md-dim">of {{ $p['scheduled'] }}</span>
                        @else
                            <span class="md-dim">-</span>
                        @endif
                    </td>
                    <td class="r">{{ $p['said_done'] }}</td>
                    <td class="r">@if($p['said_not_done'] > 0)<span class="md-bad">{{ $p['said_not_done'] }}</span>@else 0 @endif</td>
                </tr>
            @empty
                <tr><td colspan="18" class="md-dim">No one is set up at {{ $storeLabel }} yet.</td></tr>
            @endforelse
            @if(!empty($mediansWindow['team']))
                <tr>
                    <td class="nm">Whole team</td>
                    <td colspan="5"></td>
                    <td class="r"><strong>${{ number_format(array_sum(array_map(function ($x) { return (float) $x['revenue']; }, $people))) }}</strong></td>
                    <td>
                        @foreach($medSort($mediansWindow['team']) as $fmt => $med)
                            <span class="md-chip">{{ $fmt }} {{ $medMoney($med) }}</span>
                        @endforeach
                    </td>
                    <td colspan="10"></td>
                </tr>
            @endif
            </tbody>
        </table>
        </div>
    </div>

    {{-- 1. Priced all time --}}
    <div class="md-box">
        <div class="md-h">Priced at {{ $storeLabel }}, all time</div>
        <div class="md-note">Everything each person has put into stock here, by format. Median price / item = the middle sale price of what they priced in each category (each copy counts once, $0 items left out). Signups are customer accounts they created, all time.</div>
        @if(!empty($errors['priced']))
            {!! $fail !!}
        @else
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Employee</th><th class="r">Items priced</th><th class="r">Value listed</th><th>Median price / item</th><th class="r">Customer signups</th><th>By format</th></tr></thead>
            <tbody>
            @forelse($people as $uid => $p)
                @if($p['priced_all'] > 0 || $p['signups_all'] > 0)
                <tr>
                    <td class="nm">{{ $p['name'] }}</td>
                    <td class="r">{{ $num($p['priced_all']) }}</td>
                    <td class="r">{{ $p['value_all'] > 0 ? '$' . number_format($p['value_all']) : '-' }}</td>
                    <td>
                        @forelse($medSort($medians['people'][$uid] ?? []) as $fmt => $med)
                            <span class="md-chip">{{ $fmt }} {{ $medMoney($med) }}</span>
                        @empty
                            <span class="md-dim">-</span>
                        @endforelse
                    </td>
                    <td class="r">{{ $num($p['signups_all']) }}</td>
                    <td>
                        @foreach(($priced['people'][$uid]['formats'] ?? []) as $fmt => $q)
                            <span class="md-chip">{{ $fmt }} {{ $num($q) }}</span>
                        @endforeach
                    </td>
                </tr>
                @endif
            @empty
                <tr><td colspan="6" class="md-dim">Nothing yet.</td></tr>
            @endforelse
            @if($priced['total'] > 0)
                <tr>
                    <td class="nm">Whole team</td>
                    <td class="r"><strong>{{ $num($priced['total']) }}</strong></td>
                    <td class="r"><strong>${{ number_format(array_sum(array_column($people, 'value_all'))) }}</strong></td>
                    <td>
                        @foreach($medSort($medians['team'] ?? []) as $fmt => $med)
                            <span class="md-chip">{{ $fmt }} {{ $medMoney($med) }}</span>
                        @endforeach
                    </td>
                    <td class="r"><strong>{{ $num(array_sum(array_column($people, 'signups_all'))) }}</strong></td>
                    <td>
                        @foreach(array_slice($priced['formats'], 0, 12, true) as $fmt => $q)
                            <span class="md-chip">{{ $fmt }} {{ $num($q) }}</span>
                        @endforeach
                    </td>
                </tr>
            @endif
            </tbody>
        </table>
        </div>
        @endif
    </div>

    {{-- 1b. Sold % and time to sell per genre --}}
    <div class="md-box">
        <div class="md-h">Sold % and time to sell, by genre (all time)</div>
        <div class="md-note">
            Of what was priced at {{ $storeLabel }}, how much has sold and how many days it took on average.
            <form method="get" action="{{ url('/manager-dashboard') }}" style="display:inline-block; margin-left:8px;">
                @if($canSwitch)<input type="hidden" name="store" value="{{ $store }}">@endif
                @foreach($win as $wk => $wv)<input type="hidden" name="{{ $wk }}" value="{{ $wv }}">@endforeach
                <select name="employee" class="md-sel" onchange="this.form.submit()">
                    <option value="">Whole store</option>
                    @foreach($roster as $rid => $rname)
                        <option value="{{ $rid }}" {{ $rid === $employeeId ? 'selected' : '' }}>Priced by {{ $rname }}</option>
                    @endforeach
                </select>
            </form>
        </div>
        @if(!empty($errors['genres']))
            {!! $fail !!}
        @elseif(empty($genres))
            <div class="md-empty">Not enough priced yet to show.</div>
        @else
        <div class="md-scroll" style="max-height:520px; overflow-y:auto;">
        <table class="md-t">
            <thead><tr><th>Format</th><th>Genre</th><th class="r">Priced</th><th class="r">Sold</th><th class="r">Sold %</th><th class="r">Avg days to sell</th></tr></thead>
            <tbody>
            @foreach($genres as $g)
                <tr>
                    <td>{{ $g['format'] }}</td>
                    <td class="nm">{{ $g['genre'] }}</td>
                    <td class="r">{{ $num($g['priced']) }}</td>
                    <td class="r">{{ $num($g['sold']) }}</td>
                    <td class="r">{{ $g['pct'] }}%</td>
                    <td class="r">{{ $g['days'] === null ? '-' : number_format($g['days'], 0) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
    </div>

    <div class="md-two">
        {{-- 8. Priced per day --}}
        <div class="md-box">
            <div class="md-h">Items priced at {{ $storeLabel }} each day</div>
            @if(!empty($errors['daily']))
                {!! $fail !!}
            @else
            <div class="md-scroll" style="max-height:440px; overflow-y:auto;">
            <table class="md-t">
                <thead><tr><th>Day</th><th class="r">Total</th><th>Who</th></tr></thead>
                <tbody>
                @foreach($daily as $d => $row)
                    <tr>
                        <td class="nm">{{ \Carbon\Carbon::parse($d)->format('D, M j') }}</td>
                        <td class="r">@if($row['total'] > 0)<strong>{{ $num($row['total']) }}</strong>@else<span class="md-dim">0</span>@endif</td>
                        <td>
                            @foreach($row['who'] as $wn => $wq)
                                <span class="md-chip">{{ $wn }} {{ $num($wq) }}</span>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>

        {{-- 9. Low stock --}}
        <div class="md-box">
            <div class="md-h">Low in stock</div>
            <div class="md-note">Sells about once a week or more at {{ $storeLabel }} and has under {{ $lowWeeks }} weeks left on hand.</div>
            @if(!empty($errors['low']))
                {!! $fail !!}
            @elseif(empty($low))
                <div class="md-empty">Nothing is running low right now.</div>
            @else
            <div class="md-scroll" style="max-height:440px; overflow-y:auto;">
            <table class="md-t">
                <thead><tr><th>Category</th><th class="r">Sells / week</th><th class="r">On hand</th><th class="r">Weeks left</th></tr></thead>
                <tbody>
                @foreach($low as $l)
                    <tr>
                        <td class="nm">{{ $l['format'] }}@if($l['whole']) <span class="md-dim">(whole category)</span>@else<span class="md-dim">:</span> {{ $l['genre'] }}@endif</td>
                        <td class="r">{{ number_format($l['weekly'], 1) }}</td>
                        <td class="r">{{ $num($l['on_hand']) }}</td>
                        <td class="r"><span class="{{ $l['weeks'] < 2 ? 'md-bad' : '' }}">{{ number_format($l['weeks'], 1) }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>
    </div>

    {{-- 2 + 3. Shifts --}}
    <div class="md-box">
        <div class="md-h">Shifts at {{ $storeLabel }}, {{ $rangeLabel }}</div>
        <div class="md-note">How long each shift was, and what was priced and how many customers were signed up during it.</div>
        @if(!empty($errors['shifts']))
            {!! $fail !!}
        @elseif(empty($shiftRows))
            <div class="md-empty">No clock-ins at {{ $storeLabel }} in this window.</div>
        @else
        <div class="md-scroll" style="max-height:520px; overflow-y:auto;">
        <table class="md-t">
            <thead><tr><th>Day</th><th>Employee</th><th>In</th><th>Out</th><th class="r">Length</th><th class="r">Priced</th><th class="r">Priced / hour</th><th class="r">Signups</th></tr></thead>
            <tbody>
            @foreach($shiftRows as $s)
                <tr>
                    <td class="nm">{{ date('D, M j', $s['in']) }}</td>
                    <td>{{ $s['name'] }}</td>
                    <td>{{ date('g:ia', $s['in']) }}</td>
                    <td>
                        @if($s['open'])
                            <span class="md-good">On shift now</span>
                        @elseif($s['missed'])
                            <span class="md-bad">No clock-out</span>
                        @else
                            {{ date('g:ia', $s['out']) }}
                        @endif
                    </td>
                    <td class="r">{{ $hrs($s['hours']) }}</td>
                    <td class="r">{{ $num($s['priced']) }}</td>
                    <td class="r">{{ $s['per_hour'] === null ? '-' : number_format($s['per_hour'], 1) }}</td>
                    <td class="r">{{ $s['signups'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
    </div>

    <div class="md-two">
        {{-- 5. Late opens --}}
        <div class="md-box">
            <div class="md-h">Opened the ERP late</div>
            <div class="md-note">First login or clock-in of the day, more than {{ $lateMin }} minutes after the scheduled start.</div>
            @if(!empty($errors['late']))
                {!! $fail !!}
            @elseif(empty($late['rows']))
                <div class="md-empty">No late starts, {{ $rangeLabel }}.</div>
            @else
            <div class="md-scroll" style="max-height:400px; overflow-y:auto;">
            <table class="md-t">
                <thead><tr><th>Day</th><th>Employee</th><th>Scheduled</th><th>Opened</th><th class="r">Late by</th></tr></thead>
                <tbody>
                @foreach($late['rows'] as $lr)
                    <tr>
                        <td class="nm">{{ date('D, M j', $lr['start']) }}</td>
                        <td>{{ $lr['name'] }}</td>
                        <td>{{ date('g:ia', $lr['start']) }}</td>
                        <td>{{ date('g:ia', $lr['opened']) }}</td>
                        <td class="r md-bad">{{ $lr['min'] >= 60 ? floor($lr['min'] / 60) . 'h ' . ($lr['min'] % 60) . 'm' : $lr['min'] . ' min' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>

        {{-- 6. Said they didn't do it --}}
        <div class="md-box">
            <div class="md-h">Tasks marked "I didn't do it" at close</div>
            <div class="md-note">What people answered about their assigned tasks when closing the register.</div>
            @if(!empty($errors['checkins']))
                {!! $fail !!}
            @elseif(empty($checkins['not_done']))
                <div class="md-empty">No "I didn't do it" answers, {{ $rangeLabel }}.</div>
            @else
            <div class="md-scroll" style="max-height:400px; overflow-y:auto;">
            <table class="md-t">
                <thead><tr><th>Day</th><th>Employee</th><th>Task</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach($checkins['not_done'] as $nd)
                    <tr>
                        <td class="nm">{{ date('D, M j', $nd['at']) }}</td>
                        <td>{{ $nd['name'] }}</td>
                        <td>{{ $nd['task'] }}</td>
                        <td>{{ $nd['reason'] ?: '-' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>
    </div>

    {{-- 4. Tasks in progress --}}
    <div class="md-box">
        <div class="md-h">Tasks in progress</div>
        @if(!empty($errors['tasks']))
            {!! $fail !!}
        @elseif(empty($tasks['in_progress_list']))
            <div class="md-empty">Nothing is marked in progress right now.</div>
        @else
        <div class="md-scroll">
        <table class="md-t">
            <thead><tr><th>Task</th><th>Who</th></tr></thead>
            <tbody>
            @foreach($tasks['in_progress_list'] as $ip)
                <tr><td>{{ $ip['title'] }}</td><td>{{ $ip['who'] ?: '-' }}</td></tr>
            @endforeach
            </tbody>
        </table>
        </div>
        @endif
        <div class="md-note" style="padding-top:8px;"><a href="{{ url('/tasks') }}">Open Tasks</a></div>
    </div>

</div>
</section>
@endsection
