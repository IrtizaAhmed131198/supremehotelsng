@extends('layouts.app')
@section('title','Photography Permits')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography Permits</h1>@include('hms::photography.toolbar')
@component('components.widget',['title'=>'Issued permits'])
<form method="get" class="row"><div class="col-sm-6 form-group"><label for="reference">Permit reference</label><input class="form-control" name="reference" id="reference" value="{{ request('reference') }}" maxlength="60"></div><div class="col-sm-3 form-group"><label for="state">State</label><select class="form-control" name="state" id="state"><option value="">All</option>@foreach(['active','suspended','revoked'] as $state)<option value="{{ $state }}" @selected(request('state')===$state)>{{ ucfirst($state) }}</option>@endforeach</select></div><div class="col-sm-3 photo-filter-action"><button class="tw-dw-btn tw-dw-btn-primary tw-rounded-full">Apply Filters</button></div></form>
<p>Always verify current validity before entry; an active permit may be not yet valid, expired or blocked by current venue rules.</p>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Reference</th><th>Activity / venues</th><th>State</th><th>Actions</th></tr></thead><tbody>@forelse($permits as $p)<tr><td>{{ $p->reference }}</td><td>{{ $p->snapshot['activity'] }}@foreach($p->snapshot['venues'] as $venue)<div>{{ $venue['name'] }}</div>@endforeach</td><td>{{ ucfirst($p->state) }}</td><td><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.permit',$p->booking_id) }}">View / Print</a><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.show',$p->booking_id) }}">Booking</a></td></tr>@empty<tr><td colspan="4">No accessible permits match these filters.</td></tr>@endforelse</tbody></table></div>{{ $permits->links() }}
@endcomponent</section>
@endsection
