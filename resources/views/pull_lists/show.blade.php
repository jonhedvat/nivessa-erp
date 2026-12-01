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
    table.pl th { background:#3B2E2A; color:#FFEE94; font-size:12px; padding:6px; }
    table.pl td { vertical-align:middle !important; padding:6px !important; border-top:1px solid #e5e5e5; }
    table.pl img { width:64px; height:64px; object-fit:cover; border-radius:3px; display:block; }
    .pl-noimg { width:64px; height:64px; background:#eee; border-radius:3px; display:flex; align-items:center; justify-content:center; font-size:11px; color:#444; }
    table.pl tr.done td { background:#eef8ee; }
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
        <h1>Pull List: {{ $spec['title'] }}</h1>
        <p>{{ count($rows) }} records for {{ $spec['due'] }}.</p>
        <ul class="pl-steps">@foreach($spec['steps'] as $s)<li>{{ $s }}</li>@endforeach</ul>
    </div>
    <div class="pl-sum">
        <span>Pulled <b id="pl-count">{{ $tot['pulled'] }}</b> of {{ count($rows) }}</span>
        @if($isOwner)
        <span>{{ $spec['customer'] }} pays <b>{{ $money($tot['client']) }}</b></span>
        <span>Our price <b>{{ $money($tot['ours']) }}</b></span>
        <span>Our cost <b>{{ $money($tot['cost']) }}</b></span>
        <span>Profit <b>{{ $money($tot['client'] - $tot['cost']) }}</b></span>
        @endif
    </div>
    <div class="pl-filter">
        <button type="button" class="active" data-f="all">All</button>
        <button type="button" data-f="todo">Still to pull</button>
        <button type="button" data-f="done">Pulled</button>
        <button type="button" data-f="notes">Has a note</button>
    </div>

    @foreach($groups as $where => $list)
    <h3 class="pl-where">{{ $where }} · {{ count($list) }} records</h3>
    <div style="overflow-x:auto">
    <table class="table pl">
        <thead><tr>
            <th>Pulled</th><th>Cover</th><th>Bin / Section</th><th>Artist</th><th>Title</th><th>Grade</th>
            <th class="pl-r">Our price</th><th class="pl-r">{{ $spec['customer'] }} price</th>
            @if($canSeeCost)<th class="pl-r">Our cost</th>@endif
            <th>In stock</th><th>SKU</th><th>Note</th>
        </tr></thead>
        <tbody>
        @foreach($list as $r)
        <tr data-sku="{{ $r['sku'] }}" class="{{ $r['pulled'] ? 'done' : '' }}" data-note="{{ $r['note'] !== '' ? 1 : 0 }}">
            <td><input type="checkbox" class="pl-pulled" {{ $r['pulled'] ? 'checked' : '' }} aria-label="Pulled {{ $r['artist'] }} {{ $r['title'] }}"></td>
            <td>@if($r['image'])<img src="{{ $r['image'] }}" alt="" loading="lazy">@else<div class="pl-noimg">No cover</div>@endif</td>
            <td>{{ $r['section'] }}</td>
            <td>{{ $r['artist'] }}</td>
            <td>@if($r['product_id'])<a href="/products/{{ $r['product_id'] }}/edit" target="_blank">{{ $r['title'] }}</a>@else{{ $r['title'] }}@endif
                @if($r['replaces'] !== '')<div class="pl-who">Replaces {{ $r['replaces'] }}</div>@endif</td>
            <td>{{ $r['grade'] !== '' ? $r['grade'] : 'Not graded' }}</td>
            <td class="pl-r">{{ $money($r['our_price']) }}</td>
            <td class="pl-r">{{ $money($r['client_price']) }}</td>
            @if($canSeeCost)<td class="pl-r">{{ $money($r['cost']) }}</td>@endif
            <td>@if($r['in_stock'] !== ''){{ $r['in_stock'] }}@elseif(!$r['product_id'] && strpos($r['sku'], 'DISCOGS-') === 0)Discogs warehouse @else<span class="pl-warn">0 in ERP</span>@endif</td>
            <td class="pl-sku">{{ $r['sku'] }}</td>
            <td><textarea class="pl-note" rows="2" placeholder="Missing? Swapped? Write it here">{{ $r['note'] }}</textarea>
                <div class="pl-who">@if($r['by'] !== ''){{ $r['by'] }}, {{ $r['at'] }}@endif</div></td>
        </tr>
        @endforeach
        </tbody>
    </table>
    </div>
    @endforeach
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
    function recount() { document.getElementById('pl-count').textContent = document.querySelectorAll('.pl-pulled:checked').length; }
    document.querySelectorAll('.pl-pulled').forEach(function (cb) {
        cb.addEventListener('change', function () {
            var tr = cb.closest('tr'); tr.classList.toggle('done', cb.checked); recount();
            save(tr, { pulled: cb.checked ? 1 : 0 });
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
    document.querySelectorAll('.pl-filter button').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.pl-filter button').forEach(function (x) { x.classList.remove('active'); });
            b.classList.add('active');
            var f = b.dataset.f;
            document.querySelectorAll('table.pl tbody tr').forEach(function (tr) {
                var done = tr.classList.contains('done'), note = tr.dataset.note === '1';
                tr.style.display = (f === 'all' || (f === 'todo' && !done) || (f === 'done' && done) || (f === 'notes' && note)) ? '' : 'none';
            });
        });
    });
})();
</script>
@endsection
