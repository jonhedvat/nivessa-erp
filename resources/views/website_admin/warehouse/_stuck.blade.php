{{-- "Stuck: Can't Find" list (WarehouseController::stuckCantFind). Needs $stuck. Read only. --}}
@php
  $skTz = 'America/Los_Angeles';
  $skItems = $stuck['items'] ?? [];
  $skOrders = count(array_unique(array_map(fn($i) => (string) ($i['order_id'] ?? ''), $skItems)));
@endphp
<style>
  .pk-stuck { border:2px solid #fca5a5; background:#fff; border-radius:12px; margin-bottom:18px; }
  .pk-stuck > summary { cursor:pointer; padding:14px 16px; font-size:17px; font-weight:800; color:#991b1b; background:#fef2f2; border-radius:10px; list-style:none; }
  .pk-stuck > summary small { font-weight:600; color:#b91c1c; font-size:13px; margin-left:6px; }
  .pk-stuck-row { display:grid; grid-template-columns:1fr 1.3fr; gap:14px; padding:12px 16px; border-top:1px solid #fee2e2; }
  .pk-stuck-row .t { font-size:15px; font-weight:700; color:#111827; }
  .pk-stuck-row .m { font-size:13px; color:#4b5563; margin-top:2px; }
  .pk-stuck-row .m a { color:#2563eb; font-weight:600; text-decoration:none; }
  .pk-stuck-row .age { display:inline-block; background:#991b1b; color:#fff; font-weight:700; font-size:12px; border-radius:6px; padding:1px 7px; margin-right:6px; }
  .pk-stuck-old > summary { cursor:pointer; padding:10px 16px; font-size:14px; font-weight:700; color:#6b7280; border-top:1px solid #fee2e2; }
  .pk-copies { margin-top:8px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:8px 10px; font-size:13.5px; color:#1f2937; }
  .pk-copies ul { margin:4px 0 0; padding-left:18px; }
  .pk-copies li { margin-bottom:4px; }
  .pk-copies-own { margin-bottom:4px; }
  .pk-copies-h { font-weight:700; color:#065f46; }
  .pk-copies-h.none { color:#6b7280; font-weight:600; }
  .pk-copies-where { font-weight:600; color:#111827; }
  .pk-copies-cnt { font-size:12px; color:#6b7280; }
  .pk-copies-cnt.zero { color:#b91c1c; }
  @media (max-width: 640px) { .pk-stuck-row { grid-template-columns:1fr; } }
</style>
<details class="pk-stuck" id="stuck" @if(count($skItems)) open @endif>
  <summary>Stuck: Can't Find <small>{{ count($skItems) }} {{ count($skItems) === 1 ? 'item' : 'items' }} on {{ $skOrders }} {{ $skOrders === 1 ? 'order' : 'orders' }} more than 1 day old, oldest first</small></summary>
  @if(!empty($stuck['error']))
    <div class="wh-card-pad">Could not load stuck orders: {{ $stuck['error'] }}</div>
  @elseif(!count($skItems))
    <div class="wh-card-pad empty">Nothing stuck. Every Can't Find line is less than a day old.</div>
  @else
    @php
      $skCut = now()->subDays(30);
      $skOld = array_values(array_filter($skItems, fn($i) => !empty($i['order_date']) && \Carbon\Carbon::parse($i['order_date'])->lt($skCut)));
      $skNew = array_values(array_filter($skItems, fn($i) => empty($i['order_date']) || !\Carbon\Carbon::parse($i['order_date'])->lt($skCut)));
    @endphp
    @foreach($skNew as $it)
      @include('website_admin.warehouse._stuck_row')
    @endforeach
    @if(!count($skNew))
      <div class="wh-card-pad empty">Nothing stuck from the last 30 days.</div>
    @endif
    @if(count($skOld))
      <details class="pk-stuck-old">
        <summary>Older than 30 days: {{ count($skOld) }} {{ count($skOld) === 1 ? 'item' : 'items' }} still open on the website</summary>
        @foreach($skOld as $it)
          @include('website_admin.warehouse._stuck_row')
        @endforeach
      </details>
    @endif
  @endif
</details>
