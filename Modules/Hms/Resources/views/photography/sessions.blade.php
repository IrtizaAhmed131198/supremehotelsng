@extends('layouts.app')
@section('title','Photography Active Sessions')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography Active Sessions</h1>@include('hms::photography.toolbar')
@component('components.widget',['title'=>'Groups currently present'])<p>Times use {{ $zone }}. Permit expiry does not record an exit. Overdue groups continue to hold venue capacity until an actual checkout is recorded.</p>
<div class="table-responsive"><table class="table table-striped"><thead><tr><th>Booking</th><th>Allowed venues</th><th>Actual entry</th><th>Expected end</th><th>Participants / crew</th><th>Time remaining / overtime</th><th>Action</th></tr></thead><tbody>@forelse($sessions as $s)<tr><td>PHOTO-{{ $s->booking_id }}</td><td>{{ $s->venues }}</td><td>{{ \Carbon\CarbonImmutable::parse($s->started_at,'UTC')->tz($zone)->format('d M H:i') }}</td><td>{{ \Carbon\CarbonImmutable::parse($s->ends_at,'UTC')->tz($zone)->format('d M H:i') }}</td><td>{{ $s->people }} / {{ $s->crew }}</td><td>{{ \Carbon\CarbonImmutable::parse($s->ends_at,'UTC')->diffForHumans() }}</td><td><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.show',$s->booking_id) }}">Open Session / Exit</a></td></tr>@empty<tr><td colspan="7">No groups currently present.</td></tr>@endforelse</tbody></table></div>{{ $sessions->links() }}@endcomponent</section>
@endsection
