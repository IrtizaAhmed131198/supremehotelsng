@extends('layouts.app')
@section('title',$booking->reference)
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $booking->reference }}</h1>
    @include('hms::photography.toolbar')
    @component('components.widget',['title'=>'Booking confirmation'])
        <div class="alert alert-info">Booking: {{ ucwords(str_replace('_',' ',$booking->status)) }}. Payment: {{ ucfirst($money['status']) }}. This confirmation is not an entry permit.</div>
        <dl class="photo-summary"><dt>Customer</dt><dd>{{ $contact->name }} ({{ $contact->contact_id }})</dd><dt>Category / activity</dt><dd>{{ $booking->snapshot['category']['name'] }} / {{ $booking->activity }}</dd><dt>Guest type</dt><dd>{{ ucwords(str_replace('_',' ',$booking->visitor_type)) }} @if($booking->stay_id)&middot; Stay #{{ $booking->stay_id }}@endif</dd><dt>Time</dt><dd>{{ \Carbon\CarbonImmutable::parse($booking->starts_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M Y H:i') }} &ndash; {{ \Carbon\CarbonImmutable::parse($booking->ends_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M Y H:i') }} ({{ $booking->snapshot['timezone'] }})</dd><dt>Participants / crew</dt><dd>{{ $booking->people }} / {{ $booking->crew }}</dd><dt>Equipment</dt><dd>@forelse($booking->equipment as $e){{ $e['name'] }} &times; {{ $e['quantity'] }}@if(!$loop->last), @endif @empty None @endforelse</dd><dt>Notes</dt><dd>{{ $booking->notes ?: '—' }}</dd><dt>Original quoted total</dt><dd><strong>{{ $booking->snapshot['currency']['code'] }} {{ $booking->total }}</strong></dd><dt>Deposit within total</dt><dd>{{ $booking->snapshot['deposit'] }} (within quoted total)</dd></dl>
        <p>Entry requires a valid permit after any required approval and payment or exemption clearance. Original prices and venue rules are retained below.</p>
    @endcomponent
    @include('hms::photography.actions')
    @include('hms::photography.completion_actions')
    @component('components.widget',['title'=>'Original quote and venue rules'])
        <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Venue / rate</th><th>Base</th><th>Extras</th><th>Guest waiver</th><th>Service</th><th>Tax</th><th>Total</th></tr></thead><tbody>@foreach($booking->snapshot['lines'] as $line)<tr><td>{{ $line['venue']['name'] }}<br>{{ $line['rate']['name'] }} ({{ $line['rate']['config']['mode'] }})</td>@foreach(['base','extras','waiver','service','tax','total'] as $field)<td>{{ $line[$field] }}</td>@endforeach</tr>@endforeach</tbody></table></div>
        @foreach($booking->snapshot['lines'] as $line)<h3 class="tw-font-bold">{{ $line['venue']['name'] }}</h3><p>{{ $line['venue']['config']['rules'] }}</p>@if($line['exemption'])<p>Guest exemption: {{ $line['exemption']['name'] }} &middot; {{ $line['exemption']['config']['waiver_percent'] }}% &middot; {{ $line['exemption']['config']['eligibility'] }} @if($line['exemption']['config']['approval_required']) &middot; Approval required @endif</p>@endif<p class="text-muted">Grace: {{ $line['rate']['config']['grace_minutes'] }} minutes; overtime hourly rate: {{ $line['rate']['config']['overtime_hour_price'] }}.</p>@endforeach
    @endcomponent
    @component('components.widget',['title'=>'Booking history'])<ul>@foreach($history as $event)<li>{{ $event->created_at }} &middot; {{ ucwords(str_replace('_',' ',$event->action)) }} &middot; Staff #{{ $event->actor_id }}</li>@endforeach</ul>@endcomponent
</section>
@endsection
