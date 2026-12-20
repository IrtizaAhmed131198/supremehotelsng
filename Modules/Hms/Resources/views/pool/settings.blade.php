@extends('layouts.app')
@section('title', __('hms::lang.pool_settings'))
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.pool_settings')</h1>
    @include('hms::pool.toolbar')
    @component('components.widget', ['title'=>'Facilities'])
    <p>Enter approved hotel capacity and prices. No sample facility or rate is created. All hours use {{ $zone }}.</p>
    <div class="tw-flex tw-flex-wrap tw-gap-2"><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.settings') }}">New facility</a>@foreach($facilities as $f)<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.settings',['facility_id'=>$f->id]) }}">{{ $f->name }}</a>@endforeach</div>
    @endcomponent
    @component('components.widget', ['title'=>$facility ? 'Edit facility' : 'Create facility'])
    <form method="post" action="{{ route('hms.pool.settings.save') }}">@csrf
        <input type="hidden" name="id" value="{{ $facility->id ?? '' }}"><input type="hidden" name="version" value="{{ $facility->version ?? 0 }}">
        <div class="row">
            <div class="col-sm-6 form-group"><label for="name">Name</label><input class="form-control" id="name" name="name" maxlength="150" value="{{ old('name',$facility->name ?? '') }}" required></div>
            <div class="col-sm-6 form-group"><label for="location_id">Accounting location</label><select class="form-control" id="location_id" name="location_id" required><option value="">Select location</option>@foreach($locations as $l)<option value="{{ $l->id }}" @selected(old('location_id',$facility->location_id ?? '')==$l->id)>{{ $l->name }}</option>@endforeach</select></div>
            @foreach(['capacity'=>'Facility capacity','slot_capacity'=>'Session capacity','slot_minutes'=>'Session minutes','buffer_minutes'=>'Buffer minutes'] as $field=>$label)<div class="col-sm-3 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="number" min="{{ $field==='buffer_minutes' ? 0 : 1 }}" id="{{ $field }}" name="{{ $field }}" value="{{ old($field,$facility->$field ?? '') }}" required></div>@endforeach
            @foreach(['opens'=>'Opens','closes'=>'Closes'] as $field=>$label)<div class="col-sm-4 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="time" id="{{ $field }}" name="{{ $field }}" value="{{ old($field,$facility->$field ?? '') }}" required></div>@endforeach
            <div class="col-sm-4 form-group"><label for="active">Status</label><select class="form-control" id="active" name="active"><option value="1" @selected(old('active',$facility->active ?? true))>Active</option><option value="0" @selected(!old('active',$facility->active ?? true))>Inactive</option></select></div>
            @if($facility)<div class="col-sm-8 form-group"><label for="service_variation_id">Existing non-stock Pool service product</label><select class="form-control" id="service_variation_id" name="service_variation_id"><option value="">Not configured — billing/admission of chargeable bookings blocked</option>@foreach($services as $service)<option value="{{ $service->id }}" @selected(old('service_variation_id',$facility->service_variation_id)==$service->id)>{{ $service->product->name }} · {{ $service->sub_sku }}</option>@endforeach</select></div>@endif
            <div class="col-sm-4 form-group"><label for="allow_walkins">Walk-in reservations</label><select class="form-control" id="allow_walkins" name="allow_walkins"><option value="0" @selected(!($facility->allow_walkins ?? false))>Disabled</option><option value="1" @selected($facility->allow_walkins ?? false)>Allowed during open session</option></select></div>
            <div class="col-sm-6 form-group"><label for="notifications_enabled">In-app Pool alerts</label><select id="notifications_enabled" name="notifications_enabled" class="form-control"><option value="0" @selected(!($facility->notifications_enabled??false))>Disabled</option><option value="1" @selected($facility->notifications_enabled??false)>Enabled for authorised staff</option></select></div>
            <div class="col-sm-6 form-group"><label for="session_warning_minutes">Session-ending warning (minutes; blank disables)</label><input id="session_warning_minutes" name="session_warning_minutes" type="number" min="1" max="1440" class="form-control" value="{{ $facility->session_warning_minutes??'' }}"></div>
        </div>
        <p class="help-block">Closing earlier than opening means the next day. Sessions include a buffer before the next start. Future reservations protect the existing schedule and capacity. Accounting location stays fixed after any reservation exists.</p>
        <fieldset class="form-group"><legend class="tw-text-base">Operating weekdays</legend>@foreach([1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun'] as $day=>$label)<label class="checkbox-inline"><input type="checkbox" name="weekdays[]" value="{{ $day }}" @checked(in_array($day,old('weekdays',$facility->weekdays ?? [])))>{{ $label }}</label>@endforeach</fieldset>
        <fieldset class="form-group"><legend class="tw-text-base">Allowed visitors</legend>@foreach(['in_house'=>'In-house','external'=>'External'] as $value=>$label)<label class="checkbox-inline"><input type="checkbox" name="visitor_types[]" value="{{ $value }}" @checked(in_array($value,old('visitor_types',$facility->visitor_types ?? [])))>{{ $label }}</label>@endforeach</fieldset>
        <div class="form-group"><label for="reason">Change reason</label><input class="form-control" id="reason" name="reason" maxlength="1000" required></div>
        <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">Save facility</button>
    </form>
    @endcomponent
    @if($facility)
    @component('components.widget', ['title'=>'Add effective rate'])
    <p>Rates are immutable. Add a replacement rate and disable the old one; saved reservations retain their original quote. Tax is exclusive on base plus service charge.</p>
    <form method="post" action="{{ route('hms.pool.rates',$facility->id) }}">@csrf
        <div class="row">
            <div class="col-sm-4 form-group"><label for="rate_name">Rate name</label><input class="form-control" id="rate_name" name="name" maxlength="150" required></div>
            <div class="col-sm-4 form-group"><label for="visitor_type">Visitor type</label><select class="form-control" id="visitor_type" name="visitor_type">@foreach($facility->visitor_types as $type)<option value="{{ $type }}">{{ ucfirst(str_replace('_',' ',$type)) }}</option>@endforeach</select></div>
            <div class="col-sm-4 form-group"><label for="mode">Pricing</label><select class="form-control" id="mode" name="mode"><option value="per_person">Per person</option><option value="group">Flat group</option></select></div>
            @foreach(['adult_price'=>'Adult price','child_price'=>'Child price','group_price'=>'Flat group price','service_percent'=>'Service charge %'] as $field=>$label)<div class="col-sm-3 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="number" min="0" step="0.0001" id="{{ $field }}" name="{{ $field }}" required></div>@endforeach
            @foreach(['min_people'=>'Minimum people','max_people'=>'Maximum people'] as $field=>$label)<div class="col-sm-3 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="number" min="1" id="{{ $field }}" name="{{ $field }}" required></div>@endforeach
            @foreach(['effective_from'=>'Effective from','effective_to'=>'Effective through'] as $field=>$label)<div class="col-sm-3 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="date" id="{{ $field }}" name="{{ $field }}" required></div>@endforeach
            <div class="col-sm-6 form-group"><label for="tax_id">Existing tax rate</label><select class="form-control" id="tax_id" name="tax_id"><option value="">No tax</option>@foreach($taxes as $t)<option value="{{ $t->id }}">{{ $t->name }} ({{ $t->amount }}%)</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="complimentary">Zero-charge eligibility</label><select class="form-control" id="complimentary" name="complimentary"><option value="0">No complimentary pricing</option><option value="1">Explicit complimentary rule</option></select></div>
            <div class="col-sm-12 form-group"><label for="complimentary_reason">Complimentary rule/reason (required for any zero price)</label><input class="form-control" id="complimentary_reason" name="complimentary_reason" maxlength="255"></div>
        </div><p class="help-block">Enter 0 for prices unused by the selected pricing mode. Applicable zero prices require a complimentary rule.</p>
        <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">Add rate</button>
    </form>
    <div class="table-responsive tw-mt-4"><table class="table table-bordered table-striped"><thead><tr><th>Rate / eligibility</th><th>Prices (adult / child / group)</th><th>Effective dates</th><th>Status</th></tr></thead><tbody>@foreach($rates as $rate)<tr><td>{{ $rate->name }} · {{ $rate->visitor_type }} · {{ $rate->mode }} · {{ $rate->min_people }}–{{ $rate->max_people }} people</td><td>{{ $rate->adult_price }} / {{ $rate->child_price }} / {{ $rate->group_price }}</td><td>{{ $rate->effective_from }} – {{ $rate->effective_to }}</td><td>@if($rate->active)<form method="post" action="{{ route('hms.pool.rates.disable',$facility->id) }}">@csrf<input type="hidden" name="rate_id" value="{{ $rate->id }}"><input type="hidden" name="version" value="{{ $rate->version }}"><label class="sr-only" for="disable_{{ $rate->id }}">Disable reason</label><input class="form-control" id="disable_{{ $rate->id }}" name="reason" placeholder="Disable reason" required maxlength="1000"><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Disable</button></form>@else Disabled @endif</td></tr>@endforeach</tbody></table></div>
    @endcomponent
    @can('hms.pool_closures')
    @component('components.widget', ['title'=>'Planned closure'])
    <p>Closure must not overlap existing reservations, including their buffer. Times use {{ $zone }}.</p>
    <form method="post" action="{{ route('hms.pool.closures',$facility->id) }}">@csrf<input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><div class="row">@foreach(['starts_at'=>'Starts','ends_at'=>'Ends'] as $field=>$label)<div class="col-sm-6 form-group"><label for="{{ $field }}">{{ $label }}</label><input class="form-control" type="datetime-local" id="{{ $field }}" name="{{ $field }}" required></div>@endforeach</div><div class="form-group"><label for="closure_reason">Reason</label><input class="form-control" id="closure_reason" name="reason" required maxlength="1000"></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Add closure</button></form>
    <ul class="tw-mt-4">@foreach($closures as $c)<li>{{ \Carbon\CarbonImmutable::parse($c->starts_at,'UTC')->tz($zone)->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($c->ends_at,'UTC')->tz($zone)->format('d M Y H:i') }}: {{ $c->reason }}</li>@endforeach</ul>
    @endcomponent
    @endcan
    @endif
</section>
@endsection
