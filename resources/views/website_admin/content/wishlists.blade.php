@extends('layouts.app')
@section('title', 'Wishlists')

@section('content')
@include('website_admin.content._styles')
@php
  $H = \App\Http\Controllers\WebsiteAdmin\WishlistsController::class;
  $tabs = ['waiting' => 'Waiting', 'here' => 'We have it', 'emailed' => 'Emailed, sold since', 'closed' => 'Closed'];
  $sources = ['request' => 'Asked online', 'heart' => 'Hearted online', 'store' => 'Asked in store'];
  $keep = array_filter(['from' => $from, 'q' => $q]);
@endphp
<div class="ev-wrap ev-wrap-wide">
  <div class="ev-head">
    <div>
      <h1>Wishlists</h1>
      <p class="sub">What customers want, online and in store. Online requests are emailed automatically when the item comes in.</p>
    </div>
    <a class="wc-btn wc-btn-primary" style="color:#fff;" href="{{ action('CustomerWantController@create') }}">Add one for a customer</a>
  </div>

  @if(session('status') && is_string(session('status')))<div class="alert-ok">{{ session('status') }}</div>@endif
  @if(session('error'))<div class="alert-err">{{ session('error') }}</div>@endif
  @if($bridgeError)<div class="alert-err">Website wishlists didn't load: {{ $bridgeError }}</div>@endif

  <div class="wc-tabs">
    @foreach($tabs as $key => $label)
      <a class="wc-tab {{ $tab === $key ? 'active' : '' }}" href="{{ route('wa.wishlists', array_merge($keep, ['tab' => $key])) }}">{{ $label }} ({{ number_format($counts[$key]) }})</a>
    @endforeach
  </div>

  <form method="GET" action="{{ route('wa.wishlists') }}" class="wc-filters">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div class="wc-field" style="flex:1; min-width:220px;"><label for="wl-q">Search</label><input id="wl-q" type="text" name="q" value="{{ $q }}" placeholder="Customer, artist or title"></div>
    <div class="wc-field" style="min-width:170px;"><label for="wl-from">From</label>
      <select id="wl-from" name="from">
        <option value="">Everywhere</option>
        @foreach($sources as $key => $label)
          <option value="{{ $key }}" {{ $from === $key ? 'selected' : '' }}>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <button type="submit" class="wc-btn wc-btn-primary">Search</button>
    @if($q !== '' || $from !== '')<a class="wc-btn" href="{{ route('wa.wishlists', ['tab' => $tab]) }}">Clear</a>@endif
  </form>

  <div class="wc-card">
    @if($rows->total() === 0)
      <div class="wc-empty">Nothing here{{ $q !== '' ? ' for "' . $q . '"' : '' }}.</div>
    @else
    <div class="wc-scroll">
      <table class="wc-tbl">
        <thead><tr><th>Wants</th><th>Format</th><th>Customer</th><th>From</th><th>Asked</th><th>In stock</th><th></th></tr></thead>
        <tbody>
        @foreach($rows as $r)
          <tr>
            <td>
              <div style="font-weight:600;">{{ $H::label($r) }}</div>
              @if(!empty($r['notes']))<div class="wc-muted">{{ $r['notes'] }}</div>@endif
            </td>
            <td>{{ ($r['format'] ?? '') !== '' ? $r['format'] : 'Any' }}</td>
            <td>
              @if(!empty($r['customerId']))
                <a href="{{ route('wa.content.usersShow', $r['customerId']) }}">{{ ($r['name'] ?? '') !== '' ? $r['name'] : $r['email'] }}</a>
              @elseif(!empty($r['contactId']))
                <a href="{{ action('ContactController@show', $r['contactId']) }}">{{ ($r['name'] ?? '') !== '' ? $r['name'] : 'Customer' }}</a>
              @else
                {{ ($r['name'] ?? '') !== '' ? $r['name'] : 'No name' }}
              @endif
              <div class="wc-muted">{{ !empty($r['email']) ? $r['email'] : ($r['phone'] ?? '') }}</div>
              @if($r['kind'] === 'request' && empty($r['customerId']))<div class="wc-muted">No website account</div>@endif
            </td>
            <td>{{ $sources[$r['kind']] }}@if(!empty($r['store']))<div class="wc-muted">{{ $r['store'] }}</div>@endif</td>
            <td style="white-space:nowrap;">{{ $H::fmtDate($r['createdAt'] ?? null) }}
              @if(!empty($r['notifiedAt']))<div class="wc-muted">Emailed {{ $H::fmtDate($r['notifiedAt']) }}</div>@endif
            </td>
            <td>
              @if(!empty($r['match']))
                <span class="wc-pill {{ !empty($r['match']['preorder']) ? 'blue' : 'green' }}">{{ !empty($r['match']['preorder']) ? 'Preorder' : 'In stock' }}</span>
                <div><a href="{{ $site . $r['match']['path'] }}" target="_blank" rel="noopener">{{ $r['match']['name'] }}</a>, ${{ number_format((float) ($r['match']['price'] ?? 0), 2) }}</div>
              @elseif($r['status'] === 'unsubscribed')
                Stopped emails
              @else
                No
              @endif
            </td>
            <td>
              @if($r['kind'] === 'request' && $r['status'] !== 'unsubscribed')
                <form method="POST" action="{{ route('wa.wishlists.status', $r['id']) }}" style="margin:0;">
                  @csrf
                  <input type="hidden" name="status" value="{{ $r['status'] === 'done' ? 'open' : 'done' }}">
                  <button type="submit" class="wc-btn wc-btn-sm">{{ $r['status'] === 'done' ? 'Reopen' : 'Close' }}</button>
                </form>
              @elseif($r['kind'] === 'store')
                <a class="wc-btn wc-btn-sm" href="{{ action('CustomerWantController@edit', $r['id']) }}">Edit</a>
              @endif
            </td>
          </tr>
        @endforeach
        </tbody>
      </table>
    </div>
    @if($rows->hasPages())<div class="wc-pager">{{ $rows->links() }}</div>@endif
    @endif
  </div>
</div>
@endsection
