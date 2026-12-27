@extends('layouts.app')
@section('title', 'Order Messages')
@section('content')
{{-- Customer message inbox (Sarah, 2026-12-27), see OrderMessagesController --}}
@include('website-orders.partials.messages-style')
<div class="om">
  <a class="om-back" href="{{ route('website-orders.all') }}">&larr; All Orders</a>
  <h1>Order Messages</h1>
  <p style="margin:0;">Messages with website customers. To start one, press Message on their order.</p>
  @if(is_string(session('status')))<div class="om-note">{{ session('status') }}</div>@endif
  @if(is_string(session('error')))<div class="om-note err">{{ session('error') }}</div>@endif
  <div class="om-tabs">
    <a href="{{ route('website-orders.messages') }}" class="{{ $filter === 'waiting' ? 'on' : '' }}">Waiting for our reply</a>
    <a href="{{ route('website-orders.messages', ['filter' => 'all']) }}" class="{{ $filter === 'all' ? 'on' : '' }}">All messages</a>
  </div>
  <form method="GET" action="{{ route('website-orders.messages') }}" class="om-search">
    <input type="hidden" name="filter" value="all">
    <input type="text" name="q" value="{{ $q }}" placeholder="Name, email or order number">
    <button type="submit" class="om-btn">Search</button>
  </form>
  @if($error)
    <div class="om-note err">{{ $error }}</div>
  @else
    <div class="om-list">
      @forelse($rows as $r)
        <a class="om-row" href="{{ route('website-orders.messages.show', $r['order_id']) }}">
          <div class="top">
            <span><strong>{{ $r['name'] ?: $r['email'] }}</strong> &middot; #{{ $r['number'] }} @if(!empty($r['waiting']))<span class="om-pill">Waiting for reply</span>@endif</span>
            <span>{{ \Carbon\Carbon::parse($r['last']['at'])->setTimezone('America/Los_Angeles')->format('m/d/y g:ia') }}</span>
          </div>
          <div class="txt">{{ $r['last']['from'] === 'staff' ? ($r['last']['staff_name'] ?: 'Nivessa') . ': ' : '' }}{{ $r['last']['body'] }}</div>
        </a>
      @empty
        <div style="padding:20px;">{{ $q !== '' ? 'No messages match your search.' : ($filter === 'all' ? 'No messages yet.' : 'Nobody is waiting for a reply.') }}</div>
      @endforelse
    </div>
  @endif
</div>
@endsection
