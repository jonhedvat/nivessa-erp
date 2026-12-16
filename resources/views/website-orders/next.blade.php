@extends('layouts.app')
@section('title', 'Next Order')

@section('content')
<style>
.no-wrap { max-width: 760px; margin: 18px auto; padding: 0 12px; color: #1e1f21; }
.no-top { display: flex; justify-content: space-between; align-items: baseline; font-size: 15px; margin-bottom: 8px; }
.no-bar { height: 12px; background: #e9e7e5; border-radius: 6px; margin-bottom: 18px; overflow: hidden; }
.no-bar > div { height: 12px; background: #1e8e3e; border-radius: 6px; }
.no-card { background: #fff; border: 1px solid #e0dedc; border-radius: 12px; padding: 20px; }
.no-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.no-title { font-size: 26px; font-weight: 700; }
.no-who { font-size: 15px; margin-top: 2px; }
.no-src { font-size: 14px; font-weight: 600; padding: 4px 12px; border-radius: 6px; white-space: nowrap; }
.no-src.web { background: #e8f0fe; color: #1a4fb8; }
.no-src.dg { background: #f1ecfb; color: #4a2f8f; }
.no-line { display: flex; gap: 14px; align-items: center; padding: 14px 0; border-top: 1px solid #edeae9; }
.no-line:first-of-type { margin-top: 14px; }
.no-img { width: 84px; height: 84px; border-radius: 8px; object-fit: cover; background: #f3f2f1; flex: none; }
.no-name { font-size: 18px; font-weight: 600; }
.no-artist { font-size: 15px; }
.no-where { margin-left: auto; text-align: right; font-size: 17px; font-weight: 700; max-width: 45%; }
.no-qty { font-size: 14px; font-weight: 600; color: #b3261e; }
.no-btns { display: flex; gap: 10px; margin-top: 18px; flex-wrap: wrap; }
.no-btn, .no-btn:visited { flex: 1; min-width: 180px; text-align: center; padding: 14px; border-radius: 8px; font-size: 17px; font-weight: 600; text-decoration: none !important; border: 1px solid #1e1f21; color: #1e1f21 !important; background: #fff; }
.no-btn.main, .no-btn.main:visited { background: #1e1f21; color: #fff !important; }
.no-foot { margin-top: 14px; font-size: 14px; display: flex; justify-content: space-between; }
.no-foot a { color: #1a4fb8 !important; }
.no-empty { font-size: 20px; font-weight: 600; text-align: center; padding: 40px 0; }
</style>
@php
  $wkTot = $weekShipped + $weekOpen;
  $pct = $wkTot > 0 ? min(100, round($weekShipped * 100 / $wkTot)) : 0;
@endphp
<div class="no-wrap">
  <div class="no-top">
    <span>@if($order)Order {{ $pos + 1 }} of {{ $total }}@if($order['source'] === 'Website') ({{ $webCount }} website first)@endif @endif</span>
    <span><strong>{{ $weekShipped }}</strong> shipped this week</span>
  </div>
  <div class="no-bar"><div style="width: {{ $pct }}%"></div></div>

  @if($bridgeError)
    <div class="no-card no-empty">The website didn't answer. Reload in a minute.</div>
  @elseif(!$order)
    <div class="no-card no-empty">Nothing left to pull. Nice work.</div>
  @else
    <div class="no-card">
      <div class="no-head">
        <div>
          <div class="no-title">{{ $order['title'] }}</div>
          <div class="no-who">{{ $order['who'] }}@if(!empty($order['placed'])). Placed {{ \Carbon::parse($order['placed'])->setTimezone('America/Los_Angeles')->format('m/d/y') }}@endif</div>
        </div>
        <span class="no-src {{ $order['source'] === 'Website' ? 'web' : 'dg' }}">{{ $order['source'] }}</span>
      </div>
      @foreach($order['lines'] as $l)
        <div class="no-line">
          @if(!empty($l['img']))<img class="no-img" src="{{ $l['img'] }}" alt="" loading="lazy">@else<div class="no-img"></div>@endif
          <div>
            <div class="no-name">{{ $l['name'] }}</div>
            @if(!empty($l['artist']))<div class="no-artist">{{ $l['artist'] }}</div>@endif
            @if(!empty($l['format']))<div class="no-artist">{{ $l['format'] }}</div>@endif
            @if($l['qty'] > 1)<div class="no-qty">{{ $l['qty'] }} copies</div>@endif
          </div>
          <div class="no-where">{{ $l['where'] !== '' ? $l['where'] : 'Location unknown' }}</div>
        </div>
      @endforeach
      <div class="no-btns">
        <a class="no-btn main" href="{{ $order['open'] }}">Open to pack and print label</a>
        <a class="no-btn" href="{{ $order['open'] }}">Can't find a record</a>
      </div>
    </div>
    <div class="no-foot">
      <span>
        @if($pos > 0)<a href="{{ url('/website-orders/next?n=' . ($pos - 1)) }}">Previous</a> &nbsp;@endif
        @if($pos + 1 < $total)<a href="{{ url('/website-orders/next?n=' . ($pos + 1)) }}">Skip to next order</a>@endif
      </span>
      <a href="{{ url('/website-orders') }}">See all orders</a>
    </div>
  @endif
</div>
@endsection
