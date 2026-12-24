@extends('layouts.app')
@section('title','Photography & Video')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography &amp; Video</h1>
    @include('hms::photography.toolbar')
    <div class="row">@foreach(['bookings'=>'Bookings','pending'=>'Pending approval','unpaid'=>'Payment pending','exempt'=>'Full guest exemptions'] as $key=>$label)<div class="col-sm-3 col-xs-6"><div class="info-box"><span class="info-box-icon bg-aqua"><i class="fa fa-camera" aria-hidden="true"></i></span><div class="info-box-content"><span class="info-box-text">{{ $label }}</span><span class="info-box-number">{{ $totals[$key] }}</span></div></div></div>@endforeach</div>
    @component('components.widget',['title'=>'Booking calendar'])
    <p>Open sessions: <strong>{{ $totals['active'] }}</strong> &middot; Past scheduled end: <strong>{{ $totals['overdue'] }}</strong>. These current session counts cover bookings matching the selected date and filters; they are not historical attendance snapshots.</p>
    @can('hms.photography_sessions')<p><a class="tw-dw-btn tw-dw-btn-default tw-dw-btn-outline tw-rounded-full" href="{{ route('hms.photography.sessions') }}">Active sessions &amp; expected end times</a></p>@endcan
    @if($summaryLimited)<p class="text-muted">Narrow the booking filters to 2,000 or fewer records to see net billed totals.</p>@endif
    @if($billedSummary !== null)
    <p>Net billed for these bookings (native sales less credits; includes posted overtime):
        @forelse($billedSummary as $amount)<strong>{{ $amount['code'] }} {{ \Modules\Hms\Services\PhotographyBilling::decimal($amount['units']) }}</strong>{{ $loop->last ? '' : ' / ' }}@empty No posted bills.@endforelse
        <span class="text-muted">This is not cash collected or revenue by payment date.</span>
    </p>
    @endif
    <form method="get" class="row">
        <div class="col-sm-3 form-group"><label for="date">Date ({{ $zone }})</label><input id="date" name="date" type="date" class="form-control" value="{{ $date }}" required></div>
        <div class="col-sm-3 form-group"><label for="venue_id">Venue</label><select id="venue_id" name="venue_id" class="form-control"><option value="">All accessible venues</option>@foreach($venues as $v)<option value="{{ $v->id }}" @selected(request('venue_id')==$v->id)>{{ $v->name }}</option>@endforeach</select></div>
        <div class="col-sm-3 form-group"><label for="category_id">Category</label><select id="category_id" name="category_id" class="form-control"><option value="">All categories</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected(request('category_id')==$c->id)>{{ $c->name }}</option>@endforeach</select></div>
        <div class="col-sm-3 form-group"><label for="visitor_type">Guest type</label><select id="visitor_type" name="visitor_type" class="form-control"><option value="">All guests</option>@foreach(['external'=>'External visitor','in_house'=>'Active hotel guest'] as $key=>$label)<option value="{{ $key }}" @selected(request('visitor_type')===$key)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-sm-3 form-group"><label for="status">Status</label><select id="status" name="status" class="form-control"><option value="">All statuses</option>@foreach(['reserved'=>'Reserved','pending_approval'=>'Pending approval','rejected'=>'Rejected','in_progress'=>'In progress','completed'=>'Completed','no_show'=>'No-show','cancelled'=>'Cancelled'] as $key=>$label)<option value="{{ $key }}" @selected(request('status')===$key)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-sm-3 form-group photo-filter-action"><button class="tw-dw-btn tw-dw-btn-primary tw-rounded-full">Apply Filters</button></div>
    </form>
    <p class="text-muted">Times use {{ $zone }}. Pending approvals and reservations both hold venue capacity, including the configured buffer. Amounts are quoted charges awaiting payment or exemption clearance.</p>
    <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Reference</th><th>Category / activity</th><th>Venue / time</th><th>Participants + crew</th><th>Status</th><th>Quoted total</th></tr></thead><tbody>
        @forelse($bookings as $b)<tr><td><a href="{{ route('hms.photography.show',$b->id) }}">{{ $b->reference }}</a></td><td>{{ $b->snapshot['category']['name'] }}<br>{{ $b->activity }}</td><td>@foreach($b->snapshot['lines'] as $line)<div>{{ $line['venue']['name'] }}</div>@endforeach{{ \Carbon\CarbonImmutable::parse($b->starts_at,'UTC')->tz($b->snapshot['timezone'])->format('d M H:i') }} &ndash; {{ \Carbon\CarbonImmutable::parse($b->ends_at,'UTC')->tz($b->snapshot['timezone'])->format('d M H:i') }}</td><td>{{ $b->people }} + {{ $b->crew }}</td><td><span class="label {{ $b->status==='pending_approval' ? 'label-warning' : 'label-info' }}">{{ ucwords(str_replace('_',' ',$b->status)) }}</span><br>{{ ucfirst($b->payment_status) }}</td><td>{{ $b->snapshot['currency']['code'] }} {{ $b->total }}</td></tr>
        @empty<tr><td colspan="6">No bookings match these filters. Configure categories, venues and rates to start taking bookings.</td></tr>@endforelse
    </tbody></table></div>{{ $bookings->links() }}
    @endcomponent
    @if(request()->routeIs('hms.photography.calendar'))
    @foreach($venues->filter(fn($v)=>!request('venue_id') || $v->id==request('venue_id')) as $v)
    @component('components.widget',['title'=>$v->name])
        <p>{{ ucfirst($v->config['state']) }} &middot; Capacity {{ $v->config['capacity'] }} &middot; {{ $v->config['opens'] }} &ndash; {{ $v->config['closes'] }} &middot; {{ $v->config['exclusive'] ? 'Exclusive bookings' : 'Shared capacity' }}</p>
        <p>{{ $v->config['rules'] }}</p>
        <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Occupied from</th><th>Reserved through (includes buffer)</th><th>Reserved people</th><th>Sharing</th></tr></thead><tbody>
            @forelse($calendar->get($v->id,collect()) as $slot)<tr><td>{{ \Carbon\CarbonImmutable::parse($slot->starts_at,'UTC')->tz($zone)->format('d M H:i') }}</td><td>@include('hms::photography.calendar_end')</td><td>{{ $slot->people }}</td><td>{{ $v->config['exclusive'] ? 'Other bookings blocked' : 'Shared capacity; overlaps count towards capacity' }}</td></tr>@empty<tr><td colspan="4">No reserved times on this date. Venue opening rules and blocked dates still apply.</td></tr>@endforelse
        </tbody></table></div>
        <p class="text-muted">Occupied times include all reservations, including other staff’s customers. A new quote validates the remaining capacity at each selected venue.</p>
    @endcomponent
    @endforeach
    @endif
</section>
@endsection
