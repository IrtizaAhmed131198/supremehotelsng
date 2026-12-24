@extends('layouts.app')
@section('title','Photography Permit')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography Permit</h1>@include('hms::photography.toolbar')
@component('components.widget',['title'=>$permit->reference])
    <p><strong>{{ ucfirst($permit->state) }}</strong> &middot; Issued {{ $permit->issued_at }} by staff #{{ $permit->issued_by }}. Verify the reference on the server before entry; a printed copy does not prove current validity.</p>
    <dl class="photo-summary"><dt>Organiser</dt><dd>{{ $contact->name }}</dd><dt>Booking</dt><dd>{{ $booking->reference }}</dd><dt>Activity</dt><dd>{{ $permit->snapshot['category'] }} &middot; {{ $permit->snapshot['activity'] }}</dd><dt>Valid window</dt><dd>{{ \Carbon\CarbonImmutable::parse($permit->snapshot['starts_at'],'UTC')->tz($permit->snapshot['timezone'])->format('d M Y H:i') }} &ndash; {{ \Carbon\CarbonImmutable::parse($permit->snapshot['ends_at'],'UTC')->tz($permit->snapshot['timezone'])->format('d M Y H:i') }} ({{ $permit->snapshot['timezone'] }})</dd><dt>Participants / crew limits</dt><dd>{{ $permit->snapshot['people'] }} / {{ $permit->snapshot['crew'] }}</dd><dt>Equipment</dt><dd>@forelse($permit->snapshot['equipment'] as $equipment){{ $equipment['name'] }} &times; {{ $equipment['quantity'] }} @empty None @endforelse</dd><dt>Clearance on issue</dt><dd>{{ ucwords(str_replace('_',' ',$permit->snapshot['payment_clearance'])) }}</dd><dt>Booking approver</dt><dd>{{ $permit->snapshot['approved_by'] ? 'Staff #'.$permit->snapshot['approved_by'] : 'Approval not required' }}</dd><dt>Exemption approver</dt><dd>{{ $permit->snapshot['exemption_approved_by'] ? 'Staff #'.$permit->snapshot['exemption_approved_by'] : 'Not applicable' }}</dd></dl>
    @foreach($permit->snapshot['venues'] as $venue)<h3 class="tw-font-bold">{{ $venue['name'] }}</h3><p>{{ $venue['rules'] }}</p>@endforeach
    <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-rounded-full no-print photo-print">Print Permit</button>
    @can('hms.photography_verify')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full no-print" href="{{ route('hms.photography.verify',['reference'=>$permit->reference]) }}">Verify Current Status</a>@endcan
@endcomponent</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-photography-print.js') }}"></script>@endsection
