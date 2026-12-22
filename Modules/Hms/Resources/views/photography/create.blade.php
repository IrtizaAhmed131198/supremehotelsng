@extends('layouts.app')
@section('title','New Photography Booking')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">New Photography Booking</h1>
    @include('hms::photography.toolbar')
    @component('components.widget',['title'=>'Guest, activity and venue'])
    <form id="photo-booking" method="post" action="{{ route('hms.photography.store') }}" data-quote="{{ route('hms.photography.quote') }}" data-guests="{{ route('hms.photography.guests') }}">@csrf
        <input type="hidden" name="creation_key" value="{{ old('creation_key',$creationKey) }}"><input type="hidden" id="quote_token" name="quote_token" value="">
        <div class="row">
            <div class="col-sm-6 form-group"><label for="guest_search">Find existing customer</label><div class="input-group"><input class="form-control" id="guest_search" maxlength="100" placeholder="Name or customer reference"><span class="input-group-btn"><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary" id="photo-find" type="button">Search</button></span></div></div>
            <div class="col-sm-6 form-group"><label for="contact_id">Customer</label><select class="form-control" name="contact_id" id="contact_id" required><option value="">Search and select customer</option></select></div>
            <div class="col-sm-6 form-group"><label for="visitor_type">Guest type</label><select class="form-control" id="visitor_type" name="visitor_type"><option value="external">External visitor</option><option value="in_house">Active hotel guest</option></select></div>
            <div class="col-sm-6 form-group"><label for="stay_id">Active checked-in stay</label><select class="form-control" id="stay_id" name="stay_id" disabled><option value="">No stay selected</option></select></div>
            <div class="col-sm-6 form-group"><label for="category_id">Category</label><select class="form-control" id="category_id" name="category_id" required><option value="">Choose category</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected(old('category_id')==$c->id)>{{ $c->name }}</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="activity">Activity / purpose</label><input class="form-control" id="activity" name="activity" value="{{ old('activity') }}" required maxlength="1000"></div>
            @foreach(['starts_at'=>'Start','ends_at'=>'End'] as $key=>$label)<div class="col-sm-6 form-group"><label for="{{ $key }}">{{ $label }} ({{ $zone }})</label><input type="datetime-local" class="form-control" id="{{ $key }}" name="{{ $key }}" value="{{ old($key) }}" required></div>@endforeach
            @foreach(['people'=>'Participants','crew'=>'Crew'] as $key=>$label)<div class="col-sm-3 form-group"><label for="{{ $key }}">{{ $label }}</label><input type="number" class="form-control" id="{{ $key }}" name="{{ $key }}" min="{{ $key==='people' ? 1 : 0 }}" max="10000" value="{{ old($key,$key==='crew' ? 0 : '') }}" required></div>@endforeach
        </div>
        <fieldset><legend>Venues</legend><p>Select all areas needed. Every selected venue is reserved for the full booking time. Choose venues within one accounting location.</p>
        <div class="row">@forelse($venues as $v)<div class="col-sm-6"><label class="photo-venue"><input type="checkbox" name="venue_ids[]" value="{{ $v->id }}" @checked(in_array($v->id,old('venue_ids',[]))) @disabled($v->config['state']==='prohibited')> <strong>{{ $v->name }}</strong><span>{{ ucfirst($v->config['state']) }} &middot; Capacity {{ $v->config['capacity'] }} &middot; {{ $v->config['opens'] }} &ndash; {{ $v->config['closes'] }}</span><span>{{ $v->config['rules'] }}</span></label></div>@empty<div class="col-xs-12"><p>No active venues. Ask an authorised administrator to complete Photography Settings.</p></div>@endforelse</div></fieldset>
        @if($equipment->count())<fieldset><legend>Equipment</legend><p>Enter quantities only for equipment you will bring. Each selected venue must permit it.</p><div class="row">@foreach($equipment as $index=>$name)<div class="col-sm-4 form-group"><input type="hidden" name="equipment[{{ $index }}][name]" value="{{ $name }}"><label for="equipment_{{ $index }}">{{ $name }}</label><input class="form-control" type="number" min="0" max="10000" id="equipment_{{ $index }}" name="equipment[{{ $index }}][quantity]" value="0" required></div>@endforeach</div></fieldset>@endif
        <div class="form-group"><label for="notes">Notes</label><textarea class="form-control" id="notes" name="notes" maxlength="3000">{{ old('notes') }}</textarea></div>
        <p>Mobile photography is chargeable under configured rates. Hotel guests receive an exemption only when an explicit rule applies. Hourly fees round up to each started hour; participant fees include crew. Any exemption applies before service and tax.</p>
        <div class="checkbox"><label><input type="checkbox" name="policy_ack" value="1" required> I have reviewed the venue rules, quoted charges, requested equipment and time limits with the customer.</label></div>
        <div id="photo-feedback" role="status" aria-live="polite"></div>
        <div id="photo-quote" hidden></div>
        <div class="photo-toolbar"><button type="button" id="photo-review" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Review Quote &amp; Availability</button><button id="photo-save" class="tw-dw-btn tw-dw-btn-primary tw-rounded-full" disabled>Save Booking</button></div>
    </form>
    @endcomponent
</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-photography.js') }}"></script>@endsection
