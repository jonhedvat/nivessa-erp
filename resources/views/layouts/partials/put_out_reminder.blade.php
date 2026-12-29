{{-- "Print labels, sticker, New Arrivals" reminder as highlighted text on the
     page, never a popup (Sarah 2026-12-28; it used to be a popup after saving).
     Shown on the Add purchase form (pass putOutBefore = true) and on the page
     staff land on after saving. That one gets its data from
     App\Services\ListingCheck via session flash. --}}
@php
    $poBefore = !empty($putOutBefore);
    $poCheck = $poBefore ? null : session('listing_check');
@endphp
@if($poBefore || !empty($poCheck))
<div class="put-out-reminder no-print" style="margin:12px 15px; background:#fef3c7; border:1px solid #f59e0b; border-left-width:6px; border-radius:8px; padding:12px 16px; color:#1f2937; line-height:1.45;">
    <div style="font-size:17px; font-weight:700;">{{ $poBefore ? 'After you save: print the labels, sticker the items, then put them in New Arrivals' : 'Next: print the labels, sticker the items, then put them in New Arrivals' }}</div>
    <div style="font-size:14px; margin-top:2px;">
        Put them out as soon as they are stickered. They go up for sale on nivessa.com right away, so we need to be able to find them for online orders. Do not keep them behind the desk.
        @if(!empty($poCheck['purchase_id']) && !request()->is('labels/*'))
            <a href="{{ route('labels.show', ['purchase_id' => $poCheck['purchase_id']]) }}" style="font-weight:700; color:#1F4E8C; text-decoration:underline;">Print the labels</a>
        @endif
    </div>
</div>
@endif
