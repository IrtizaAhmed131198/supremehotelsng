@extends('layouts.app')
@section('title', 'Guest account')
@section('content')
<section class="content-header"><h1>Guest account — {{ $booking->contact->name ?? 'Guest' }}</h1></section>
<section class="content">
    <div class="box box-solid"><div class="box-body">
        <p><strong>Booking:</strong> {{ $booking->ref_no }} &nbsp; <strong>Room:</strong> {{ $rooms }}
            &nbsp; <strong>Status:</strong> {{ $booking->check_out ? 'Checked out' : ($booking->check_in ? 'Checked in' : 'Not checked in') }}</p>
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        @include('hms::guest_folio.charges')
        @if(!$booking->check_out && $booking->check_in && $folio['due'] > 0 && $folio['credit'] == 0 && auth()->user()->can('hms.add_booking_payment'))
            <form action="{{ route('hms.guest-folio.pay', $booking->id) }}" method="post">
                @csrf
                <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="version" value="{{ $folio['version'] }}">
                <div class="row">
                    <div class="col-md-3 form-group"><label>Amount to pay</label>
                        <input class="form-control" name="amount" type="number" min="0.01" step="0.0001" max="{{ $folio['due'] }}" value="{{ $folio['due'] }}" required>
                    </div>
                    <div class="col-md-3 form-group"><label>Payment method</label>
                        <select class="form-control" name="method" required>@foreach($payment_types as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    </div>
                    <div class="col-md-3 form-group"><label>Payment account</label>
                        {!! Form::select('account_id', $accounts, null, ['class' => 'form-control', 'placeholder' => 'Select account']) !!}
                    </div>
                    <div class="col-md-3 form-group"><label>Note / reference</label><input name="note" class="form-control" maxlength="1000"></div>
                </div>
                <button class="btn btn-primary" type="submit">Save guest payment</button>
                <p class="help-block">Payment is allocated to existing outstanding charges. Partial payments are supported.</p>
            </form>
        @endif
        <a class="btn btn-default" href="{{ route('hms.bookings.index') }}">Bookings / checkout</a>
    </div></div>
</section>
@endsection
