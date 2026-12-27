@extends('layouts.app')
@section('title', 'All Orders')
@section('content')
{{-- All Orders (Sarah, 2026-10-22): every order ever, nothing hidden, newest
     first. Read-only, so it is always the source of truth. Built by
     WebsiteOrdersController::allOrders() from the website's /erp/orders/all. --}}
<style>
  .ao-wrap { padding:20px; max-width:1500px; color:#000; }
  .ao-wrap h1 { font-size:24px; margin:0 0 4px; color:#000; }
  .ao-wrap .lead { margin:0 0 14px; font-size:15px; }
  .ao-src { display:flex; gap:20px; margin:0 0 12px; font-size:16px; font-weight:700; }
  .ao-src a { color:#000; text-decoration:none; }
  .ao-src a.on { color:#1e40af; text-decoration:underline; text-underline-offset:5px; }
  .ao-bar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin:0 0 12px; }
  .ao-bar input { flex:1 1 320px; font-size:15px; padding:9px 12px; border:1px solid #d1d5db; border-radius:8px; }
  .ao-bar select { font-size:15px; padding:9px 10px; border:1px solid #d1d5db; border-radius:8px; background:#fff; color:#000; }
  .ao-bar label { font-weight:700; display:flex; gap:6px; align-items:center; margin:0; }
  .ao-bar button { font-size:15px; padding:9px 16px; border:none; border-radius:8px; background:#1e3a8a; color:#fff; font-weight:700; }
  .ao-scroll { overflow-x:auto; background:#fff; border:1px solid #e5e7eb; border-radius:10px; }
  .ao-tbl { width:100%; min-width:1200px; border-collapse:collapse; font-size:14px; }
  .ao-tbl th { text-align:left; font-size:12px; text-transform:uppercase; letter-spacing:.03em; padding:10px; border-bottom:1px solid #e5e7eb; background:#f9fafb; color:#000; }
  .ao-tbl td { padding:9px 10px; border-bottom:1px solid #f1f5f9; vertical-align:top; color:#000; }
  .ao-tbl tr.archived td { background:#f9fafb; }
  .ao-items div { margin-bottom:2px; }
  .ao-items s { color:#000; }
  .ao-pager { display:flex; gap:18px; align-items:center; margin:14px 0; font-size:15px; font-weight:700; }
  .ao-pager a { color:#1e40af; }
  .ao-red { color:#b91c1c; font-weight:700; }
  .ao-pill { display:inline-block; margin-top:4px; padding:2px 10px; border-radius:999px; font-size:12px; font-weight:700; color:#000; white-space:nowrap; }
  .ao-pill.shipped { background:#86efac; }
  .ao-pill.paid { background:#f5e6c8; }
  .ao-pill.cancelled { background:#fecaca; color:#991b1b; }
  .ao-pill.pickup { background:#ddd6fe; color:#4c1d95; }
  .ao-pill.pickedup { background:#86efac; }
  .ao-got { margin:6px 0 0; }
  .ao-got button { font-size:12px; padding:4px 10px; border:1px solid #15803d; border-radius:7px; background:#fff; color:#15803d; font-weight:700; white-space:nowrap; }
  .ao-got button:hover { background:#15803d; color:#fff; }
  .ao-msg { padding:10px 14px; margin:0 0 12px; border-radius:8px; background:#dcfce7; font-weight:600; }
  .ao-msg.err { background:#fecaca; }
  .ao-track input { width:170px; font-size:13px; padding:6px 8px; border:1px solid #d1d5db; border-radius:7px; box-sizing:border-box; margin-bottom:5px; display:block; }
  .ao-track button { font-size:13px; padding:6px 12px; border:none; border-radius:7px; background:#1e3a8a; color:#fff; font-weight:700; }
</style>
<div class="ao-wrap">
  <a href="{{ route('website-orders.index') }}" style="color:#000;font-weight:600;">&larr; Back to Orders</a>
  <span style="margin-left:18px;">@include('website-orders.partials.messages-link')</span>
  <h1 style="margin-top:8px;">All Orders</h1>
  <p class="lead">Every order ever placed, newest first: paid or not, shipped, cancelled, refunded, archived, duplicates too. Nothing is hidden here. Type a tracking number on a shipping order to mark it shipped; the buyer gets the number.</p>
  @if(is_string(session('status')))<div class="ao-msg">{{ session('status') }}</div>@endif
  @if(is_string(session('error')))<div class="ao-msg err">{{ session('error') }}</div>@endif
  <div class="ao-src">
    <a href="{{ route('website-orders.all', ['source' => 'website']) }}" class="{{ $source === 'website' ? 'on' : '' }}">Website</a>
    <a href="{{ route('website-orders.all', ['source' => 'discogs']) }}" class="{{ $source === 'discogs' ? 'on' : '' }}">Discogs</a>
  </div>
  <form method="GET" action="{{ route('website-orders.all') }}" class="ao-bar">
    <input type="hidden" name="source" value="{{ $source }}">
    <input type="text" name="q" value="{{ $q }}" placeholder="{{ $source === 'discogs' ? 'Buyer, order number or item' : 'Name, email, order number or item' }}">
    <label>Status
      <select name="status" onchange="this.form.submit()">
        <option value="">All</option>
        @if(in_array($source, ["website", "discogs"], true))
          <option value="payment_received_pico" {{ $status === 'payment_received_pico' ? 'selected' : '' }}>Payment received (contains Pico items)</option>
          <option value="payment_received_hollywood" {{ $status === 'payment_received_hollywood' ? 'selected' : '' }}>Payment received (contains Hollywood items)</option>
        @endif
        @foreach($statuses as $st)<option value="{{ $st }}" {{ $status === $st ? 'selected' : '' }}>{{ ucwords(str_replace('_', ' ', $st)) }}</option>@endforeach
        @if($status !== '' && !in_array($status, $statuses, true) && strpos($status, 'payment_received_') !== 0)<option value="{{ $status }}" selected>{{ ucwords(str_replace('_', ' ', $status)) }}</option>@endif
      </select>
    </label>
    <label>Rows
      <select name="per" onchange="this.form.submit()">
        @foreach([25, 50, 100, 200, 500] as $n)<option value="{{ $n }}" {{ $per === $n ? 'selected' : '' }}>{{ $n }}</option>@endforeach
      </select>
    </label>
    <button type="submit">Search</button>
    @if($q !== '' || $status !== '')<a href="{{ route('website-orders.all', array_filter(['source' => $source, 'per' => $per !== 100 ? $per : null])) }}" style="color:#000;font-weight:600;">Clear</a>@endif
  </form>
  @if($error)
    <div style="padding:14px;background:#fff;border:1px solid #fecaca;border-radius:8px;">{{ $error }}</div>
  @else
    @php $from = $total ? ($page - 1) * $per + 1 : 0; $to = min($total, $page * $per); @endphp
    <div class="ao-pager">
      <span>{{ number_format($total) }} {{ $total === 1 ? 'order' : 'orders' }}{{ $status === 'payment_received_pico' ? ' with payment received, containing Pico items' : ($status === 'payment_received_hollywood' ? ' with payment received, containing Hollywood items' : ($status !== '' ? ' with status ' . ucwords(str_replace('_', ' ', $status)) : '')) }}{{ $q !== '' ? ' matching "' . $q . '"' : '' }}. Showing {{ $from }} to {{ $to }}.</span>
      @if($page > 1)<a href="{{ route('website-orders.all', array_filter(['source' => $source, 'q' => $q, 'status' => $status, 'per' => $per !== 100 ? $per : null, 'page' => $page - 1])) }}">&larr; Newer</a>@endif
      @if($to < $total)<a href="{{ route('website-orders.all', array_filter(['source' => $source, 'q' => $q, 'status' => $status, 'per' => $per !== 100 ? $per : null, 'page' => $page + 1])) }}">Older &rarr;</a>@endif
    </div>
    <div class="ao-scroll">
      <table class="ao-tbl">
        <thead><tr>
          <th>Order</th><th>Placed</th><th>Buyer</th><th>Items</th><th>Total</th>
          @if($source === 'website')<th>Payment</th>@endif
          <th>Status</th><th>Fulfillment</th><th>Shipped</th><th>Tracking</th>
        </tr></thead>
        <tbody>
          @forelse($rows as $r)
            <tr class="{{ !empty($r['archived']) ? 'archived' : '' }}">
              <td style="white-space:nowrap;">
                @if($source === 'website')
                  <a href="{{ route('website-orders.index', ['order' => $r['id']]) }}" style="color:#1e40af;font-weight:700;">#{{ $r['number'] ?? substr($r['id'], -6) }}</a>
                  @if(!empty($r['email']))<div><a href="{{ route('website-orders.messages.show', $r['id']) }}" style="color:#1e40af;font-size:13px;font-weight:600;">Message</a></div>@endif
                @else
                  <a href="{{ $r['url'] }}" target="_blank" rel="noopener" style="color:#1e40af;font-weight:700;">{{ $r['number'] }}</a>
                @endif
                @if(!empty($r['archived']))<div style="font-size:12px;">Archived</div>@endif
              </td>
              <td style="white-space:nowrap;">{{ !empty($r['date']) ? \Carbon\Carbon::parse($r['date'])->setTimezone('America/Los_Angeles')->format('m/d/y g:ia') : '' }}</td>
              <td><strong>{{ $r['buyer'] }}</strong>@if(!empty($r['email']))<div style="font-size:12px;">{{ $r['email'] }}</div>@endif</td>
              <td class="ao-items">
                @foreach(($r['items'] ?? []) as $it)
                  @php $aoLine = ($it['qty'] > 1 ? $it['qty'] . ' x ' : '') . $it['name'] . (!empty($it['artist']) ? ' - ' . $it['artist'] : '') . (!empty($it['price']) ? ' ($' . number_format((float) $it['price'], 2) . ')' : ''); @endphp
                  <div>@if(!empty($it['cancelled']))<s>{{ $aoLine }}</s> cancelled @else{{ $aoLine }}@endif @if(isset($it['_store']))<div style="font-size:12px;">{{ $it['_store'] === 'pico' ? 'Pico' : ($it['_store'] === 'hollywood' ? 'Hollywood' : ($it['_store'] === 'both' ? 'Pico or Hollywood' : 'Spot unknown')) }}{{ !empty($it['_spot']) ? ': ' . $it['_spot'] : '' }}</div>@endif</div>
                @endforeach
              </td>
              <td style="font-weight:700;">${{ number_format((float) ($r['total'] ?? 0), 2) }}</td>
              @if($source === 'website')
                <td class="{{ in_array($r['payment'] ?? '', ['failed', 'pending'], true) ? 'ao-red' : '' }}">{{ ucfirst($r['payment'] ?? '') }}@if(!empty($r['method']))<div style="font-size:12px;">{{ ucfirst($r['method']) }}</div>@endif</td>
              @endif
              @php
                $aoStatus = strtolower($r['status'] ?? '');
                $aoItems = $r['items'] ?? [];
                $aoCancelled = \Illuminate\Support\Str::contains($aoStatus, 'cancel') || (count($aoItems) > 0 && collect($aoItems)->every(function ($i) { return !empty($i['cancelled']); }));
                $aoShipped = !empty($r['shipped_at']) || in_array($aoStatus, ['shipped', 'delivered'], true);
                // Ready for Pickup / Picked Up orders are pickups even if checkout said shipping (Sarah, 2026-11-28)
                $aoFm = strtolower($r['fulfillment'] ?? '');
                $aoPickupStatus = in_array($aoStatus, ['ready_for_pickup', 'picked_up'], true);
                if ($aoPickupStatus) $aoFm = 'pickup';
                // Only gift cards left on the order: they go out by email, so they just say Shipped, no tracking (Sarah, 2026-12-25)
                $aoLive = collect($aoItems)->filter(function ($i) { return empty($i['cancelled']); });
                $aoGift = $aoLive->isNotEmpty() && $aoLive->every(function ($i) { return !empty($i['gift']); });
                $aoDead = \Illuminate\Support\Str::contains($aoStatus, ['cancel', 'refund']) || in_array($aoStatus, ['new order', 'payment pending', 'invoice sent'], true) || in_array($r['payment'] ?? '', ['failed', 'pending'], true);
              @endphp
              <td>@if($aoCancelled)<span class="ao-pill cancelled" style="margin-top:0;">{{ \Illuminate\Support\Str::contains($aoStatus, 'cancel') ? ucwords(str_replace('_', ' ', $r['status'])) : 'Cancelled' }}</span>@elseif($aoStatus === 'ready_for_pickup')<span class="ao-pill pickup" style="margin-top:0;">Ready for Pickup</span>
                @if($source === 'website')
                  {{-- One click when the customer collects it; same as Update status > Picked Up (Sarah, 2026-12-22) --}}
                  <form method="POST" class="ao-got" action="{{ route('website-orders.updateStatus', $r['id']) }}" data-who="{{ $r['buyer'] ?? '' }}"
                        onsubmit="if (!confirm('Mark picked up' + (this.dataset.who ? ' by ' + this.dataset.who : '') + '? The customer gets the usual email.')) return false; var b=this.querySelector('button'); b.disabled=true; b.textContent='Saving...';">
                    @csrf
                    <input type="hidden" name="status" value="picked_up"><input type="hidden" name="notify_customer" value="1">
                    <button type="submit">Picked up</button>
                  </form>
                @endif
                @elseif($aoStatus === 'picked_up')<span class="ao-pill pickedup" style="margin-top:0;">Picked Up</span>@elseif($aoGift && !$aoDead)Shipped @else{{ ucwords(str_replace('_', ' ', $r['status'] ?? '')) }}@endif</td>
              <td>{{-- Ready for Pickup = sitting in the pickup bin (Sarah, 2026-11-29) --}}{{ $aoGift ? 'Gift card' : ($aoStatus === 'ready_for_pickup' && !$aoCancelled ? 'In bin - awaiting customer' : ($aoPickupStatus && strtolower($r['fulfillment'] ?? '') !== 'pickup' ? 'Pickup' : ucfirst($r['fulfillment'] ?? ''))) }}
                @if($aoCancelled)<div><span class="ao-pill cancelled">Cancelled</span></div>
                @elseif($aoFm === 'shipping' || $aoGift)
                  @if($aoShipped || ($aoGift && !$aoDead))<div><span class="ao-pill shipped">Shipped</span></div>
                  @elseif(!$aoDead)<div><span class="ao-pill paid">Payment Received</span></div>
                  @endif
                @endif
              </td>
              <td style="white-space:nowrap;">{{ !empty($r['shipped_at']) ? \Carbon\Carbon::parse($r['shipped_at'])->setTimezone('America/Los_Angeles')->format('m/d/y') : '' }}</td>
              <td style="font-size:12px;word-break:break-all;">
                @if(!empty($r['tracking'])){{ $r['tracking'] }}
                @elseif($aoFm === 'shipping' && !$aoGift && !$aoCancelled && !$aoDead)
                  {{-- Add tracking right here (Sarah, 2026-12-08): marks it shipped and the buyer gets the number --}}
                  <form method="POST" class="ao-track" action="{{ $source === 'discogs' ? route('website-orders.shipDiscogs', ['id' => $r['id']]) : route('website-orders.updateStatus', $r['id']) }}"
                        onsubmit="var b=this.querySelector('button'); b.disabled=true; b.textContent='Saving...';">
                    @csrf
                    @if($source === 'discogs')<input type="hidden" name="back" value="all">
                    @else<input type="hidden" name="status" value="shipped"><input type="hidden" name="notify_customer" value="1">@endif
                    <input type="text" name="tracking_number" required minlength="10" pattern="\s*[A-Za-z0-9\s]{10,48}\s*" title="Scan or paste the full tracking number from the label" placeholder="Tracking number">
                    <button type="submit">{{ $aoShipped ? 'Add tracking' : 'Mark shipped' }}</button>
                  </form>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="10" style="padding:20px;">No orders found.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="ao-pager">
      @if($page > 1)<a href="{{ route('website-orders.all', array_filter(['source' => $source, 'q' => $q, 'status' => $status, 'per' => $per !== 100 ? $per : null, 'page' => $page - 1])) }}">&larr; Newer</a>@endif
      @if($to < $total)<a href="{{ route('website-orders.all', array_filter(['source' => $source, 'q' => $q, 'status' => $status, 'per' => $per !== 100 ? $per : null, 'page' => $page + 1])) }}">Older &rarr;</a>@endif
    </div>
  @endif
</div>
@endsection
