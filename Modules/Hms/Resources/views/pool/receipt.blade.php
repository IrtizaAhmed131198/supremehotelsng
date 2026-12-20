@extends('layouts.app')
@section('title', $payment->payment_ref_no)
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $operation->action==='refund' ? 'Refund receipt' : 'Payment receipt' }} · {{ $payment->payment_ref_no }}</h1>
@include('hms::pool.toolbar')
@component('components.widget')
<dl class="dl-horizontal"><dt>Reservation</dt><dd><a href="{{ route('hms.pool.show',$booking->id) }}">{{ $booking->reference }}</a></dd><dt>Guest</dt><dd>{{ $contact->name }}</dd><dt>Amount</dt><dd><strong>{{ $booking->snapshot['currency']['code'] }} {{ $result['amount'] }}</strong></dd><dt>Method</dt><dd>{{ $payment->method }}</dd><dt>Payment record</dt><dd>#{{ $payment->id }} · Transaction #{{ $payment->transaction_id }}</dd><dt>Time</dt><dd>{{ \Carbon\CarbonImmutable::parse($result['created_at'],'UTC')->tz($booking->snapshot['timezone'])->format('d M Y H:i') }}</dd><dt>Attendant / approver</dt><dd>#{{ $operation->actor_id }}</dd><dt>Reason</dt><dd>{{ $result['reason'] }}</dd>@if(isset($result['original_payment_id']))<dt>Original payment</dt><dd>#{{ $result['original_payment_id'] }}</dd>@endif</dl>
<button type="button" onclick="window.print()" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full print-hide">Print receipt</button>
@endcomponent</section>
@endsection
