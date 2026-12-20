@extends('layouts.app')
@section('title', __('hms::lang.pool_dashboard'))
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ request()->routeIs('hms.pool.calendar') ? __('hms::lang.pool_calendar') : __('hms::lang.pool_dashboard') }}</h1>
    @include('hms::pool.toolbar')
    @component('components.widget')
    <form method="get" class="row">
        <div class="col-sm-5 form-group"><label for="facility_id">Facility</label><select id="facility_id" name="facility_id" class="form-control">@foreach($facilities as $f)<option value="{{ $f->id }}" @selected($facility && $facility->id==$f->id)>{{ $f->name }}</option>@endforeach</select></div>
        <div class="col-sm-4 form-group"><label for="date">Operating date ({{ $zone }})</label><input id="date" name="date" type="date" value="{{ $date }}" class="form-control" required></div>
        <div class="col-sm-3 form-group"><label for="filter_visitors">Visitors</label><select id="filter_visitors" name="visitor_type" class="form-control"><option value="">All</option>@foreach(['external'=>'External','in_house'=>'In-house'] as $value=>$label)<option value="{{ $value }}" @selected(request('visitor_type')===$value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-sm-6 form-group"><label for="filter_source">Source (exact match)</label><input id="filter_source" class="form-control" name="source" value="{{ request('source') }}" maxlength="80"></div>
        <div class="col-sm-6 form-group"><label class="tw-block">&nbsp;</label><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">View day</button></div>
    </form>
    <div class="tw-flex tw-flex-wrap tw-gap-2 tw-mb-4">@foreach([-1=>'Previous day',1=>'Next day'] as $offset=>$label)<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ request()->fullUrlWithQuery(['date'=>\Carbon\CarbonImmutable::parse($date)->addDays($offset)->toDateString()]) }}">{{ $label }}</a>@endforeach</div>
    <div class="row tw-text-lg"><div class="col-sm-4">Reservations: <strong>{{ $totals['bookings'] }}</strong></div><div class="col-sm-4">Reserved visitors: <strong>{{ $totals['people'] }}</strong></div><div class="col-sm-4">Payment pending: <strong>{{ $totals['pending'] }}</strong></div></div>
    <p class="help-block">Actual visitors inside now: <strong>{{ $inside }}</strong>. Reserved session capacity is separate from actual attendance. <a href="{{ route('hms.pool.reception') }}">Open reception</a></p>
    <p><strong>{{ $opening ? 'Opening check valid' : 'Admission requires a current passing opening check' }}</strong>. Calendar availability is for reservations; active safety holds block reservations and entry.</p>
    @endcomponent
    @component('components.widget', ['title'=>'Session calendar'])
    <div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Session ({{ $zone }})</th><th>Reserved at peak</th><th>Remaining</th><th>Status</th></tr></thead><tbody>
    @forelse($sessions as $slot)<tr><td>{{ $slot['label'] }}</td><td>{{ $slot['reserved'] }}</td><td>{{ $slot['remaining'] }}</td><td>{{ $slot['closed'] ? 'Closed' : ($slot['remaining'] ? 'Available' : 'Full') }}</td></tr>@empty<tr><td colspan="4">No sessions. Configure a facility and its operating days/hours first.</td></tr>@endforelse
    </tbody></table></div>
    @endcomponent
    @component('components.widget', ['title'=>'Reservations'])
    <div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Reference</th><th>Session</th><th>Visitors</th><th>Reservation</th><th>Payment</th></tr></thead><tbody>
    @forelse($bookings as $b)<tr><td><a href="{{ route('hms.pool.show',$b->id) }}">{{ $b->reference }}</a></td><td>{{ \Carbon\CarbonImmutable::parse($b->starts_at,'UTC')->tz($b->snapshot['timezone'])->format('d M H:i') }}</td><td>{{ $b->people }}</td><td>{{ ucfirst($b->status) }}</td><td>{{ ucfirst($b->payment_status) }}</td></tr>@empty<tr><td colspan="5">No reservations for this operating date.</td></tr>@endforelse
    </tbody></table></div>{{ $bookings->links() }}
    @endcomponent
</section>
@endsection
