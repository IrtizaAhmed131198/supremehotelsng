@extends('layouts.app')
@section('title', __('hms::lang.hk_history'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_history'): {{ $room->room_number }}</h1></section>
<section class="content">
    @component('components.widget')
    <div class="box-tools tw-flex tw-justify-end tw-gap-2.5 tw-mb-4">
        <a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.board') }}"><i class="fa fa-arrow-left" aria-hidden="true"></i> @lang('hms::lang.hk_board')</a>
    </div>
    <div class="table-responsive"><table class="table table-bordered table-striped">
        <thead><tr><th>@lang('hms::lang.hk_updated')</th><th>@lang('hms::lang.hk_actor')</th><th>@lang('hms::lang.hk_action')</th><th>@lang('hms::lang.hk_readiness')</th><th>@lang('hms::lang.hk_dnd')</th><th>@lang('hms::lang.hk_reason')</th></tr></thead>
        <tbody>@forelse($history as $entry)<tr><td>{{ $entry->created_at }}</td><td>#{{ $entry->actor_id }}</td><td>@lang('hms::lang.hk_action_'.$entry->action)</td><td>@lang('hms::lang.hk_'.$entry->from_status) → @lang('hms::lang.hk_'.$entry->to_status)</td><td>{{ (int)$entry->from_dnd }} → {{ (int)$entry->to_dnd }}</td><td style="white-space:pre-wrap">{{ $entry->reason }}</td></tr>@empty<tr><td colspan="6">@lang('hms::lang.hk_no_history')</td></tr>@endforelse</tbody>
    </table>{{ $history->links() }}</div>
    @endcomponent
</section>
@endsection
