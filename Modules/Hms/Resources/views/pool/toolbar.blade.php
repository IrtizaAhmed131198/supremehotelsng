<link rel="stylesheet" href="{{ asset('css/hms-pool.css') }}">
<div class="tw-flex tw-flex-wrap tw-gap-2 tw-mb-4 print-hide">
    <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.index') }}">@lang('hms::lang.pool_dashboard')</a>
    <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.calendar') }}">@lang('hms::lang.pool_calendar')</a>
    @canany(['hms.pool_safety','hms.pool_incidents','hms.pool_release','hms.pool_closures','hms.pool_settings'])<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.safety') }}">Operations &amp; Safety</a>@endcanany
    @can('hms.pool_reports')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.reports') }}">Reports</a>@endcan
    @can('hms.pool_reception')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.reception') }}">Reception &amp; Check-in</a>@endcan
    @can('hms.pool_book')<a class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full" href="{{ route('hms.pool.create') }}">@lang('hms::lang.pool_new')</a>@endcan
    @can('hms.pool_settings')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.pool.settings') }}">@lang('hms::lang.pool_settings')</a>@endcan
</div>
@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
