@extends('layouts.app')
@section('title', 'Underpriced Sealed')

@section('content')
<style>
    .ups-rule { display:inline-block; font-size:11px; font-weight:600; padding:1px 6px; border-radius:3px; margin-right:4px; color:#fff; }
    .ups-rule-sales { background:#3c8dbc; }
    .ups-rule-distributor { background:#605ca8; }
    .ups-rule-paid { background:#dd4b39; }
    .ups-rule-discogs { background:#333; }
    .ups-rule-floor { background:#f39c12; }
    .ups-why { font-size:12px; color:#555; margin-top:2px; }
    .ups-table td { vertical-align:top !important; }
    .ups-rules-box p { margin:0 0 4px; }
    .ups-print-head { display:none; }
    @media print {
        .main-sidebar, .main-header, .main-footer, .no-print, .content-header { display:none !important; }
        .content-wrapper { margin-left:0 !important; padding:0 !important; }
        .ups-print-head { display:block; margin-bottom:6px; }
        .ups-table { font-size:10px; }
        .ups-table th, .ups-table td { padding:3px !important; }
        .ups-why { font-size:9px; }
        .ups-check { display:table-cell !important; width:22px; }
        a[href]:after { content:none !important; }
        .box { border:0; box-shadow:none; }
    }
    .ups-check { display:none; }
</style>

<section class="content-header">
    <h1>Underpriced Sealed <small>in-stock sealed items priced under what our own data says</small></h1>
</section>

<section class="content">
    <div class="ups-print-head">
        <strong>Underpriced sealed</strong>
        &middot; {{ $location_id ? ($locations[$location_id] ?? '') : 'Pico + Hollywood' }}
        &middot; {{ $category_id ? ($categories[$category_id] ?? '') : 'all sealed' }}
        &middot; {{ count($rows) }} items &middot; printed {{ date('Y-m-d') }}
    </div>

    <div class="row no-print">
        <div class="col-md-3 col-sm-6">
            <div class="info-box bg-red">
                <span class="info-box-icon"><i class="fa fa-tag"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Flagged items</span>
                    <span class="info-box-number">{{ number_format(count($rows)) }}</span>
                    <span class="progress-description">of {{ number_format($checked) }} sealed in stock</span>
                </div>
            </div>
        </div>
        @foreach($locations as $lid => $lname)
        <div class="col-md-3 col-sm-6">
            <div class="info-box bg-aqua">
                <span class="info-box-icon"><i class="fa fa-store"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">{{ $lname }}</span>
                    <span class="info-box-number">{{ number_format($by_store[$lname] ?? 0) }}</span>
                </div>
            </div>
        </div>
        @endforeach
        <div class="col-md-3 col-sm-6">
            <div class="info-box bg-green">
                <span class="info-box-icon"><i class="fa fa-dollar-sign"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Gap x qty on hand</span>
                    <span class="info-box-number">${{ number_format($total_gap, 0) }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="box box-primary no-print">
        <div class="box-body">
            <form method="GET" action="{{ action('UnderpricedSealedReportController@index') }}" class="row">
                <div class="col-md-3">
                    <label for="ups_location">Store</label>
                    <select name="location_id" id="ups_location" class="form-control">
                        <option value="">Pico + Hollywood</option>
                        @foreach($locations as $lid => $lname)
                            <option value="{{ $lid }}" {{ (int) $location_id === (int) $lid ? 'selected' : '' }}>{{ $lname }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="ups_category">Category</label>
                    <select name="category_id" id="ups_category" class="form-control">
                        <option value="">All sealed</option>
                        @foreach($categories as $cid => $cname)
                            <option value="{{ $cid }}" {{ (int) $category_id === (int) $cid ? 'selected' : '' }}>{{ $cname }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label style="display:block;">&nbsp;</label>
                    <label style="font-weight:normal;">
                        <input type="checkbox" name="cd_floor" value="1" {{ $with_floor ? 'checked' : '' }}>
                        Include sealed CDs under the $12 floor
                        @if(!$with_floor && $floor_only > 0)
                            <span class="text-muted">(+{{ $floor_only }})</span>
                        @endif
                    </label>
                </div>
                <div class="col-md-3">
                    <label style="display:block;">&nbsp;</label>
                    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Apply</button>
                    <a class="btn btn-default" href="{{ action('UnderpricedSealedReportController@index', array_merge(request()->except(['refresh']), ['export' => 'csv'])) }}"><i class="fa fa-download"></i> CSV</a>
                    <button type="button" class="btn btn-default" onclick="window.print()"><i class="fa fa-print"></i> Print</button>
                </div>
            </form>
            <p class="text-muted" style="margin:8px 0 0;font-size:12px;">
                Data as of {{ $computed_at }} (refreshes every 20 min) &middot;
                <a href="{{ action('UnderpricedSealedReportController@index', array_merge(request()->except(['export']), ['refresh' => '1'])) }}">recalculate now</a>
                &middot; Report only: nothing here changes a price.
            </p>
        </div>
    </div>

    <div class="box box-default no-print">
        <div class="box-header with-border"><h3 class="box-title">How an item gets flagged</h3></div>
        <div class="box-body ups-rules-box" style="font-size:13px;">
            <p>In-stock items in Vinyl / CD / Cassettes - Sealed at Pico and Hollywood. A row is listed when any rule below fires <strong>and</strong> the suggested price is at least $3 over today's price. Suggested = the highest suggestion among the rules that fired. Sorted by $ gap per unit.</p>
            <p><span class="ups-rule ups-rule-sales">sales</span> Our store sales of the same product or barcode (sealed, last 365 days, 3+ sales): price is under 85% of the median sold price, and the last 3 sales were at least 10% over today's price (so a price lowered on purpose that keeps selling is not flagged). Suggests the median sold price.</p>
            <p><span class="ups-rule ups-rule-distributor">distributor</span> Cheapest wholesale cost for the same barcode and format in the distributor price feeds (AMS, Alliance, Secretly, Redeye, Matador, Monostereo, Deejay): price is under cost x 1.20. Suggests cost x 1.40 (our usual sealed markup is about 1.6x on LPs and 1.8x on CDs).</p>
            <p><span class="ups-rule ups-rule-paid">paid</span> The last purchase invoice for this product (2 years) cost more than the shelf price. Suggests paid x 1.25 (no higher than the distributor suggestion when a distributor carries it).</p>
            <p><span class="ups-rule ups-rule-discogs">discogs</span> Only items with a Discogs release id: the overnight Discogs scan or a recent Mass Add lookup puts the realistic Discogs price 30%+ over ours. Realistic = cheapest copy listed when 3+ are for sale, otherwise 70% of Discogs' Mint suggestion. Suggests that price.</p>
            <p><span class="ups-rule ups-rule-floor">floor</span> Off by default: sealed CDs under the $12 sealed-CD floor Mass Add uses for new items.</p>
            <p class="text-muted">Uses stored data only (sales, invoices, saved distributor feeds, saved Discogs results); no live lookups. ERP cost alone is not used since many old costs are wrong.</p>
        </div>
    </div>

    <div class="box box-solid">
        <div class="box-body table-responsive">
            <table class="table table-bordered table-striped table-condensed ups-table">
                <thead>
                    <tr>
                        <th class="ups-check">&#10003;</th>
                        <th>Store</th>
                        <th>Artist / Title</th>
                        <th>Section</th>
                        <th class="text-right">Qty</th>
                        <th class="text-right">Price now</th>
                        <th class="text-right">Suggested</th>
                        <th class="text-right">Gap</th>
                        <th>Priced by</th>
                        <th>Date priced</th>
                        <th>Why</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $r)
                    <tr>
                        <td class="ups-check"></td>
                        <td>{{ $r['store'] }}</td>
                        <td>
                            <strong>{{ $r['artist'] }}</strong>{{ $r['artist'] !== '' ? ' - ' : '' }}{{ $r['name'] }}
                            <div class="text-muted" style="font-size:11px;">{{ $r['category'] }} &middot; {{ $r['sku'] }}</div>
                        </td>
                        <td>{{ $r['section'] }}</td>
                        <td class="text-right">{{ $r['qty'] + 0 }}</td>
                        <td class="text-right">${{ number_format($r['price'], 2) }}</td>
                        <td class="text-right"><strong>${{ number_format($r['suggested'], 2) }}</strong></td>
                        <td class="text-right text-red"><strong>+${{ number_format($r['gap'], 2) }}</strong></td>
                        <td style="white-space:nowrap;">{{ ($r['priced_by'] ?? '') !== '' ? $r['priced_by'] : 'Unknown' }}</td>
                        <td style="white-space:nowrap;">{{ ($r['priced_at'] ?? '') !== '' ? $r['priced_at'] : 'Unknown' }}</td>
                        <td>
                            @foreach($r['hits'] as $h)
                                <div><span class="ups-rule ups-rule-{{ $h['rule'] }}">{{ $h['rule'] }}</span><span class="ups-why">{{ $h['why'] }} &rarr; ${{ number_format($h['suggest'], 2) }}</span></div>
                            @endforeach
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="11" class="text-center text-muted">No underpriced sealed items for these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
@stop
