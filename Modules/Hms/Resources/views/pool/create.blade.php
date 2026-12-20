@extends('layouts.app')
@section('title', __('hms::lang.pool_new'))
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.pool_new')</h1>
    @include('hms::pool.toolbar')
    @component('components.widget', ['title'=>'Choose facility and operating date'])
    <form method="get" class="row"><div class="col-sm-5 form-group"><label for="choose_facility">Facility</label><select class="form-control" id="choose_facility" name="facility_id" required>@foreach($facilities as $f)<option value="{{ $f->id }}" @selected($facility && $facility->id==$f->id)>{{ $f->name }}</option>@endforeach</select></div><div class="col-sm-4 form-group"><label for="date">Operating date ({{ $zone }})</label><input class="form-control" type="date" id="date" name="date" value="{{ $date }}" required></div><div class="col-sm-3 form-group"><label class="tw-block">&nbsp;</label><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Load sessions</button></div></form>
    @endcomponent
    @if($facility && count($slots) && $rates->count())
    @component('components.widget', ['title'=>'Guest and session'])
    <form id="pool-booking" method="post" action="{{ route('hms.pool.store') }}" data-quote="{{ route('hms.pool.quote') }}" data-guests="{{ route('hms.pool.guests') }}">@csrf
        <input type="hidden" name="facility_id" value="{{ $facility->id }}"><input type="hidden" name="operating_date" value="{{ $date }}"><input type="hidden" name="creation_key" value="{{ $creationKey }}"><input type="hidden" name="quote_token" id="quote_token" value="">
        <div class="row">
            <div class="col-sm-6 form-group"><label for="guest_search">Find existing customer (name or reference)</label><div class="input-group"><input class="form-control" id="guest_search" maxlength="100"><span class="input-group-btn"><button class="btn btn-default" type="button" id="pool-find">Search</button></span></div></div>
            <div class="col-sm-6 form-group"><label for="contact_id">Existing customer</label><select class="form-control" id="contact_id" name="contact_id" required><option value="">Search and select customer</option></select></div>
            <div class="col-sm-6 form-group"><label for="visitor_type">Visitor type</label><select class="form-control" id="visitor_type" name="visitor_type">@foreach($facility->visitor_types as $type)<option value="{{ $type }}">{{ ucfirst(str_replace('_',' ',$type)) }}</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="stay_id">Active checked-in stay (in-house only)</label><select class="form-control" id="stay_id" name="stay_id"><option value="">No stay selected</option></select></div>
            <div class="col-sm-6 form-group"><label for="slot">Session ({{ $zone }})</label><select class="form-control" id="slot" name="slot" required>@foreach($slots as $slot)<option value="{{ $slot['key'] }}">{{ $slot['label'] }}</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="rate_id">Rate package</label><select class="form-control" id="rate_id" name="rate_id" required>@foreach($rates as $r)<option value="{{ $r->id }}">{{ $r->name }} · {{ $r->visitor_type }} · {{ $r->mode }} · {{ $r->min_people }}–{{ $r->max_people }} people</option>@endforeach</select></div>
            @foreach(['adults'=>'Adults','children'=>'Children'] as $field=>$label)<div class="col-sm-3 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="number" min="0" max="10000" name="{{ $field }}" id="{{ $field }}" value="{{ old($field) }}" required></div>@endforeach
            <div class="col-sm-6 form-group"><label for="source">Booking source</label><input class="form-control" id="source" name="source" maxlength="80" value="{{ old('source') }}" placeholder="e.g. reception, phone" required></div>
        </div>
        <div class="form-group"><label for="notes">Special requests</label><textarea class="form-control" id="notes" name="notes" maxlength="3000">{{ old('notes') }}</textarea></div>
        @if($facility->allow_walkins)@can('hms.pool_reception')<div class="checkbox"><label><input type="checkbox" name="walkin" value="1">Walk-in for a session currently open (admit visitors on the confirmation screen)</label></div>@endcan @endif
        <p>Reservation holds capacity with payment pending. Unpaid admission is allowed; the balance remains due. Admission and billing are handled on the confirmation screen.</p>
        <div class="checkbox"><label><input type="checkbox" name="policy_ack" value="1" required>I have explained the reservation and payment policy to the guest.</label></div>
        <div id="pool-result" class="alert alert-info" role="status" aria-live="polite">Check availability and pricing before saving.</div>
        <div class="tw-flex tw-flex-wrap tw-gap-2"><button type="button" id="pool-quote" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Check availability &amp; quote</button><button id="pool-save" disabled class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">Save reservation · payment pending</button></div>
        <noscript><p class="alert alert-warning">Enable JavaScript to check the live session quote and save this reservation.</p></noscript>
    </form>
    @endcomponent
    @else
    <div class="alert alert-info">No configured sessions and effective rates for this selection. A permitted administrator must complete Pool Settings.</div>
    @endif
</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-pool.js') }}"></script>@endsection
