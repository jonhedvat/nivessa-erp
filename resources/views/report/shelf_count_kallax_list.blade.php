@extends('layouts.app')
@section('title', 'Count by Kallax')

@section('content')
<style>
.kx-wrap { max-width: 1100px; margin: 0 auto; padding: 10px 16px 40px; color: #1F1B16; }
.kx-wrap h1 { font-size: 22px; font-weight: 700; margin: 0 0 2px; }
.kx-sub { color: #2B2620; font-size: 14px; margin: 0 0 10px; }
.kx-row { display: flex; gap: 8px; margin: 0 0 10px; align-items: center; flex-wrap: wrap; }
.kx-row select { height: 40px; font-size: 15px; border: 1px solid #E1D7C4; border-radius: 10px; padding: 0 10px; }
.kx-find { flex: 1; min-width: 200px; height: 46px; font-size: 17px; border: 2px solid #1F1B16; border-radius: 10px; padding: 0 12px; background: #fff; }
.kx-go { display: inline-flex; align-items: center; height: 46px; padding: 0 16px; border-radius: 10px; background: #2E6B2E; color: #fff !important; font-weight: 700; font-size: 15px; text-decoration: none !important; }
.kx-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
.kx-tile { display: block; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 9px 11px; text-decoration: none !important; color: #1F1B16 !important; }
/* Names wrap to 2 lines instead of cutting off (Jon 12/10). */
.kx-tile b { font-size: 15px; line-height: 1.2; min-height: 2.4em; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
.kx-tile.done { border-color: #2E6B2E; background: #F2FAF2; }
.kx-tile.part { border-color: #C58A00; background: #FFF9EA; }
.kx-bar { height: 5px; background: #F1EADF; border-radius: 3px; margin: 5px 0 4px; overflow: hidden; }
.kx-bar span { display: block; height: 100%; background: #2E6B2E; }
.kx-small { color: #2B2620; font-size: 12px; }
.kx-stats { display: block; color: #5A4E40; font-size: 12px; margin-top: 2px; }
.kx-h { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin: 16px 0 6px; font-weight: 700; }
</style>
<div class="kx-wrap">
    @include('report._count_tabs', ['ctOn' => 'count'])
    <a class="kx-small" href="/reports/shelf-count?location_id={{ $loc }}">Back to Shelf Count</a>
    <h1>Count by kallax</h1>
    @php
        $titles = array_sum(array_column($cubes, 'titles'));
        $checked = array_sum(array_map(function ($c) { return $c['checked'] ?? 0; }, $cubes));
        $doneCubes = count(array_filter($cubes, function ($c) { return ($c['checked'] ?? 0) >= $c['titles']; }));
        $firstOpen = null;
        foreach ($cubes as $c) { if ($c['key'] !== '' && ($c['checked'] ?? 0) < $c['titles']) { $firstOpen = $c; break; } }
    @endphp
    <p class="kx-sub">{{ number_format($checked) }} of {{ number_format($titles) }} records checked in the last {{ $dueDays }} days. {{ $doneCubes }} of {{ count($cubes) }} kallaxes done. Open a kallax, look at each photo and tap <b>Here</b> or <b>Not here</b>.</p>
    <div class="kx-row">
        <form method="get" style="margin:0"><select name="location_id" onchange="var w=/warehouse|discogs/i.test(this.options[this.selectedIndex].text);this.form.action=w?'/reports/shelf-count/kallax':'/reports/shelf-count';this.form.submit()">@foreach ($locations as $id => $nm)<option value="{{ $id }}" {{ $id == $loc ? 'selected' : '' }}>{{ ucfirst($nm) }}</option>@endforeach</select></form>
        <input class="kx-find" id="kxQ" type="search" placeholder="Go to kallax (like FL214)" autocomplete="off" enterkeyhint="go">
        @if ($firstOpen)<a class="kx-go" href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($firstOpen['key']) }}">Start at {{ $firstOpen['label'] }}</a>@endif
    </div>
    <div id="kxGrid">
    @php $group = null; @endphp
    @foreach ($cubes as $c)
        @php $g = $c['key'] === '' ? 'No code' : (strpos($c['key'], 'NOLOC') === 0 ? 'No location (grouped by ERP genre)' : (preg_match('/^[A-Z]+/', $c['key'], $m) && in_array($m[0], ['FL', 'GL', 'HWA', 'PICO', 'HW'], true) ? $m[0] : 'Other')); @endphp
        @if ($g !== $group)
            @if ($group !== null)</div>@endif
            <div class="kx-h">{{ $g }}</div><div class="kx-grid">
            @php $group = $g; @endphp
        @endif
        @php $ck = $c['checked'] ?? 0; $pc = $c['titles'] ? min(100, round(100 * $ck / $c['titles'])) : 0; @endphp
        <a class="kx-tile {{ $ck >= $c['titles'] ? 'done' : ($ck ? 'part' : '') }}" data-k="{{ $c['key'] }}" href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($c['key']) }}">
            <b title="{{ $c['label'] }}">{{ strpos($c['key'], 'NOLOC') === 0 ? preg_replace('/^No location · /u', '', $c['label']) : $c['label'] }}</b>
            <div class="kx-bar"><span style="width:{{ $pc }}%"></span></div>
            <span class="kx-small">{{ $ck }}/{{ $c['titles'] }} checked{{ !empty($c['last']) ? ', ' . \Carbon\Carbon::parse($c['last'])->format('m/d') . ($c['last_by'] ? ' ' . $c['last_by'] : '') : '' }}</span>
            <span class="kx-stats">Median {{ isset($c['median']) ? '$' . number_format($c['median'], 2) : '—' }} · Total ${{ number_format($c['value'] ?? 0) }} · Sold {{ isset($c['sold']) ? number_format($c['sold']) : '—' }}{{ isset($c['sold_all']) ? ' (' . number_format($c['sold_all']) . ' all time)' : '' }}</span>
        </a>
    @endforeach
    @if ($group !== null)</div>@endif
    </div>
</div>
@endsection

@section('javascript')
<script>
(function () {
    var q = document.getElementById('kxQ'), tiles = [].slice.call(document.querySelectorAll('.kx-tile'));
    function key(v) { return String(v || '').toUpperCase().replace(/[^A-Z0-9]/g, ''); }
    q.addEventListener('input', function () {
        var k = key(q.value);
        tiles.forEach(function (t) { t.style.display = !k || t.getAttribute('data-k').indexOf(k) === 0 ? '' : 'none'; });
    });
    q.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        var k = key(q.value), hit = tiles.filter(function (t) { return t.getAttribute('data-k') === k; })[0] || tiles.filter(function (t) { return t.style.display !== 'none'; })[0];
        if (hit) location.href = hit.href;
    });
})();
</script>
@endsection
