@extends('layouts.app')
@section('title', 'Accounting')
@section('content')
<style>
  .acc-wrap { padding:10px 14px 20px; }
  .acc-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:12px; flex-wrap:wrap; }
  .acc-head h1 { margin:0; font-size:24px; font-weight:800; color:#111827; }
  .acc-tabs { display:flex; gap:8px; flex-wrap:wrap; }
  .acc-tabs a { padding:9px 16px; border-radius:999px; border:1px solid #c7d2fe; background:#eef2ff; color:#1e1b4b !important; font-weight:700; font-size:14px; text-decoration:none !important; }
  .acc-tabs a.on { background:#1e40af; border-color:#1e40af; color:#fff !important; }
  .acc-frame { width:100%; height:calc(100vh - 150px); min-height:700px; border:1px solid #e5e7eb; border-radius:12px; background:#fff; }
  .acc-open { font-size:13px; font-weight:600; color:#111 !important; }
  .acc-more { margin-top:18px; padding:12px 14px; border:1px solid #e5e7eb; border-radius:12px; background:#f9fafb; }
  .acc-more b { color:#111827; margin-right:10px; }
  .acc-more a { display:inline-block; margin:4px 12px 4px 0; font-weight:600; color:#1e40af !important; }
</style>
<div class="acc-wrap">
  <div class="acc-head">
    <h1>Accounting</h1>
    <div class="acc-tabs">
      @foreach($tabs as $k => $t)
        <a href="{{ url('/accounting?tab=' . $k) }}" class="{{ $tab === $k ? 'on' : '' }}">{{ $t[0] }}</a>
      @endforeach
    </div>
    @if($tabs[$tab][1])<a class="acc-open" href="{{ url($tabs[$tab][1]) }}" target="_blank">Open full page</a>@endif
  </div>
  @if($pnl)
    @include('report.partials.sabina_pnl', $pnl)
  @elseif($extra && $tab === 'cfbs')
    @include('report.partials.sabina_cfbs', $extra)
  @elseif($extra && $tab === 'files')
    @include('report.partials.sabina_files', $extra)
  @else
  <iframe class="acc-frame" src="{{ url($tabs[$tab][1]) . '?embed=1' }}" title="{{ $tabs[$tab][0] }}"></iframe>
  @endif
  <div class="acc-more">
    <b>Other reports:</b>
    <a href="{{ url('/reports/profit-loss') }}">Sales P&amp;L</a>
    <a href="{{ url('/reports/cash-flow') }}">Weekly cash budget</a>
    <a href="{{ url('/reports/channel-profit') }}">Profit by channel</a>
    <a href="{{ url('/reports/lfl-sales') }}">Like-for-Like Sales</a>
    <a href="{{ url('/reports/revenue-drivers') }}">Revenue Drivers</a>
    <a href="{{ url('/reports/expense-report') }}">Expense Report</a>
  </div>
</div>
@endsection
