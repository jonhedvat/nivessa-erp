{{-- Other copies of one order line (WarehouseController::otherCopies). Needs $cp. --}}
@php
  $cpOwn = $cp['own'] ?? null;
  $cpOthers = $cp['others'] ?? [];
  $cpWC = \App\Http\Controllers\WebsiteAdmin\WarehouseController::class;
@endphp
<div class="pk-copies">
  @if($cpOwn)
    <div class="pk-copies-own">
      <b>{{ $cpOwn['loc'] }}:</b> ERP says {{ $cpOwn['qty'] }} here, {{ $cpWC::countLine($cpOwn['count']) }}
    </div>
  @endif
  @if(count($cpOthers))
    <div class="pk-copies-h">Other copies:</div>
    <ul>
      @foreach($cpOthers as $o)
        <li>
          <b>{{ $o['loc'] }}</b> × {{ $o['qty'] }} · <span class="pk-copies-where">{{ $o['where'] }}</span>
          @if($o['twin'])<span class="wh-pill purple">{{ count($o['twin']) === 1 ? 'other listing' : 'other listings' }} #{{ implode(', #', $o['twin']) }}</span>@endif
          <div class="pk-copies-cnt @if($o['count'] && $o['count']['qty'] === 0) zero @endif">{{ ucfirst($cpWC::countLine($o['count'])) }}</div>
        </li>
      @endforeach
    </ul>
  @else
    <div class="pk-copies-h none">Other copies: none in ERP stock at any other location.</div>
  @endif
</div>
