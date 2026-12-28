@extends('layouts.app')
@section('title', 'Search ERP Searches')

@section('content')
<section class="content-header">
    <h1>Search ERP Searches <small>what people type in the Search ERP box</small></h1>
</section>

<section class="content">
    <form method="GET" action="{{ action('HelpReportController@erpSearches') }}" style="margin-bottom:15px;">
        <select name="period" class="form-control" style="max-width:220px; display:inline-block;" onchange="this.form.submit()" aria-label="Period">
            @foreach(['today' => 'Today', 'yesterday' => 'Yesterday', 'last_7' => 'Last 7 days', 'last_30' => 'Last 30 days', 'this_month' => 'This month', 'this_quarter' => 'This quarter'] as $k => $label)
                <option value="{{ $k }}" @if($period === $k) selected @endif>{{ $label }}</option>
            @endforeach
        </select>
        <span class="text-muted" style="margin-left:10px;">{{ $start->format('M j, Y') }} to {{ $end->format('M j, Y') }}. Every search is saved from Dec 28, 2026 on. Phone numbers and emails are not kept.</span>
    </form>

    <p style="font-size:16px;"><strong>{{ number_format($total) }}</strong> searches by <strong>{{ number_format($people) }}</strong> people. <strong>{{ number_format($nothing_total) }}</strong> ended without opening anything.</p>

    <div class="row">
        <div class="col-md-7">
            <div class="box box-solid">
                <div class="box-header with-border"><h3 class="box-title">Most searched</h3></div>
                <div class="box-body table-responsive">
                    <table class="table table-striped table-condensed">
                        <thead><tr><th>Search</th><th class="text-right">Times</th><th class="text-right">People</th><th>Opened</th><th>Last</th></tr></thead>
                        <tbody>
                            @forelse($top as $r)
                                <tr>
                                    <td><strong>{{ $r['q'] }}</strong></td>
                                    <td class="text-right">{{ $r['times'] }}</td>
                                    <td class="text-right">{{ count($r['people']) }}</td>
                                    <td>
                                        @foreach($r['opened'] as $name => $n)
                                            <div>{{ $name }} <span class="text-muted">x{{ $n }}</span></div>
                                        @endforeach
                                        @if($r['nothing'])
                                            <div class="text-muted">Nothing x{{ $r['nothing'] }}</div>
                                        @endif
                                    </td>
                                    <td class="text-muted">{{ \Carbon::parse($r['last'])->format('M j, g:i a') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-muted text-center">No searches in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="box box-solid">
                <div class="box-header with-border"><h3 class="box-title">Didn't open anything</h3></div>
                <div class="box-body table-responsive">
                    <table class="table table-striped table-condensed">
                        <thead><tr><th>Search</th><th class="text-right">Times</th><th>Last</th></tr></thead>
                        <tbody>
                            @forelse($nothing as $r)
                                <tr>
                                    <td><strong>{{ $r['q'] }}</strong></td>
                                    <td class="text-right">{{ $r['nothing'] }}</td>
                                    <td class="text-muted">{{ \Carbon::parse($r['last'])->format('M j, g:i a') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-muted text-center">None in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>
@endsection
