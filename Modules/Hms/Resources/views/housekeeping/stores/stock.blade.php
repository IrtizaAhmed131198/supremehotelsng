@extends('layouts.app')
@section('title', __('hms::lang.hs_title'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hs_title')</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="alert alert-info">@lang('hms::lang.hs_native_help')</div>
@can('purchase.create')<div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5 tw-mb-4"><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ action([\App\Http\Controllers\PurchaseController::class,'create']) }}">@lang('purchase.add_purchase')</a><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ action([\App\Http\Controllers\StockTransferController::class,'create']) }}">@lang('hms::lang.hs_native_transfer')</a></div>@endcan
@component('components.widget')
<form method="get" class="form-inline"><label for="location">@lang('hms::lang.hs_location')</label><select id="location" name="location" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($locations as $location)<option value="{{ $location->id }}" @selected(request('location') == $location->id)>{{ $location->name }}</option>@endforeach</select> <button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.hk_filter')</button></form>
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hs_product')</th><th>@lang('hms::lang.hs_location')</th><th>@lang('hms::lang.hs_mode')</th><th>@lang('hms::lang.hs_native_qty')</th><th>@lang('hms::lang.hs_minimum')</th><th>@lang('hms::lang.hk_action')</th></tr></thead><tbody>
@forelse($items as $item)<tr><td>{{ $item->variation->product->name }} · {{ $item->variation->name }} ({{ $item->variation->product->unit->short_name }})</td><td>{{ $item->location->name }}</td><td>@lang('hms::lang.hs_'.$item->mode)</td><td>{{ $item->native_quantity }} @if($item->native_quantity < $item->minimum_qty)<span class="label label-warning">@lang('hms::lang.hs_low')</span>@endif</td><td>{{ $item->minimum_qty }}</td><td><a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.stock.show', $item->id) }}">@lang('hms::lang.hs_movements')</a></td></tr>
@empty<tr><td colspan="6">@lang('hms::lang.hs_empty')</td></tr>@endforelse
</tbody></table></div>{{ $items->links() }}
@endcomponent
@can('hms.supplies_manage')
@component('components.widget', ['title' => __('hms::lang.hs_setup')])
<form method="post" action="{{ route('hms.housekeeping.stock.setup') }}">@csrf
<div class="row"><div class="col-sm-6 form-group"><label for="location_id">@lang('hms::lang.hs_location')</label><select id="location_id" name="location_id" class="form-control" required>@foreach($locations as $location)<option value="{{ $location->id }}">{{ $location->name }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="variation_id">@lang('hms::lang.hs_product')</label><select id="variation_id" name="variation_id" class="form-control select2" required>@foreach($variations as $variation)<option value="{{ $variation->id }}">{{ $variation->product->name }} · {{ $variation->name }} · {{ $variation->sub_sku }} ({{ optional($variation->product->unit)->short_name }})</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="mode">@lang('hms::lang.hs_mode')</label><select id="mode" name="mode" class="form-control" required><option value="consumable">@lang('hms::lang.hs_consumable')</option><option value="reusable">@lang('hms::lang.hs_reusable')</option></select></div><div class="col-sm-6 form-group"><label for="minimum_qty">@lang('hms::lang.hs_minimum')</label><input id="minimum_qty" name="minimum_qty" type="number" min="0" max="999999999" step="0.0001" class="form-control" required></div></div>
<p class="help-block">@lang('hms::lang.hs_setup_help')</p><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_save')</button>
</form>
@endcomponent
@endcan
</section>
@endsection
