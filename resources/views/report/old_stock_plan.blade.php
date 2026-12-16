@extends('layouts.app')
@section('title', 'Old Stock Plan')

@section('content')
@php
    $base = url('/reports/dead-stock/aging-plan');
    $q = function ($extra) use ($location_id, $bucket, $section, $sort) {
        $p = array_merge(['location_id' => $location_id, 'bucket' => $bucket, 'section' => $section, 'sort' => $sort], $extra);
        return url('/reports/dead-stock/aging-plan') . '?' . http_build_query(array_filter($p, function ($v) { return $v !== '' && $v !== null; }));
    };
    $money = function ($v) { return '$' . number_format($v); };
    $grand = ['items' => 0, 'units' => 0, 'value' => 0, 'cost' => 0];
    foreach ($bucketTotals as $t) { foreach ($grand as $k => $v) { $grand[$k] += $t[$k]; } }
    $pillClass = ['bargain' => 'os-b', 'markdown' => 'os-m', 'online' => 'os-o'];
@endphp
<style>
.os-wrap { max-width: 1280px; }
.os-card { background:#fff; border:1px solid #e5e1d8; border-radius:10px; padding:16px 18px; margin-bottom:16px; }
.os-card h1 { font-size:22px; font-weight:800; margin:0 0 4px; }
.os-card h2 { font-size:17px; font-weight:800; margin:0 0 10px; }
.os-sub { color:#5a5045; margin:0; line-height:1.5; }
.os-tabs a { display:inline-block; padding:6px 12px; border-radius:8px; margin-right:6px; border:1px solid #dfd2b3; color:#1f1b16; }
.os-tabs a.on { background:#fff2b3; border-color:#e8cf68; font-weight:700; }
.os-stats { display:flex; flex-wrap:wrap; gap:12px; margin-bottom:16px; }
.os-stat { flex:1 1 200px; background:#fff; border:1px solid #e5e1d8; border-radius:10px; padding:12px 16px; color:inherit; }
.os-stat:hover { text-decoration:none; border-color:#e8cf68; }
.os-stat.on { border:2px solid #e8cf68; }
.os-stat .lbl { font-size:12px; font-weight:700; color:#5a5045; text-transform:uppercase; letter-spacing:.04em; }
.os-stat .val { font-size:24px; font-weight:800; font-variant-numeric:tabular-nums; }
.os-stat .sm { font-size:13px; color:#8e8273; }
.os-table { width:100%; border-collapse:collapse; font-size:14px; }
.os-table th { background:#f7f1e3; padding:7px 9px; font-size:12px; text-transform:uppercase; letter-spacing:.03em; color:#5a5045; border-bottom:2px solid #dfd2b3; white-space:nowrap; text-align:left; }
.os-table td { padding:6px 9px; border-top:1px solid #ece3cf; vertical-align:top; }
.os-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.os-table tr.os-sec td { background:#fcfaf4; font-weight:800; }
.os-pill { display:inline-block; font-size:12px; font-weight:700; border-radius:999px; padding:2px 10px; white-space:nowrap; }
.os-b { background:#f6e3df; color:#8a3a2e; border:1px solid #8a3a2e; }
.os-m { background:#fff2b3; color:#5a4410; border:1px solid #e8cf68; }
.os-o { background:#e3eef6; color:#1d4f73; border:1px solid #7aa7c7; }
.os-muted { color:#8e8273; font-size:13px; }
.os-filters { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; }
.os-filters label { display:block; font-size:12px; font-weight:700; color:#5a5045; text-transform:uppercase; margin-bottom:4px; }
.os-scroll { overflow-x:auto; }
@media print {
    .no-print, .main-header, .main-sidebar, .main-footer { display:none !important; }
    .content-wrapper { margin-left:0 !important; }
    .os-card { border:none; padding:0; }
    .os-table { font-size:11px; }
    .os-table tr { page-break-inside:avoid; }
}
</style>

<section class="content os-wrap">
    <div class="os-card">
        <div class="os-tabs no-print" style="margin-bottom:12px;">
            <a href="{{ action('ReportController@deadStockReport') }}">Dead stock list</a>
            <a href="{{ $base }}" class="on">Aging plan</a>
        </div>
        <h1>Old Stock Plan: {{ $stores[$location_id] }}</h1>
        <p class="os-sub">Everything on hand at {{ $stores[$location_id] }} that has gone 6+ months without selling, by section. The rule:
            <span class="os-pill os-o">6+ months: put online (Discogs)</span>
            <span class="os-pill os-m">9+ months: mark down</span>
            <span class="os-pill os-b">12+ months: bargain bin</span>.
            Days idle = days since it last sold at this store, or since stock of it last arrived here if that is later (never sold = since it arrived). This page is a list only; it doesn't change any stock or prices.</p>
    </div>

    <div class="os-card no-print">
        <form method="GET" action="{{ $base }}" class="os-filters">
            <div>
                <label for="os_store">Store</label>
                <select name="location_id" id="os_store" class="form-control">
                    @foreach($stores as $id => $name)
                        <option value="{{ $id }}" @if($id === $location_id) selected @endif>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="os_bucket">Action</label>
                <select name="bucket" id="os_bucket" class="form-control">
                    <option value="">All 6+ months</option>
                    @foreach($buckets as $k => $b)
                        <option value="{{ $k }}" @if($bucket === $k) selected @endif>{{ $b['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="os_section">Section</label>
                <select name="section" id="os_section" class="form-control">
                    <option value="">All sections</option>
                    @foreach($sections as $name => $s)
                        <option value="{{ $name }}" @if($section === $name) selected @endif>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="os_sort">Order</label>
                <select name="sort" id="os_sort" class="form-control">
                    <option value="shelf" @if($sort === 'shelf') selected @endif>Shelf order (bin, artist)</option>
                    <option value="oldest" @if($sort === 'oldest') selected @endif>Oldest first</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary">Show</button>
                <a class="btn btn-default" href="{{ $q(['export' => 'csv']) }}">CSV</a>
                <a class="btn btn-default" href="{{ $q(['show' => 'all']) }}">All items (to print)</a>
                <button type="button" class="btn btn-default" onclick="window.print()">Print</button>
            </div>
        </form>
        <p class="os-muted" style="margin:8px 0 0;">Updated {{ \Carbon\Carbon::parse($generated_at)->diffForHumans() }} · <a href="{{ $q(['refresh' => 1]) }}">Refresh</a></p>
    </div>

    <div class="os-stats">
        @foreach($buckets as $k => $b)
            <a class="os-stat {{ $bucket === $k ? 'on' : '' }}" href="{{ $q(['bucket' => $bucket === $k ? '' : $k]) }}">
                <div class="lbl">{{ $b['label'] }}</div>
                <div class="val">{{ $money($bucketTotals[$k]['value']) }}</div>
                <div class="sm">{{ number_format($bucketTotals[$k]['units']) }} units · {{ number_format($bucketTotals[$k]['items']) }} items · cost {{ $money($bucketTotals[$k]['cost']) }}</div>
            </a>
        @endforeach
        <div class="os-stat">
            <div class="lbl">All 6+ months</div>
            <div class="val">{{ $money($grand['value']) }}</div>
            <div class="sm">{{ number_format($grand['units']) }} units · {{ number_format($grand['items']) }} items · cost {{ $money($grand['cost']) }}</div>
        </div>
    </div>

    <div class="os-card">
        <h2>By section (value at sticker price)</h2>
        <div class="os-scroll">
        <table class="os-table">
            <thead><tr><th>Section</th>@foreach($buckets as $k => $b)<th class="num">{{ $b['short'] }}</th>@endforeach<th class="num">Units</th><th class="num">Total</th></tr></thead>
            <tbody>
            @foreach($sections as $name => $s)
                <tr>
                    <td><a href="{{ $q(['section' => $name]) }}">{{ $name }}</a></td>
                    @foreach($buckets as $k => $b)<td class="num">{{ $s[$k] > 0 ? $money($s[$k]) : '' }}</td>@endforeach
                    <td class="num">{{ number_format($s['units']) }}</td>
                    <td class="num"><strong>{{ $money($s['value']) }}</strong></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>

    @if($showList)
    <div class="os-card">
        <h2>Items{{ $section !== '' ? ': ' . $section : '' }}{{ $bucket !== '' ? ' (' . $buckets[$bucket]['label'] . ')' : '' }}</h2>
        @if(!$showAll && $listCount > count($list))
            <p class="os-muted">Showing the first {{ number_format(count($list)) }} of {{ number_format($listCount) }}. Use the CSV or "All items" for the rest.</p>
        @endif
        <div class="os-scroll">
        <table class="os-table">
            <thead><tr><th>Bin</th><th>Artist / Title</th><th>SKU</th><th class="num">Qty</th><th class="num">Price</th><th>Last sold here</th><th>Arrived</th><th class="num">Days idle</th><th>Action</th></tr></thead>
            <tbody>
            @php $cur = null; @endphp
            @foreach($list as $it)
                @if($it['section'] !== $cur)
                    @php $cur = $it['section']; @endphp
                    <tr class="os-sec"><td colspan="9">{{ $cur }}</td></tr>
                @endif
                <tr>
                    <td>{{ $it['bin'] }}</td>
                    <td><strong>{{ $it['title'] }}</strong>@if($it['artist'] !== '' && stripos($it['title'], $it['artist']) === false)<br><span class="os-muted">{{ $it['artist'] }}</span>@endif</td>
                    <td class="os-muted">{{ $it['sku'] }}</td>
                    <td class="num">{{ $it['qty'] + 0 }}</td>
                    <td class="num">${{ number_format($it['price'], 2) }}</td>
                    <td>{{ $it['last_sold'] ? \Carbon\Carbon::parse($it['last_sold'])->format('m/d/y') : 'Never' }}</td>
                    <td>{{ $it['arrived'] ? \Carbon\Carbon::parse($it['arrived'])->format('m/d/y') : '' }}</td>
                    <td class="num">{{ number_format($it['days']) }}</td>
                    <td><span class="os-pill {{ $pillClass[$it['bucket']] }}">{{ $buckets[$it['bucket']]['short'] }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @else
    <p class="os-muted no-print">Pick a section or an action above (or "All items") to see the item list.</p>
    @endif
</section>
@endsection
