@extends('layouts.app')
@section('title', 'Consignor logins')

@section('content')
@php
  $CP = \App\Services\ConsignorPortal::class;
  $money = function ($v) { return '$' . number_format((float) $v, 2); };
@endphp
<section class="content">
  <h1 style="margin-top:0;">Consignor logins</h1>
  <p>Suppliers who leave goods on consignment log in at <a href="{{ url('/consignor') }}" target="_blank">{{ url('/consignor') }}</a> to see what sold and what we owe them. Their items are everything on a purchase from their supplier contact since the start date.</p>

  @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
  @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

  @foreach($rows as $row)
    @php $a = $row['acct']; $r = $row['r']; @endphp
    <div class="box box-solid">
      <div class="box-body">
        <h3 style="margin-top:0;">{{ $a['name'] }} <small>login: <strong>{{ $a['username'] }}</strong> · since {{ $a['since'] }} · {{ $CP::tiersText($a['tiers']) }}</small></h3>
        <p style="font-size:16px;">
          <strong style="color:#2b6a2b;font-size:20px;">Owe {{ $money($r['owed']) }}</strong>
          &nbsp;·&nbsp; sold {{ $r['sold_units'] }} of {{ $r['taken_in'] }} ({{ $money($r['sales_total']) }} in sales)
          &nbsp;·&nbsp; {{ $r['in_store'] }} still in store
          &nbsp;·&nbsp; earned {{ $money($r['earned']) }}{{ $r['deducted'] > 0 ? ', deducted ' . $money($r['deducted']) . ' (' . implode(', ', array_column($a['deductions'], 'note')) . ')' : '' }}, paid {{ $money($r['paid']) }}
        </p>
        <form method="POST" action="{{ url('/consignment/suppliers/payout') }}" class="form-inline">
          {{ csrf_field() }}
          <input type="hidden" name="username" value="{{ $a['username'] }}">
          <input type="number" step="0.01" name="amount" class="form-control" placeholder="Amount paid" value="{{ $r['owed'] > 0 ? number_format($r['owed'], 2, '.', '') : '' }}" style="width:130px;">
          <input type="text" name="note" class="form-control" placeholder="Note (cash, Zelle...)" style="width:220px;">
          <button class="btn btn-primary" onclick="return confirm('Record this payment to {{ addslashes($a['name']) }}?');">Record payment</button>
        </form>
        @if($r['sales'])
        <details style="margin-top:10px;"><summary style="cursor:pointer;font-weight:600;">Sold items ({{ $r['sold_units'] }})</summary>
          <table class="table table-condensed" style="margin-top:6px;">
            <tr><th>Date</th><th>Item</th><th>SKU</th><th>Store</th><th class="text-right">Price</th><th class="text-right">Payout</th></tr>
            @foreach($r['sales'] as $s)
              <tr><td>{{ substr($s['date'], 0, 16) }}</td><td>{{ $s['name'] }}{{ $s['qty'] > 1 ? ' ×' . $s['qty'] : '' }}</td><td>{{ $s['sku'] }}</td><td>{{ $s['store'] }}</td><td class="text-right">{{ $money($s['sticker'] * $s['qty']) }}</td><td class="text-right">{{ $money($s['payout']) }}</td></tr>
            @endforeach
          </table>
        </details>
        @endif
      </div>
    </div>
  @endforeach

  <div class="box box-solid">
    <div class="box-body">
      <h3 style="margin-top:0;">Add or change a login</h3>
      <form method="POST" action="{{ url('/consignment/suppliers') }}">
        {{ csrf_field() }}
        <div class="row">
          <div class="col-sm-4 form-group"><label>Supplier</label>
            <select name="contact_id" class="form-control" required>
              <option value="">Pick supplier...</option>
              @foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name ?: $s->supplier_business_name }}</option>@endforeach
            </select></div>
          <div class="col-sm-2 form-group"><label>Username</label><input name="username" class="form-control" required></div>
          <div class="col-sm-2 form-group"><label>Password</label><input name="password" class="form-control" placeholder="blank = keep"></div>
          <div class="col-sm-2 form-group"><label>Items since</label><input type="date" name="since" class="form-control" required></div>
          <div class="col-sm-2 form-group"><label>Price → payout</label><input name="tiers" class="form-control" placeholder="35:20, 45:30" required></div>
        </div>
        <button class="btn btn-primary">Save login</button>
      </form>
    </div>
  </div>
</section>
@endsection
