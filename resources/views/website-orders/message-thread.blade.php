@extends('layouts.app')
@section('title', 'Message customer')
@section('content')
{{-- One order's messages (Sarah, 2026-12-27), see OrderMessagesController --}}
@include('website-orders.partials.messages-style')
@php
  $omTime = function ($d) { return \Carbon\Carbon::parse($d)->setTimezone('America/Los_Angeles')->format('m/d/y g:ia'); };
  $omWaiting = collect($messages)->contains(function ($m) { return $m['from'] === 'customer' && empty($m['handled_at']); });
  $omSeen = count($messages) ? $messages[count($messages) - 1]['at'] : '';
@endphp
<div class="om">
  <a class="om-back" href="{{ route('website-orders.messages') }}">&larr; Order Messages</a>
  <h1>{{ $order['name'] ?: 'Customer' }} &middot; <a href="{{ route('website-orders.index', ['order' => $order['id']]) }}" style="color:#1e40af;">#{{ $order['number'] }}</a></h1>
  <div>{{ $order['email'] ?: 'No email on this order' }}</div>
  @if(is_string(session('status')))<div class="om-note">{{ session('status') }}</div>@endif
  @if(is_string(session('error')))<div class="om-note err">{{ session('error') }}</div>@endif
  <div class="om-card">
    <strong>{{ ucwords(str_replace('_', ' ', $order['status'])) }}</strong> &middot; placed {{ $omTime($order['date']) }} &middot; ${{ number_format((float) $order['total'], 2) }}
    @foreach($order['items'] as $it)
      <div>{{ $it['qty'] > 1 ? $it['qty'] . ' x ' : '' }}{{ $it['name'] }}{{ $it['artist'] ? ' - ' . $it['artist'] : '' }}{{ $it['cancelled'] ? ' (cancelled)' : '' }}</div>
    @endforeach
  </div>
  @foreach($messages as $m)
    <div class="om-msg {{ $m['from'] === 'staff' ? 'staff' : '' }}">
      <div class="body">{{ $m['body'] }}</div>
      <div class="by">{{ $m['from'] === 'staff' ? ($m['staff_name'] ?: 'Nivessa') : ($order['name'] ?: 'Customer') }}, {{ $omTime($m['at']) }}@if($m['from'] === 'staff') &middot; @if(!empty($m['read_at']))Read {{ $omTime($m['read_at']) }}@elseif($m['email_sent'] === false)<strong style="color:#b91c1c;">Email did not send</strong>@else Not read yet @endif @endif</div>
    </div>
  @endforeach
  @if($order['email'])
    <div class="om-card">
      <form method="POST" action="{{ route('website-orders.messages.send', $order['id']) }}" onsubmit="var b=this.querySelector('button'); b.disabled=true; b.textContent='Sending...';">
        @csrf
        <input type="hidden" name="seen_until" value="{{ $omSeen }}">
        <textarea name="body" rows="5" maxlength="4000" required placeholder="Write to {{ $order['name'] ?: 'the customer' }}" aria-label="Message">{{ old('body') }}</textarea>
        <div style="margin-top:6px;">They get an email with a link to log in on nivessa.com, read this and reply.{{ $order['guest'] ? ' They checked out as a guest, so the link asks them to choose a password first.' : '' }}</div>
        <div class="om-actions"><button type="submit" class="om-btn">Send message</button></div>
      </form>
      @if($omWaiting)
        <form method="POST" action="{{ route('website-orders.messages.done', $order['id']) }}" class="om-actions">
          @csrf
          <input type="hidden" name="seen_until" value="{{ $omSeen }}">
          <button type="submit" class="om-btn plain">No reply needed</button>
        </form>
      @endif
    </div>
  @endif
</div>
@endsection
