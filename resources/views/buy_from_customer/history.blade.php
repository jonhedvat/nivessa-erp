@extends('layouts.app')
@section('title', 'Buy from Customer History')

@section('content')
<section class="content-header">
    <h1>Buy from Customer <small>History</small></h1>
</section>

<section class="content">
    @if(session('status'))
        <div class="alert alert-{{ session('status.success') ? 'success' : 'danger' }}">
            {{ session('status.msg') }}
        </div>
    @endif

    @if(!empty($diagnostics))
        @php
            $diagOk = $diagnostics['total_in_db'] === $diagnostics['total_for_business'];
        @endphp
        <div class="alert alert-{{ $diagOk ? 'info' : 'warning' }}" style="margin-bottom:10px;">
            <strong>Records:</strong>
            {{ $diagnostics['total_for_business'] }} for your business (id {{ $diagnostics['business_id'] }})
            / {{ $diagnostics['total_in_db'] }} total in DB.
            @if(!empty($diagnostics['distinct_business_ids']))
                Business IDs in table: {{ implode(', ', $diagnostics['distinct_business_ids']) }}.
            @endif
            @if(!$diagnostics['show_all'])
                <a href="{{ route('buy-from-customer.history', ['show_all' => 1]) }}" class="btn btn-default btn-xs" style="margin-left:8px;">Show all (no business filter)</a>
            @else
                <a href="{{ route('buy-from-customer.history') }}" class="btn btn-default btn-xs" style="margin-left:8px;">Hide other businesses</a>
            @endif
        </div>
    @endif

    <div class="box box-solid">
        <div class="box-header with-border">
            <h3 class="box-title">Offer Records @if(!empty($diagnostics['show_all'])) <small>(showing ALL business IDs)</small> @endif</h3>
            <div class="box-tools">
                @if($is_admin)
                    <a href="{{ route('buy-from-customer.results') }}" class="btn btn-default btn-sm">
                        <i class="fa fa-line-chart"></i> Buy Results
                    </a>
                @endif
                <a href="{{ route('buy-from-customer.create') }}" class="btn btn-primary btn-sm">
                    <i class="fa fa-plus"></i> New Offer
                </a>
            </div>
        </div>
        <div class="box-body table-responsive">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>Buy record</th>
                        @if(!empty($diagnostics['show_all'])) <th>Biz</th> @endif
                        <th>Date</th>
                        <th>Store</th>
                        <th>Employee</th>
                        <th>Seller</th>
                        <th>Status</th>
                        <th>Final Cash</th>
                        <th>Final Credit</th>
                        <th>Payment</th>
                        <th>Final Accepted</th>
                        <th>Purchase Ref</th>
                        <th>Rejected Reason</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($offers as $offer)
                        @php
                            $pmKey = $offer->payment_method;
                            if (empty($pmKey)) {
                                $pmKey = $offer->payout_type === 'store_credit' ? 'store_credit' : 'cash_in_store';
                            }
                            $pmLabel = [
                                'cash_in_store' => 'Cash (in store)',
                                'store_credit' => 'Store credit',
                                'zelle_venmo' => 'Zelle / Venmo',
                            ][$pmKey] ?? ucfirst(str_replace('_', ' ', $offer->payout_type));
                            // The single "accepted" figure: store-credit payouts
                            // settle in credit, everything else (cash / Zelle) in
                            // cash. Shows the negotiated final for every row.
                            $finalAccepted = $offer->payout_type === 'store_credit'
                                ? $offer->final_offer_credit
                                : $offer->final_offer_cash;
                        @endphp
                        <tr>
                            <td>
                                {{ $offer->buy_record_number }}
                                @php $bfcBetaRec = ($betaOffers ?? [])[(string) $offer->id] ?? null; @endphp
                                @if($bfcBetaRec)
                                    <br><span title="Priced on the Beta buy form" style="display:inline-block; margin-top:3px; padding:1px 8px; border-radius:999px; font-size:11px; font-weight:600; background:#DCEBFF; color:#1F4E8C; border:1px solid #A9C8F0;">Beta @if((float) ($bfcBetaRec['bonus_cash'] ?? 0) > 0) +${{ number_format((float) $bfcBetaRec['bonus_cash'], 2) }} @elseif((float) ($bfcBetaRec['bonus_cash'] ?? 0) < 0) −${{ number_format(abs((float) $bfcBetaRec['bonus_cash']), 2) }} @endif</span>
                                @endif
                            </td>
                            @if(!empty($diagnostics['show_all'])) <td>{{ $offer->business_id }}</td> @endif
                            <td>{{ @format_datetime($offer->accepted_at ?? $offer->created_at) }}</td>
                            <td>{{ optional($offer->location)->name ?? '—' }}</td>
                            <td>{{ optional($offer->createdBy)->user_full_name ?? optional($offer->createdBy)->username ?? '—' }}</td>
                            <td>
                                @if($offer->seller_first_name || $offer->seller_last_name)
                                    {{ trim($offer->seller_first_name . ' ' . $offer->seller_last_name) }}
                                @else
                                    {{ $offer->seller_name ?: optional($offer->contact)->name ?: '-' }}
                                @endif
                                @if(!empty($offer->seller_phone))
                                    <br><small>{{ $offer->seller_phone }}</small>
                                @endif
                                @php
                                    $scBits = [];
                                    if (($offer->screen_intent ?? null) === 'curious') { $scBits[] = 'just curious'; }
                                    if (($offer->screen_intent ?? null) === 'unsure') { $scBits[] = 'not sure about selling'; }
                                    if (($offer->screen_other_offer ?? null) === 'yes') { $scBits[] = 'other offer' . (!empty($offer->screen_other_amount) ? ' $' . number_format((float) $offer->screen_other_amount, 0) : '') . (!empty($offer->screen_other_where) ? ' (' . $offer->screen_other_where . ')' : ''); }
                                    if (!empty($offer->screen_asking)) { $scBits[] = 'wants $' . number_format((float) $offer->screen_asking, 0); }
                                @endphp
                                @if(!empty($scBits))
                                    <br><small style="color:#8a6d3b;">{{ implode(' · ', $scBits) }}</small>
                                @endif
                            </td>
                            <td>
                                <span class="label bg-{{ $offer->status === 'accepted' ? 'green' : ($offer->status === 'rejected' ? 'red' : 'yellow') }}">{{ ucfirst($offer->status) }}</span>
                                @if($offer->is_donated)
                                    <span class="label bg-orange" title="No payout — collection was donated">Donated</span>
                                @endif
                            </td>
                            <td>@format_currency($offer->final_offer_cash)</td>
                            <td>@format_currency($offer->final_offer_credit)</td>
                            <td>{{ $pmLabel }}</td>
                            <td>
                                <strong>@format_currency($finalAccepted)</strong>
                                <br><small class="text-muted">{{ $pmLabel }}</small>
                            </td>
                            <td>
                                @if($offer->acceptedPurchase)
                                    <a href="{{ action('PurchaseController@show', [$offer->acceptedPurchase->id]) }}" target="_blank">
                                        #{{ $offer->acceptedPurchase->id }}
                                    </a>
                                @else
                                    -
                                @endif
                            </td>
                            <td>{{ $offer->rejection_reason ?: '-' }}</td>
                            <td>
                                @if($offer->status === 'draft')
                                    <a href="{{ route('buy-from-customer.edit', $offer->id) }}" class="btn btn-primary btn-xs" title="Reopen this draft to keep negotiating">
                                        <i class="fa fa-pencil"></i> Continue
                                    </a>
                                @endif
                                @if($offer->status === 'rejected')
                                    <a href="{{ route('buy-from-customer.intake-sheet', $offer->id) }}" class="btn btn-default btn-xs" title="See the items the seller said no to">
                                        <i class="fa fa-list"></i> View items
                                    </a>
                                @endif
                                @if($offer->status === 'accepted')
                                    <a href="{{ route('buy-from-customer.intake-sheet', $offer->id) }}" class="btn btn-default btn-xs" title="Print the intake sheet for this collection">
                                        <i class="fa fa-print"></i> Intake Sheet
                                    </a>
                                    <span class="text-muted small" title="Accepted offers can't be deleted — void the linked purchase first">locked</span>
                                @elseif(!empty($is_admin))
                                    <form method="POST" action="{{ route('buy-from-customer.destroy', $offer->id) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $offer->buy_record_number }}? This cannot be undone.');">
                                        @csrf
                                        <button type="submit" class="btn btn-danger btn-xs"><i class="fa fa-trash"></i></button>
                                    </form>
                                @else
                                    <span class="text-muted small" title="Only admins can delete buy-from-customer records">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ !empty($diagnostics['show_all']) ? 14 : 13 }}" class="text-center">No records yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            {{ $offers->links() }}
        </div>
    </div>
</section>
@endsection

