@extends('layouts.app')
@section('title', 'Pull Lists')

@section('content')
<style>
    .pll h1 { margin:0 0 4px; font-size:24px; }
    .pll p.lead { font-size:15px; margin:0 0 14px; color:#222; }
    .pll table { width:100%; background:#fff; font-size:15px; }
    .pll th { background:#3B2E2A; color:#FFEE94; font-size:12px; padding:6px; }
    .pll td { padding:8px 6px !important; border-top:1px solid #e5e5e5; }
    .pll-new { margin-top:22px; max-width:760px; }
    .pll-new h2 { font-size:19px; margin:0 0 8px; }
    .pll-new label { display:block; font-weight:600; margin:10px 0 4px; }
    .pll-new input, .pll-new textarea { width:100%; padding:7px; border:1px solid #bbb; border-radius:4px; font-size:14px; }
    .pll-new .hint { font-size:13px; color:#333; margin:3px 0 0; }
    .pll-new button { margin-top:12px; background:#3B2E2A; color:#FFEE94; border:0; border-radius:4px; padding:9px 18px; font-weight:700; }
</style>
<section class="content pll">
  <div class="box box-solid"><div class="box-body">
    <h1>Pull Lists</h1>
    <p class="lead">Big customer orders to pull from the stores, with Picked, Can't find and notes for each record.</p>
    @if(count($lists))
    <table class="table">
        <thead><tr><th>Order</th><th>Due</th><th>Records</th><th>Picked</th><th>Created</th></tr></thead>
        <tbody>
        @foreach($lists as $l)
        <tr>
            <td><a href="/pull-lists/{{ $l['slug'] }}"><b>{{ $l['title'] }}</b></a></td>
            <td>{{ $l['due'] }}</td>
            <td>{{ $l['count'] }}</td>
            <td>{{ $l['picked'] }} of {{ $l['count'] }}</td>
            <td>{{ $l['created'] ? \Carbon\Carbon::parse($l['created'])->format('m/d/y g:ia') : '' }}</td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @else
    <p>No pull lists yet.</p>
    @endif

    @if($isOwner)
    <form class="pll-new" method="POST" action="/pull-lists">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <h2>Start a new pull list</h2>
        <label for="pll-title">Name</label>
        <input id="pll-title" name="title" placeholder="Acme Holiday Party" required>
        <label for="pll-customer">Customer</label>
        <input id="pll-customer" name="customer" placeholder="Acme" required>
        <label for="pll-due">Due</label>
        <input id="pll-due" name="due" placeholder="Fri 12/18/26">
        <label for="pll-lines">Records</label>
        <textarea id="pll-lines" name="lines" rows="10" placeholder="POS-39049, 20&#10;0194397170511, 35&#10;153667, 20" required></textarea>
        <p class="hint">One record per line: the SKU or ERP product id, a comma, then the customer's price. Cover, grade, bin, store, our price and cost fill in from the ERP.</p>
        <label for="pll-steps">Instructions for staff</label>
        <textarea id="pll-steps" name="steps" rows="4">Only pull once the deposit is in.
Pull the Hollywood warehouse bins first, then the Hollywood floor, then Pico. Pico records come back to Hollywood.
Keep the whole order together, bagged and labeled with the customer's name.
If a record is missing, press Can't find and write what you swapped in the note.</textarea>
        <button type="submit">Create pull list</button>
    </form>
    @endif
  </div></div>
</section>
@endsection
