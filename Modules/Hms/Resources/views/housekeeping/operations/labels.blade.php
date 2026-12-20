@extends('layouts.app')
@section('title',__('hms::lang.ho_labels'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header no-print"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.ho_labels')</h1></section>
<section class="content">
@if(!$enabled)<div class="alert alert-info no-print">@lang('hms::lang.ho_qr_disabled')</div>@endif
@component('components.widget')
<form method="post" class="no-print" action="{{ route('hms.housekeeping.qr.generate') }}">@csrf<div class="form-group"><label for="reason">@lang('hms::lang.hk_reason')</label><input id="reason" name="reason" class="form-control" maxlength="2000" required></div><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.ho_generate_labels')</button> <button type="button" onclick="window.print()" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.ho_print')</button></form>
<div class="row">@foreach($roomRecords as $room)
<div class="col-sm-4" style="page-break-inside:avoid;text-align:center;padding:20px">
<h3>{{ $room->room_number }}</h3><img class="center-block" alt="{{ __('hms::lang.ho_room_qr').' '.$room->room_number }}" width="180" height="180" src="data:image/png;base64,{{ DNS2D::getBarcodePNG(route('hms.housekeeping.qr.room',$items[$room->id]->token),'QRCODE',5,5) }}"><p>@lang('hms::lang.ho_qr_login')</p>
<form method="post" class="no-print" action="{{ route('hms.housekeeping.qr.generate') }}">@csrf<input type="hidden" name="room_id" value="{{ $room->id }}"><input type="hidden" name="version" value="{{ $items[$room->id]->version }}"><div class="form-group"><label>@lang('hms::lang.hk_reason')<input name="reason" class="form-control" maxlength="2000" required></label></div><button class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-error tw-rounded-full">@lang('hms::lang.ho_rotate')</button></form>
</div>
@endforeach</div>
@endcomponent
</section>
@endsection
