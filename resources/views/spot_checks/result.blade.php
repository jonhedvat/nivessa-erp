{{-- One finished check's grades. Needs $c (SpotChecks::load row). --}}
<div class="grades">
    @foreach(\App\Utils\SpotChecks::SCORES as $k => $info)
        <div><strong class="{{ $c->$k <= 5 ? 'low' : '' }}">{{ $c->$k }}/10</strong>{{ $info[0] }}
            @if(!empty($c->notes[$k]))<div class="note">{{ $c->notes[$k] }}</div>@endif
        </div>
    @endforeach
    <div><strong class="{{ $c->barcoded ? '' : 'low' }}">{{ $c->barcoded ? 'Yes' : 'No' }}</strong>Barcoded
        @if(!empty($c->notes['barcoded']))<div class="note">{{ $c->notes['barcoded'] }}</div>@endif
    </div>
    <div><strong class="{{ $c->fullness === 'right' ? '' : 'low' }}">{{ \App\Utils\SpotChecks::FULLNESS[$c->fullness] ?? $c->fullness }}</strong>Stock
        @if(!empty($c->notes['fullness']))<div class="note">{{ $c->notes['fullness'] }}</div>@endif
    </div>
</div>
@if($c->comment)
    <div class="comment"><strong>Comment:</strong> {{ $c->comment }}</div>
@endif
