{{-- Not here (Sarah, 2026-12-03): Nick couldn't find it, Luis or Hudson looked
     too. One tap sets the ERP stock to 0; Found it puts it back. --}}
@php $nh = \App\Http\Controllers\WebsiteOrdersController::notHereFor($nhOrder, $nhItem); @endphp
<div class="wo-nothere" style="flex:0 0 100%;margin:2px 0 4px;font-size:12px;">
  @if($nh)
    <span style="font-weight:700;color:#000;">Taken out of stock by {{ $nh['by'] }} {{ date('n/j g:ia', strtotime($nh['at'])) }}. Found it puts it back.</span>
  @elseif($nhPid)
    <button type="button" class="cf" onclick="woNotHere(this, '{{ $nhOrder }}', '{{ $nhItem }}', {{ (int) $nhPid }})">Not here: take out of stock</button>
  @else
    <span style="color:#000;">Not in the ERP, nothing to take out of stock.</span>
  @endif
</div>
