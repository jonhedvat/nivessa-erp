@extends('layouts.app')
@section('title', 'Shelf Count')

@section('content')
<style>
.sh-wrap { max-width: 1280px; margin: 0 auto; padding: 10px 16px 40px; color: #1F1B16; }
.sh-wrap h1 { font-size: 22px; font-weight: 700; margin: 0 0 2px; }
.sh-sub { color: #2B2620; font-size: 14px; margin: 0 0 8px; }
.sh-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 8px; }
.sh-tile { display: block; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 9px 11px; text-decoration: none; color: #1F1B16; }
.sh-tile b { font-size: 15px; display: block; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sh-bar { height: 5px; background: #F1EADF; border-radius: 3px; margin: 5px 0 4px; overflow: hidden; }
.sh-bar span { display: block; height: 100%; background: #2E6B2E; }
.sh-small { color: #2B2620; font-size: 12px; }
.sh-row { display: flex; gap: 8px; margin: 0 0 10px; align-items: center; }
.sh-find { display: flex; gap: 8px; margin: 0 0 6px; }
.sh-find input { flex: 1; height: 46px; font-size: 17px; border: 2px solid #1F1B16; border-radius: 10px; padding: 0 12px; background: #fff; }
.sh-res { margin: 0 0 12px; }
.sh-hit { display: block; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 9px 12px; margin-bottom: 6px; text-decoration: none; color: #1F1B16; }
.sh-hit:hover { border-color: #2E6B2E; text-decoration: none; color: #1F1B16; }
.sh-hit .w { font-weight: 700; color: #2E6B2E; font-size: 14px; }
.sh-row select { height: 40px; font-size: 15px; border: 1px solid #E1D7C4; border-radius: 10px; padding: 0 10px; }
</style>
<div class="sh-wrap">
    @include('report._count_tabs', ['ctOn' => 'count'])
    <h1>What are you counting?</h1>
    <p class="sh-sub">{{ $done }} of {{ $shelves }} shelves counted in the last {{ $dueDays }} days. Pick a type, then pick the shelf you're standing at.</p>
    <form class="sh-row" method="get">
        <select name="location_id" onchange="this.form.submit()">@foreach ($locations as $id => $nm)<option value="{{ $id }}" {{ $id == $loc ? 'selected' : '' }}>{{ ucfirst($nm) }}</option>@endforeach</select>
        <a class="sh-small" href="/reports/shelf-count?location_id={{ $loc }}&kind=all">See every shelf and its last count</a>
    </form>
    @if (preg_match('/warehouse|discogs/i', (string) ($locations[$loc] ?? '')))
    <a href="/reports/shelf-count/kallax?location_id={{ $loc }}" style="display:block;background:#F2FAF2;border:2px solid #2E6B2E;border-radius:12px;padding:12px 14px;margin:0 0 12px;text-decoration:none;color:#1F1B16">
        <b style="font-size:17px;display:block">Count by kallax &rarr;</b>
        <span class="sh-small" style="font-size:14px">Go kallax by kallax (FL214, GL125...). See each record's photo and tap Here or Not here.</span>
    </a>
    @endif
    <div class="sh-find"><input id="shQ" type="search" placeholder="Find a record: artist, title or Nivessa SKU" autocomplete="off" enterkeyhint="search"></div>
    <div class="sh-res" id="shRes"></div>
    <div style="background:#fff;border:1px solid #E6DCCF;border-radius:12px;padding:12px 14px;margin:0 0 12px">
        <b style="font-size:17px;display:block;margin-bottom:6px">Who counted here in the last {{ $dueDays }} days</b>
        @forelse ($who as $nm => $w)
            <div style="font-size:14px;padding:3px 0;border-top:1px solid #F1EADF"><b style="display:inline-block;min-width:120px">{{ $nm }}</b> {{ number_format($w['n']) }} {{ $w['n'] == 1 ? 'title' : 'titles' }}, last count {{ \Carbon\Carbon::parse($w['last'])->format('m/d/y') }}</div>
        @empty
            <div style="font-size:14px;color:#8E1B1B;font-weight:700">Nobody has counted at this store in the last {{ $dueDays }} days.</div>
        @endforelse
    </div>
    @if (!empty($yearEnd))
    <div style="background:#EAF3FB;border:2px solid #2B6CB0;border-radius:12px;padding:12px 14px;margin:0 0 12px">
        <b style="font-size:17px;display:block;margin-bottom:2px">Year-end count: do sealed first</b>
        <span class="sh-small" style="font-size:14px">For taxes we need every sealed record, CD and cassette counted by 12/31/26. Count these before anything else.</span>
        <div class="sh-grid" style="margin-top:8px">
        @foreach ($yearEnd as $y)
            @php $yp = $y['titles'] ? min(100, round(100 * $y['counted'] / $y['titles'])) : 0; @endphp
            <a class="sh-tile" style="border-color:#2B6CB0" href="/reports/shelf-count?location_id={{ $loc }}&kind={{ $y['kind'] }}">
                <b>{{ $y['name'] }}</b>
                <div class="sh-bar"><span style="width:{{ $yp }}%"></span></div>
                <span class="sh-small">{{ number_format($y['counted']) }} of {{ number_format($y['titles']) }} titles counted ({{ $yp }}%)</span>
            </a>
        @endforeach
        </div>
    </div>
    @endif
    <div class="sh-grid">
        <a class="sh-tile" href="/reports/reorder?format=comics&location_id={{ $loc }}">@php $cp = $comics['series'] ? min(100, round(100 * $comics['recent'] / $comics['series'])) : 0; @endphp<b>Comics &amp; magazines</b><div class="sh-bar"><span style="width:{{ $cp }}%"></span></div><span class="sh-small">{{ $comics['recent'] }}/{{ $comics['series'] }} series{{ $comics['last'] ? ', last ' . \Carbon\Carbon::parse($comics['last'])->format('m/d/y') : ', never' }}</span></a>
        @foreach ($tiles as $t)
            @php $pct = $t['shelves'] ? round(100 * ($t['done'] ?? 0) / $t['shelves']) : 0; @endphp
            <a class="sh-tile" href="/reports/shelf-count?location_id={{ $loc }}&kind={{ $t['kind'] }}">
                <b>{{ $t['name'] }}</b>
                <div class="sh-bar"><span style="width:{{ $pct }}%"></span></div>
                <span class="sh-small">{{ $t['done'] ?? 0 }}/{{ $t['shelves'] }} shelves{{ !empty($t['last']) ? ', last ' . \Carbon\Carbon::parse($t['last'])->format('m/d/y') . (!empty($t['last_by']) ? ' by ' . $t['last_by'] : '') : ', never' }}</span>
                @if (!empty($t['priority']))<br><span class="sh-small" style="color:#8E1B1B;font-weight:700">{{ $t['priority'] }} high priority {{ $t['priority'] == 1 ? 'shelf' : 'shelves' }}</span>@endif
            </a>
        @endforeach
    </div>
</div>
@endsection

@section('javascript')
<script>
// Search by artist, title or SKU (Jon 12/8): shows the shelf it's filed on here; tap to count that bin.
(function () {
    var LOC = {{ (int) $loc }}, el = document.getElementById('shQ'), box = document.getElementById('shRes'), t = null, seq = 0;
    function esc(x) { var d = document.createElement('div'); d.textContent = x == null ? '' : String(x); return d.innerHTML; }
    function d8(x) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(x || ''); return m ? m[2] + '/' + m[3] + '/' + m[1].slice(2) : ''; }
    function go() {
        var q = el.value.trim(), my = ++seq;
        if (q.length < 2) { box.innerHTML = ''; return; }
        box.innerHTML = '<div class="sh-small">Searching...</div>';
        fetch('/reports/shelf-count/find?location_id=' + LOC + '&q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                if (my !== seq) return;
                if (!j.items.length) { box.innerHTML = '<div class="sh-small" style="font-size:14px">Nothing in stock at this store matches "' + esc(q) + '".</div>'; return; }
                box.innerHTML = j.items.map(function (i) {
                    var nm = (i.artist && (i.name || '').toLowerCase().indexOf(String(i.artist).toLowerCase()) === -1 ? i.artist + ' - ' : '') + i.name;
                    var info = [i.nsku ? '#' + esc(i.nsku) : '', i.price != null ? '$' + Number(i.price).toFixed(2) : '', 'ERP ' + i.qty, i.spot ? 'spot ' + esc(i.spot) : '',
                        i.counted ? 'counted ' + d8(i.counted) + (i.counted_by ? ' by ' + esc(i.counted_by) : '') : 'not counted yet'].filter(Boolean).join(' · ');
                    var inner = '<b style="font-size:15px">' + esc(nm) + '</b><div class="w">' + esc(i.shelf) + (i.kind ? ' →' : '') + '</div><div class="sh-small">' + info + '</div>';
                    return i.kind ? '<a class="sh-hit" href="/reports/shelf-count/bin?location_id=' + LOC + '&kind=' + encodeURIComponent(i.kind) + '&sub=' + i.sub + '&find=' + encodeURIComponent(i.artist || i.name || '') + '">' + inner + '</a>'
                        : '<div class="sh-hit">' + inner + '</div>';
                }).join('') + (j.items.length >= 40 ? '<div class="sh-small">Showing the first 40. Type more to narrow it down.</div>' : '');
            }, function () { if (my === seq) box.innerHTML = '<div class="sh-small" style="color:#8E1B1B">Search failed. Check the connection.</div>'; });
    }
    el.addEventListener('input', function () { clearTimeout(t); t = setTimeout(go, 300); });
    el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(t); go(); } });
})();
</script>
@endsection
