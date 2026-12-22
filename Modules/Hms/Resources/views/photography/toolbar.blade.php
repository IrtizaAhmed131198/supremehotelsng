<link rel="stylesheet" href="{{ asset('css/hms-photography.css') }}">
<div class="photo-toolbar">
    <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.index') }}">Dashboard &amp; Bookings</a>
    <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.calendar') }}">Venue Calendar</a>
    @can('hms.photography_book')<a class="tw-dw-btn tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.create') }}"><i class="fa fa-plus" aria-hidden="true"></i> New Booking</a>@endcan
    @can('hms.photography_settings')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.settings') }}">Photography Settings</a>@endcan
</div>
@if($errors->any())<div class="alert alert-danger" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
