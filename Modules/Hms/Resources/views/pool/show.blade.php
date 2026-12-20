@extends('layouts.app')
@section('title', $booking->reference)
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $booking->reference }} · Reservation confirmation</h1>
    @include('hms::pool.toolbar')
    @component('components.widget')
    <dl class="dl-horizontal">
        <dt>Guest</dt><dd>{{ $contact->name }} ({{ $contact->contact_id }})</dd>
        <dt>Facility</dt><dd>{{ $booking->snapshot['facility']['name'] }}</dd>
        <dt>Operating date</dt><dd>{{ $booking->operating_date }}</dd>
        <dt>Session</dt><dd>{{ \Carbon\CarbonImmutable::parse($booking->starts_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($booking->ends_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M Y H:i') }} ({{ $booking->snapshot['timezone'] }})</dd>
        <dt>Visitors</dt><dd>{{ $booking->adults }} adults, {{ $booking->children }} children · {{ $booking->visitor_type }}</dd>
        <dt>Stay</dt><dd>{{ $booking->stay_id ? '#'.$booking->stay_id : 'External guest' }}</dd>
        <dt>Reservation</dt><dd>{{ ucfirst($booking->status) }}</dd><dt>Payment</dt><dd>{{ ucfirst($booking->payment_status) }}</dd>
        <dt>Rate</dt><dd>{{ $booking->snapshot['rate']['name'] }}</dd><dt>Base</dt><dd>{{ $booking->snapshot['base'] }}</dd>
        <dt>Service charge</dt><dd>{{ $booking->snapshot['service'] }}</dd><dt>Tax</dt><dd>{{ $booking->snapshot['tax_amount'] }} {{ $booking->snapshot['tax']['name'] ?? '' }}</dd>
        <dt>Quoted total</dt><dd><strong>{{ $booking->snapshot['currency']['code'] }} {{ $booking->snapshot['total'] }}</strong></dd>
        <dt>Source</dt><dd>{{ $booking->source }}</dd><dt>Special requests</dt><dd class="tw-whitespace-pre-wrap">{{ $booking->notes ?: '—' }}</dd>
    </dl>
    <p>{{ $booking->snapshot['tax_basis'] }}.</p><p>Original reservation policy: {{ $booking->snapshot['policy'] }}</p>
    <p class="help-block">This confirms the reservation and quoted amount. A payment receipt is issued when collection is completed.</p>
    <button type="button" onclick="window.print()" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full print-hide">Print confirmation</button>
    @endcomponent
    @if($installed)@include('hms::pool.operations')@endif
</section>
@endsection
