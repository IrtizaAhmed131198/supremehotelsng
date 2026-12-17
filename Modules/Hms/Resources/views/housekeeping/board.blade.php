@extends('layouts.app')
@section('title', __('hms::lang.hk_board'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_board')</h1></section>
<section class="content">
    <div class="alert alert-info">@lang('hms::lang.hk_rollout')</div>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @component('components.widget', ['title' => __('hms::lang.hk_filter'), 'icon' => '<i class="fa fa-filter" aria-hidden="true"></i>'])
    <form method="get">
        <div class="row">
            <div class="col-sm-2"><label for="hk-room">@lang('hms::lang.rooms')</label><input id="hk-room" class="form-control" name="room" value="{{ request('room') }}"></div>
            <div class="col-sm-2"><label for="hk-building">@lang('hms::lang.buildings')</label><select id="hk-building" name="building" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($buildings as $building)<option value="{{ $building->id }}" @selected(request('building') == $building->id)>{{ $building->name }}</option>@endforeach</select></div>
            <div class="col-sm-2"><label for="hk-floor">@lang('hms::lang.floors')</label><select id="hk-floor" name="floor" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($floors as $floor)<option value="{{ $floor->id }}" @selected(request('floor') == $floor->id)>{{ $floor->name }}</option>@endforeach</select></div>
            <div class="col-sm-2"><label for="hk-status">@lang('hms::lang.hk_readiness')</label><select id="hk-status" name="status" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingService::STATUSES as $state)<option value="{{ $state }}" @selected(request('status') === $state)>@lang('hms::lang.hk_'.$state)</option>@endforeach</select></div>
            <div class="col-sm-2"><label for="hk-occupancy">@lang('hms::lang.hk_occupancy')</label><select id="hk-occupancy" name="occupancy" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(['occupied', 'vacant'] as $state)<option value="{{ $state }}" @selected(request('occupancy') === $state)>@lang('hms::lang.hk_'.$state)</option>@endforeach</select></div>
            <div class="col-xs-12 tw-mt-4 tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5">
                <a class="tw-dw-btn tw-dw-btn-ghost tw-rounded-full" href="{{ route('hms.housekeeping.board') }}"><i class="fa fa-undo" aria-hidden="true"></i> @lang('hms::lang.hk_reset')</a>
                <button type="submit" class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-filter" aria-hidden="true"></i> @lang('hms::lang.hk_filter')</button>
            </div>
        </div>
    </form>
    @endcomponent
    <div class="row">
    @forelse($rooms as $room)
        @php($state = $room->housekeepingState)
        @php($taskLocksState = in_array(optional($state)->status, ['cleaning', 'awaiting_inspection']) || ($room->relationLoaded('latestHousekeepingTask') && $room->latestHousekeepingTask && in_array($room->latestHousekeepingTask->status, \Modules\Hms\Services\HousekeepingTaskService::OPEN)))
        <div class="col-xs-12 col-sm-6 col-lg-4">
        @component('components.widget', ['title' => $room->room_number.' — '.$room->roomType->type, 'icon' => '<i class="fas fa-door-open" aria-hidden="true"></i>'])
            <p class="tw-text-gray-500 tw-mb-4">{{ optional($room->roomType->floor)->name }}</p>
            <p><strong>@lang('hms::lang.hk_occupancy'):</strong> <span class="label {{ $room->occupied ? 'label-danger' : 'label-default' }}">@lang('hms::lang.hk_'.($room->occupied ? 'occupied' : 'vacant'))</span> @if($room->reserved)<span class="label label-warning">@lang('hms::lang.hk_reserved')</span>@endif</p>
            <p><strong>@lang('hms::lang.hk_readiness'):</strong> <span class="label {{ optional($state)->status === 'ready' ? 'label-success' : 'label-warning' }}">@lang('hms::lang.hk_'.(optional($state)->status ?? 'unverified'))</span></p>
            @if(optional($state)->dnd)<p><span class="label label-warning">@lang('hms::lang.hk_dnd')</span></p>@endif
            @if($room->blocked)<p><span class="label label-danger">@lang('hms::lang.hk_blocked')</span></p>@endif
            <p>@lang('hms::lang.hk_updated'): {{ optional($state)->updated_at ?? '—' }}</p>
            @include('hms::housekeeping.tickets.shortcuts', ['ticketRoomId' => $room->id])
            @if(optional($state)->status === 'awaiting_inspection')
                @can('hms.housekeeping_inspect')<p><a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.inspections.index') }}">@lang('hms::lang.hk_inspections')</a></p>@endcan
            @endif
            @if($room->relationLoaded('latestHousekeepingTask') && $room->latestHousekeepingTask)
                @php($latestTask = $room->latestHousekeepingTask)
                <p><strong>@lang('hms::lang.hk_tasks'):</strong> {{ $latestTask->reference }} · @lang('hms::lang.hk_task_status_'.$latestTask->status)</p>
                <p>@lang('hms::lang.hk_task_assignee'): {{ optional($latestTask->assignee)->first_name }} {{ optional($latestTask->assignee)->last_name }} · @lang('hms::lang.hk_task_priority_'.$latestTask->priority)</p>
                @if(auth()->user()->can('hms.housekeeping_tasks_all') || (auth()->user()->can('hms.housekeeping_tasks_own') && (int)$latestTask->assignee_id === (int)auth()->id()))
                <p><a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tasks.show', $latestTask->id) }}">@lang('hms::lang.hk_task_details')</a></p>
                @endif
            @endif
            <a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.history', $room->id) }}"><i class="fa fa-history" aria-hidden="true"></i> @lang('hms::lang.hk_history')</a>
            @if(auth()->user()->can('hms.housekeeping_update') || auth()->user()->can('hms.housekeeping_release'))
            <form method="post" action="{{ route('hms.housekeeping.update', $room->id) }}" class="tw-mt-4 tw-pt-4 tw-border-t tw-border-gray-200">
                @csrf
                <input type="hidden" name="version" value="{{ optional($state)->version ?? 0 }}">
                <div class="form-group">
                <label for="action-{{ $room->id }}">@lang('hms::lang.hk_action') <span class="text-danger">*</span></label>
                <select id="action-{{ $room->id }}" class="form-control" name="action" required>
                    <option value="">@lang('hms::lang.hk_choose')</option>
                    @can('hms.housekeeping_update')
                    @if(!$taskLocksState)<option value="dirty">@lang('hms::lang.hk_mark_dirty')</option>@endif
                    <option value="{{ optional($state)->dnd ? 'dnd_off' : 'dnd_on' }}">@lang('hms::lang.hk_'.(optional($state)->dnd ? 'dnd_off' : 'dnd_on'))</option>
                    @endcan
                    @can('hms.housekeeping_release')
                    @if(!$taskLocksState && !$room->occupied && !$room->blocked && !optional($state)->dnd && in_array(optional($state)->status ?? 'unverified', ['unverified','dirty']))
                    <option value="release">@lang('hms::lang.hk_release')</option>
                    @endif
                    @endcan
                </select>
                </div>
                <div class="form-group">
                <label for="reason-{{ $room->id }}">@lang('hms::lang.hk_reason') <span class="text-danger">*</span></label>
                <textarea id="reason-{{ $room->id }}" class="form-control" name="reason" rows="3" maxlength="1000" required></textarea>
                </div>
                <button type="submit" class="tw-dw-btn tw-w-full tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-save" aria-hidden="true"></i> @lang('hms::lang.hk_save')</button>
            </form>
            @endif
        @endcomponent
        </div>
    @empty
        <div class="col-xs-12"><div class="alert alert-info">@lang('hms::lang.hk_empty')</div></div>
    @endforelse
    </div>
    {{ $rooms->links() }}
</section>
@endsection
