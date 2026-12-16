{{-- One line of the Stuck: Can't Find list. Needs $it, $stuck, $skTz. --}}
@php
  $skId = (string) ($it['_id'] ?? '');
  $skE = $stuck['erp'][$skId] ?? ['artist' => '', 'album' => ($it['name'] ?? 'Item'), 'category' => null, 'subcategory' => null, 'bin' => ''];
  $skDate = !empty($it['order_date']) ? \Carbon\Carbon::parse($it['order_date'])->setTimezone($skTz) : null;
@endphp
<div class="pk-stuck-row">
  <div>
    <div class="t">{{ $skE['artist'] !== '' ? $skE['artist'] . ' - ' : '' }}{{ $skE['album'] }}@if(($it['quantity'] ?? 1) > 1) (x{{ $it['quantity'] }})@endif</div>
    <div class="m">
      @if($skDate)<span class="age">{{ $skDate->diffInDays(now()) }}d</span>@endif
      <a href="{{ route('wa.warehouse.show', $it['order_id'] ?? '') }}">{{ ($it['order_number'] ?? '') ?: ($it['external_order_id'] ?? '') }}</a>
      · {{ $it['order_source'] ?? '' }} · {{ $it['customer_name'] ?? '' }}@if($skDate) · ordered {{ $skDate->format('M j') }}@endif
      @if(!empty($it['fulfillment_method'])) · {{ $it['fulfillment_method'] === 'pickup' ? 'Pickup' : 'Ship' }}@endif
    </div>
    <div class="m">
      @if($skE['category']){{ $skE['category'] }}@if($skE['subcategory']) › {{ $skE['subcategory'] }}@endif @endif
      @if($skE['bin'] !== '') · {{ $skE['bin'] }}@endif
      · {{ ($it['zone'] ?? '') ?: 'No zone' }}
    </div>
    @if(!empty($it['picked_by_name']))<div class="m">Marked Can't Find by {{ $it['picked_by_name'] }}@if(!empty($it['picked_at'])) on {{ \Carbon\Carbon::parse($it['picked_at'])->setTimezone($skTz)->format('M j') }}@endif</div>@endif
    @if(trim((string) ($it['packer_note']['text'] ?? '')) !== '')<div class="m">Note: {{ $it['packer_note']['text'] }}</div>@endif
  </div>
  <div>
    @if(isset($stuck['copies'][$skId]))
      @include('website_admin.warehouse._copies', ['cp' => $stuck['copies'][$skId]])
    @else
      <div class="pk-copies"><span class="pk-copies-h none">Not matched to an ERP product.</span></div>
    @endif
  </div>
</div>
