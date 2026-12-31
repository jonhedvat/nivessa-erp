@extends('layouts.app')
@section('title', 'Wishlists')

@section('content')
@include('website_admin.content._styles')
@php
  $H = \App\Http\Controllers\WebsiteAdmin\WishlistsController::class;
  $tabs = ['waiting' => 'Waiting', 'here' => 'We have it', 'emailed' => 'Emailed, sold since', 'closed' => 'Closed'];
  $sources = ['request' => 'Asked online', 'heart' => 'Hearted online', 'store' => 'Asked in store'];
  $keep = array_filter(['from' => $from, 'q' => $q, 'artist' => $artist]);
  $many = function ($a) {
      return $a['requests'] . ' requests from ' . $a['customers'] . ($a['customers'] === 1 ? ' customer' : ' customers');
  };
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

  @if($artist !== '')
    <p>Showing <b>{{ $artists[$artist]['name'] ?? $artist }}</b> only. <a href="{{ route('wa.wishlists', array_filter(['tab' => $tab, 'from' => $from, 'q' => $q])) }}">Show every artist</a></p>
  @elseif(count($artists))
    <details style="margin-bottom:14px;">
      <summary style="cursor:pointer; font-weight:600;">Artists with more than one request ({{ number_format(count($artists)) }})</summary>
      <div style="columns:260px; margin-top:8px; max-height:320px; overflow:auto;">
        @foreach($artists as $key => $a)
          <div style="break-inside:avoid; padding:2px 0;"><a href="{{ route('wa.wishlists', ['tab' => $tab, 'artist' => $key]) }}">{{ $a['name'] }}</a> <span class="wc-muted">{{ $many($a) }}</span></div>
        @endforeach
      </div>
    </details>
  @endif

  <form method="GET" action="{{ route('wa.wishlists') }}" class="wc-filters">
    <input type="hidden" name="tab" value="{{ $tab }}">
    @if($artist !== '')<input type="hidden" name="artist" value="{{ $artist }}">@endif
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
        <thead><tr><th>Wants</th><th>Format</th><th>Customer</th><th>From</th><th>Asked</th><th>Do we have it?</th><th></th></tr></thead>
        <tbody>
        @foreach($rows as $r)
          <tr>
            <td>
              <div style="font-weight:600;">{{ $H::label($r) }}</div>
              @if(!empty($r['notes']))<div class="wc-muted">{{ $r['notes'] }}</div>@endif
              @php $ak = \App\Services\WantStock::artistKey($r['artist'] ?? ''); @endphp
              @if($artist === '' && isset($artists[$ak]))
                <div><a href="{{ route('wa.wishlists', ['tab' => $tab, 'artist' => $ak]) }}">{{ $artists[$ak]['name'] }}: {{ $many($artists[$ak]) }}</a></div>
              @endif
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
              @php
                $have = $r['have'];
                $match = $r['match'] ?? null;
                $preorder = !empty($match['preorder']);
                // The website can know a copy the word match misses (posters, shirts).
                $qty = $have['total'] > 0 ? $have['total'] : ($match && !$preorder ? (float) ($match['qty'] ?? 0) : 0);
              @endphp
              @if($qty > 0)
                <span class="wc-pill green">Yes, {{ number_format($qty) }}</span>
                @foreach($have['stores'] as $store => $n)
                  <div style="white-space:nowrap;">{{ $store }}: {{ number_format($n) }}</div>
                @endforeach
              @elseif($preorder)
                <span class="wc-pill blue">Preorder</span>
              @else
                No
              @endif
              @if($match)
                <div><a href="{{ $site . $match['path'] }}" target="_blank" rel="noopener">{{ $match['name'] }}</a>, ${{ number_format((float) ($match['price'] ?? 0), 2) }}</div>
              @elseif($have['names'])
                <div class="wc-muted">{{ $have['names'][0] }}@if(count($have['names']) > 1) and {{ count($have['names']) - 1 }} more @endif</div>
              @endif
              @if($r['status'] === 'unsubscribed')<div class="wc-muted">Stopped emails</div>@endif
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
