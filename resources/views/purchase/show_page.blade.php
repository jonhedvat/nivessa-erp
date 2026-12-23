@extends('layouts.app')
@section('title', __('purchase.purchase_details'))

{{-- The purchase opened by its own link (invoice import, buy history). The lists
     load purchase.show into a popup instead; that one has no page around it. --}}
@section('content')
<div class="no-print" style="padding:15px 15px 0;">
    <a href="{{ action('PurchaseController@index') }}" class="btn btn-default"><i class="fa fa-arrow-left"></i> All purchases</a>
    <button type="button" class="btn btn-primary" onclick="window.print();"><i class="fa fa-print"></i> @lang('messages.print')</button>
</div>
<section class="content">
    <div class="box box-solid purchase-page">
        <style>.purchase-page .modal-header .close { display: none; }</style>
        @include('purchase.partials.show_details')
    </div>
</section>
@endsection

@section('javascript')
<script type="text/javascript">
    $(document).ready(function () {
        __currency_convert_recursively($('.purchase-page'));
    });
</script>
@endsection
