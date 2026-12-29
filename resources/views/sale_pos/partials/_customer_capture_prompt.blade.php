{{-- "Do you have an account with us?" reminder, always visible above the
     customer search on /pos/create. Was a click-through popup on every sale
     (2026-07-19); changed 2026-12-28 to a plain on-screen reminder so cashiers
     don't have to close it each time. Nothing here is clickable: the search
     box and Sign Up button sit right below it.
     Reward numbers come from Settings, Store Credit Rewards. --}}
@php
    $ccEnabled = session('business.enable_spend_credit_reward');
    $ccEnabled = is_null($ccEnabled) ? true : (bool) $ccEnabled;
    $ccAmount  = session('business.spend_credit_reward_amount');
    $ccAmount  = ($ccAmount === null || $ccAmount === '') ? 5 : (float) $ccAmount;
    $ccPer     = session('business.spend_credit_reward_per');
    $ccPer     = ((float) $ccPer > 0) ? (float) $ccPer : 100;
    $ccSym     = session('currency.symbol', '$');
    // Trim trailing .00 so "$5" reads better than "$5.00" in the script.
    $ccAmountF = rtrim(rtrim(number_format($ccAmount, 2), '0'), '.');
    $ccPerF    = rtrim(rtrim(number_format($ccPer, 2), '0'), '.');
@endphp
<div class="pos-ask-account" style="background:#fef3c7; border:1px solid #f59e0b; border-left-width:6px; border-radius:8px; padding:10px 14px; margin-bottom:12px; color:#1f2937; line-height:1.4;">
    <div style="font-size:17px; font-weight:700;">Ask every customer: &ldquo;Do you have an account with us?&rdquo;</div>
    @if($ccEnabled)
    <div style="font-size:14px; margin-top:2px;">
        If not: &ldquo;It&rsquo;s free. Spend {{ $ccSym }}{{ $ccPerF }} with us over time and get {{ $ccSym }}{{ $ccAmountF }} in store credit. I just need your name and phone number.&rdquo;
    </div>
    @endif
</div>
