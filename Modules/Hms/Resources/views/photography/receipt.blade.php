@extends('layouts.app')
@section('title',$sale->type==='sell_return' ? 'Photography Refund Receipt' : 'Photography Payment Receipt')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography {{ $sale->type==='sell_return' ? 'Refund' : 'Payment' }} Receipt</h1>@include('hms::photography.toolbar')
@component('components.widget',['title'=>$payment->payment_ref_no])
    <dl class="photo-summary"><dt>Booking</dt><dd>{{ $booking->reference }}</dd><dt>Customer</dt><dd>{{ $contact->name }}</dd><dt>Invoice</dt><dd>{{ $sale->invoice_no }}</dd><dt>Payment reference</dt><dd>{{ $payment->payment_ref_no }}</dd><dt>{{ $sale->type === 'sell_return' ? 'Amount refunded' : 'Amount collected' }}</dt><dd><strong>{{ $booking->snapshot['currency']['code'] }} {{ $payment->amount }}</strong></dd><dt>Method</dt><dd>{{ ucwords(str_replace('_',' ',$payment->method)) }}</dd><dt>Paid on</dt><dd>{{ $payment->paid_on }}</dd><dt>Notes</dt><dd>{{ $payment->note }}</dd></dl>
    <p>This receipt records payment. Entry requires a separately issued, currently valid permit.</p>
    <button type="button" class="tw-dw-btn tw-dw-btn-primary tw-rounded-full no-print photo-print">Print Receipt</button>
    <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full no-print" href="{{ route('hms.photography.show',$booking->id) }}">Back to Booking</a>
@endcomponent</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-photography-print.js') }}"></script>@endsection
