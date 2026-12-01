@extends('layouts.app')
@section('title', 'Pull List: ' . $spec['title'])

@section('content')
@php
    $groups = collect($rows)->groupBy('where');
    $money = function ($v) { return $v === null ? '' : '$' . number_format($v, 2); };
@endphp
<style>
    .pl-head h1 { margin:0 0 4px; font-size:24px; }
    .pl-head p { margin:0 0 8px; font-size:15px; color:#222; }
    .pl-steps { margin:0 0 10px; padding-left:20px; font-size:14px; }
    .pl-sum { display:flex; flex-wrap:wrap; gap:18px; font-size:15px; margin:6px 0 14px; }
    .pl-sum b { font-size:17px; }
    .pl-filter { display:flex; gap:8px; margin-bottom:10px; }
    .pl-filter button { border:1px solid #ccc; background:#fff; border-radius:14px; padding:3px 12px; font-size:13px; }
    .pl-filter button.active { background:#3B2E2A; color:#FFEE94; border-color:#3B2E2A; }
    h3.pl-where { background:#FFEE94; padding:6px 10px; border-radius:4px; font-size:17px; margin:18px 0 6px; }
    table.pl { width:100%; font-size:14px; background:#fff; }
    table.pl th { background:#3B2E2A; color:#FFEE94; font-size:12px; padding:6px; cursor:pointer; user-select:none; white-space:nowrap; }
    table.pl th .pl-arrow { color:#fff; font-size:10px; margin-left:3px; }
    table.pl td { vertical-align:middle !important; padding:6px !important; border-top:1px solid #e5e5e5; }
    table.pl img { width:110px; height:110px; object-fit:cover; border-radius:4px; display:block; box-shadow:0 1px 3px rgba(0,0,0,.25); }
    .pl-noimg { width:110px; height:110px; background:#eee; border-radius:3px; display:flex; align-items:center; justify-content:center; font-size:11px; color:#444; }
    table.pl tr.done td { background:#eef8ee; }
    table.pl tr.cf td { background:#fdecec; }
    td.pl-action { width:150px; min-width:150px; }
    td.pl-status { width:110px; }
    table.pl td.pl-action, table.pl td.pl-status, table.pl th:nth-child(1), table.pl th:nth-child(2) { border-right:2px solid #3B2E2A; }
    table.pl th:nth-child(1), table.pl th:nth-child(2) { border-right-color:#FFEE94; }
    .pl-btns { display:flex; gap:6px; }
    .pl-btns button { flex:1; border:0; border-radius:4px; padding:6px 4px; font-size:12px; font-weight:700; white-space:nowrap; color:#fff; }
    .pl-b-pick { background:#2e7d32; } .pl-b-cf { background:#b91c1c; }
    .pl-undo { border:0; background:none; color:#333; text-decoration:underline; font-size:12px; padding:4px 0 0; display:block; }
    tr:not(.done):not(.cf) .pl-undo { display:none; }
    table.pl td.pl-grade { white-space:nowrap; }
    table.pl td a { color:#1a1a1a; font-weight:600; }
    .pl-chip { display:inline-flex; align-items:center; gap:7px; font-size:14px; font-weight:700; color:#555; white-space:nowrap; }
    .pl-chip::before { content:""; width:11px; height:11px; border-radius:50%; background:#c4c4c4; flex:none; }
    tr.done .pl-chip { color:#1b5e20; } tr.done .pl-chip::before { background:#2e7d32; }
    tr.cf .pl-chip { color:#b91c1c; } tr.cf .pl-chip::before { background:#b91c1c; }
    table.pl input[type=checkbox] { width:22px; height:22px; }
    table.pl textarea { width:100%; min-width:160px; font-size:13px; padding:4px; border:1px solid #ccc; border-radius:3px; }
    .pl-who { font-size:11px; color:#444; }
    .pl-r { text-align:right; white-space:nowrap; }
    .pl-sku { font-size:12px; color:#333; word-break:break-all; }
    .pl-warn { color:#b71c1c; font-weight:600; }
</style>
<section class="content">
  <div class="box box-solid"><div class="box-body">
    <div class="pl-head">
        <p style="margin:0 0 6px"><a href="/pull-lists">All pull lists</a></p>
        <h1>Pull List: {{ $spec['title'] }}</h1>
        <p>{{ count($rows) }} records for {{ $spec['due'] }}.</p>
        <ul class="pl-steps">@foreach($spec['steps'] as $s)<li>{{ $s }}</li>@endforeach</ul>
    </div>
    <div class="pl-sum">
        <span>Picked <b id="pl-count">{{ $tot['picked'] }}</b> of {{ count($rows) }}</span>
        <span>Can't find <b id="pl-cf">{{ $tot['cant_find'] }}</b></span>
    </div>
    <div class="pl-filter">
        <button type="button" class="active" data-f="all">All</button>
        <button type="button" data-f="todo">Not picked</button>
        <button type="button" data-f="done">Picked</button>
        <button type="button" data-f="cf">Can't find</button>
        <button type="button" data-f="notes">Has a note</button>
    </div>

    @foreach($groups as $where => $list)
    <h3 class="pl-where">{{ $where }} · {{ count($list) }} records</h3>
    <div style="overflow-x:auto">
    <table class="table pl">
        <thead><tr>
            <th>Action</th><th>Status</th><th>Cover</th><th>Bin / Section</th><th>Artist</th><th>Title</th><th>Grade</th>
            <th class="pl-r">Our price</th><th class="pl-r">{{ $spec['customer'] }} price</th>
            @if($canSeeCost)<th class="pl-r">Our cost</th>@endif
            <th>In stock</th><th>Last counted</th><th>SKU</th><th>Note</th>
        </tr></thead>
        <tbody>
        @foreach($list as $r)
        <tr data-sku="{{ $r['sku'] }}" data-status="{{ $r['status'] }}" class="{{ $r['status'] === 'picked' ? 'done' : ($r['status'] === 'cant_find' ? 'cf' : '') }}" data-note="{{ $r['note'] !== '' ? 1 : 0 }}">
            <td class="pl-action"><div class="pl-btns">
                <button type="button" class="pl-set pl-b-pick" data-s="picked">Picked</button>
                <button type="button" class="pl-set pl-b-cf" data-s="cant_find">Can't find</button>
                </div><button type="button" class="pl-set pl-undo" data-s="">Undo</button></td>
            <td class="pl-status"><span class="pl-chip">{{ $r['status'] === 'picked' ? 'Picked' : ($r['status'] === 'cant_find' ? "Can't find" : 'Not picked') }}</span></td>
            <td>@if($r['image'])<img src="{{ $r['image'] }}" alt="" loading="lazy">@else<div class="pl-noimg">No cover</div>@endif</td>
            <td>{{ $r['section'] }}</td>
            <td>{{ $r['artist'] }}</td>
            <td>@if($r['product_id'])<a href="/products/{{ $r['product_id'] }}/edit" target="_blank">{{ $r['title'] }}</a>@else{{ $r['title'] }}@endif
                @if($r['replaces'] !== '')<div class="pl-who">Replaces {{ $r['replaces'] }}</div>@endif</td>
            <td class="pl-grade">{{ $r['grade'] !== '' ? $r['grade'] : 'Not graded' }}</td>
            <td class="pl-r">{{ $money($r['our_price']) }}</td>
            <td class="pl-r">{{ $money($r['client_price']) }}</td>
            @if($canSeeCost)<td class="pl-r">{{ $money($r['cost']) }}</td>@endif
            <td class="pl-stock pl-r" style="font-size:16px;font-weight:700">@if($r['in_stock'] > 0){{ $r['in_stock'] }}@else<span class="pl-warn">0</span>@endif</td>
            <td style="white-space:nowrap">{{ $r['counted'] ? \Carbon\Carbon::parse($r['counted']['at'])->format('m/d/y') : 'Never' }}</td>
            <td class="pl-sku">{{ $r['sku'] }}</td>
            <td><textarea class="pl-note" rows="2" placeholder="Missing? Swapped? Write it here">{{ $r['note'] }}</textarea>
                <div class="pl-who">@if($r['by'] !== ''){{ $r['by'] }}, {{ $r['at'] }}@endif</div></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @endforeach
    @if($isOwner)
    <div class="pl-sum" style="margin-top:16px;border-top:2px solid #3B2E2A;padding-top:10px">
        <span>Totals:</span>
        <span>{{ $spec['customer'] }} pays <b>{{ $money($tot['client']) }}</b></span>
        <span>Our price <b>{{ $money($tot['ours']) }}</b></span>
        <span>Our cost <b>{{ $money($tot['cost']) }}</b></span>
        <span>Profit <b>{{ $money($tot['client'] - $tot['cost']) }}</b></span>
    </div>
    @endif
  </div></div>
</section>
@endsection

@section('javascript')
<script>
(function () {
    var CSRF = "{{ csrf_token() }}";
    var URL = "/pull-lists/{{ $spec['slug'] }}/save";
    function save(tr, data) {
        data._token = CSRF; data.sku = tr.dataset.sku;
        return $.post(URL, data).done(function (r) {
            if (r && r.ok) tr.querySelector('.pl-who').textContent = r.by + ', ' + r.at;
        }).fail(function () { toastr.error('Could not save. Check your connection and try again.'); });
    }
    function recount() {
        document.getElementById('pl-count').textContent = document.querySelectorAll('tr[data-status="picked"]').length;
        document.getElementById('pl-cf').textContent = document.querySelectorAll('tr[data-status="cant_find"]').length;
    }
    var LABEL = { picked: 'Picked', cant_find: "Can't find", '': 'Not picked' };
    document.querySelectorAll('.pl-set').forEach(function (b) {
        b.addEventListener('click', function () {
            var tr = b.closest('tr'), s = b.dataset.s;
            tr.dataset.status = s;
            tr.classList.toggle('done', s === 'picked'); tr.classList.toggle('cf', s === 'cant_find');
            tr.querySelector('.pl-chip').textContent = LABEL[s];
            recount();
            save(tr, { status: s });
            if (s === 'cant_find') { var ta = tr.querySelector('.pl-note'); if (ta && !ta.value) ta.focus(); }
        });
    });
    document.querySelectorAll('.pl-note').forEach(function (ta) {
        var last = ta.value;
        ta.addEventListener('blur', function () {
            if (ta.value === last) return; last = ta.value;
            var tr = ta.closest('tr'); tr.dataset.note = ta.value.trim() ? 1 : 0;
            save(tr, { note: ta.value });
        });
    });
    // Click any column header to sort that section; click again to reverse.
    document.querySelectorAll('table.pl').forEach(function (table) {
        var ths = table.querySelectorAll('thead th');
        ths.forEach(function (th, i) {
            th.addEventListener('click', function () {
                if (i === 0 || i === 2) return; // action buttons, cover
                var dir = th.dataset.dir === 'asc' ? 'desc' : 'asc';
                ths.forEach(function (x) { delete x.dataset.dir; var a = x.querySelector('.pl-arrow'); if (a) a.remove(); });
                th.dataset.dir = dir;
                th.insertAdjacentHTML('beforeend', '<span class="pl-arrow">' + (dir === 'asc' ? '▲' : '▼') + '</span>');
                var key = function (tr) {
                    if (i === 1) return tr.dataset.status || 'a';
                    var c = tr.children[i];
                    if (!c) return '';
                    var ta = c.querySelector('textarea');
                    return (ta ? ta.value : c.innerText).trim();
                };
                var tb = table.querySelector('tbody');
                var rows = Array.prototype.slice.call(tb.children);
                rows.sort(function (a, b) {
                    var x = key(a), y = key(b);
                    var nx = parseFloat(x.replace(/[$,]/g, '')), ny = parseFloat(y.replace(/[$,]/g, ''));
                    var r = (/^\$/.test(x) || /^\$/.test(y)) && !isNaN(nx) && !isNaN(ny) ? nx - ny
                        : x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' });
                    return dir === 'asc' ? r : -r;
                });
                rows.forEach(function (r) { tb.appendChild(r); });
            });
        });
    });
    document.querySelectorAll('.pl-filter button').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.pl-filter button').forEach(function (x) { x.classList.remove('active'); });
            b.classList.add('active');
            var f = b.dataset.f;
            document.querySelectorAll('table.pl tbody tr').forEach(function (tr) {
                var st = tr.dataset.status || '', note = tr.dataset.note === '1';
                tr.style.display = (f === 'all' || (f === 'todo' && st === '') || (f === 'done' && st === 'picked') || (f === 'cf' && st === 'cant_find') || (f === 'notes' && note)) ? '' : 'none';
            });
        });
    });
})();
</script>
@endsection
