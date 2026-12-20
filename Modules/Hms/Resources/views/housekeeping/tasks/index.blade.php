@extends('layouts.app')
@section('title', __('hms::lang.'.($mine ? 'hk_my_tasks' : 'hk_tasks')))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.'.($mine ? 'hk_my_tasks' : 'hk_tasks'))</h1></section>
<section class="content">
    @if($mine)<div class="alert alert-info">@lang('hms::lang.ho_mobile_help')</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @component('components.widget', ['title' => __('hms::lang.hk_filter'), 'icon' => '<i class="fa fa-filter" aria-hidden="true"></i>'])
    <form method="get">
        <div class="row">
            <div class="col-sm-3 form-group"><label for="status">@lang('hms::lang.hk_task_status')</label><select id="status" name="status" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingTaskService::STATUSES as $value)<option value="{{ $value }}" @selected(request('status') === $value)>@lang('hms::lang.hk_task_status_'.$value)</option>@endforeach</select></div>
            <div class="col-sm-3 form-group"><label for="type">@lang('hms::lang.hk_task_type')</label><select id="type" name="type" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingTaskService::TYPES as $value)<option value="{{ $value }}" @selected(request('type') === $value)>@lang('hms::lang.hk_task_type_'.$value)</option>@endforeach</select></div>
            <div class="col-sm-3 form-group"><label for="priority">@lang('hms::lang.hk_task_priority')</label><select id="priority" name="priority" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingTaskService::PRIORITIES as $value)<option value="{{ $value }}" @selected(request('priority') === $value)>@lang('hms::lang.hk_task_priority_'.$value)</option>@endforeach</select></div>
            <div class="col-sm-3 form-group"><label for="date">@lang('hms::lang.hk_task_due')</label><input id="date" name="date" type="date" class="form-control" value="{{ request('date') }}"></div>
            <div class="col-sm-3 form-group"><label for="room">@lang('hms::lang.rooms')</label><input id="room" name="room" class="form-control" value="{{ request('room') }}"></div>
            <div class="col-sm-3 form-group"><label for="floor">@lang('hms::lang.floors')</label><select id="floor" name="floor" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($floors as $floor)<option value="{{ $floor->id }}" @selected(request('floor') == $floor->id)>{{ $floor->name }}</option>@endforeach</select></div>
            @if(!$mine && auth()->user()->can('hms.housekeeping_tasks_all'))
            <div class="col-sm-3 form-group"><label for="staff">@lang('hms::lang.hk_task_assignee')</label><select id="staff" name="staff" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(request('staff') == $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>
            @endif
            <div class="col-sm-3 form-group"><label class="tw-mt-6"><input type="checkbox" name="overdue" value="1" @checked(request('overdue'))> @lang('hms::lang.hk_task_overdue')</label></div>
        </div>
        <div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5">
            <a class="tw-dw-btn tw-dw-btn-ghost tw-rounded-full" href="{{ route($mine ? 'hms.housekeeping.tasks.mine' : 'hms.housekeeping.tasks.index') }}">@lang('hms::lang.hk_reset')</a>
            <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-filter" aria-hidden="true"></i> @lang('hms::lang.hk_filter')</button>
        </div>
    </form>
    @endcomponent
    @if(!$mine && auth()->user()->can('hms.housekeeping_tasks_all') && auth()->user()->can('hms.housekeeping_tasks_create'))
    <div class="tw-flex tw-justify-end tw-mb-4"><a href="{{ route('hms.housekeeping.tasks.create') }}" class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-plus" aria-hidden="true"></i> @lang('hms::lang.hk_task_create')</a></div>
    @endif
    @if($mine)
    <div class="row">
        @forelse($tasks as $task)
        <div class="col-xs-12 col-sm-6 col-lg-4">
            @component('components.widget', ['title' => $task->reference.' · '.$task->room->room_number])
                <p><span class="label label-info">@lang('hms::lang.hk_task_status_'.$task->status)</span> <span class="label {{ in_array($task->priority, ['high','urgent']) ? 'label-danger' : 'label-default' }}">@lang('hms::lang.hk_task_priority_'.$task->priority)</span></p>
                <p>@lang('hms::lang.hk_task_type_'.$task->type) · {{ optional($task->room->roomType->floor)->name }}</p>
                <p>@lang('hms::lang.hk_task_due'): {{ $task->due_at->format('d-m-Y H:i') }}</p>
                @if($task->due_at->isPast() && in_array($task->status, \Modules\Hms\Services\HousekeepingTaskService::OPEN))<p class="text-danger">@lang('hms::lang.hk_task_overdue')</p>@endif
                <p class="tw-whitespace-pre-wrap">{{ $task->instructions }}</p>
                <a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tasks.show', $task->id) }}">@lang('hms::lang.hk_task_details')</a>
                @include('hms::housekeeping.tasks.actions')
            @endcomponent
        </div>
        @empty
        <div class="col-xs-12"><div class="alert alert-info">@lang('hms::lang.hk_task_empty')</div></div>
        @endforelse
    </div>
    @else
    @component('components.widget')
    <form method="post" action="{{ route('hms.housekeeping.tasks.assign') }}">
        @csrf
        <div class="table-responsive"><table class="table table-bordered table-striped">
            <thead><tr><th>@lang('hms::lang.hk_task_select')</th><th>@lang('hms::lang.hk_task_reference')</th><th>@lang('hms::lang.rooms')</th><th>@lang('hms::lang.hk_task_type')</th><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.hk_task_priority')</th><th>@lang('hms::lang.hk_task_due')</th><th>@lang('hms::lang.hk_task_started')</th><th>@lang('hms::lang.hk_task_completed')</th><th>@lang('hms::lang.hk_task_status')</th></tr></thead>
            <tbody>@forelse($tasks as $task)<tr>
                <td>@if(auth()->user()->can('hms.housekeeping_tasks_assign') && in_array($task->status, \Modules\Hms\Services\HousekeepingTaskService::OPEN))<input type="checkbox" name="selected[]" value="{{ $task->id }}" aria-label="{{ __('hms::lang.hk_task_select').' '.$task->reference }}"><input type="hidden" name="versions[{{ $task->id }}]" value="{{ $task->version }}">@endif</td>
                <td><a href="{{ route('hms.housekeeping.tasks.show', $task->id) }}">{{ $task->reference }}</a></td><td>{{ $task->room->room_number }}</td><td>@lang('hms::lang.hk_task_type_'.$task->type)</td><td>{{ optional($task->assignee)->first_name }} {{ optional($task->assignee)->last_name }} @if(!$task->assignee_id)@lang('hms::lang.hk_task_unassigned')@endif</td><td>@lang('hms::lang.hk_task_priority_'.$task->priority)</td><td>{{ $task->due_at->format('d-m-Y H:i') }} @if($task->due_at->isPast() && in_array($task->status, \Modules\Hms\Services\HousekeepingTaskService::OPEN))<span class="label label-danger">@lang('hms::lang.hk_task_overdue')</span>@endif</td><td>{{ optional($task->started_at)->format('d-m-Y H:i') ?? '—' }}</td><td>{{ optional($task->completed_at)->format('d-m-Y H:i') ?? '—' }}</td><td><span class="label {{ $task->status === 'completed' ? 'label-success' : 'label-info' }}">@lang('hms::lang.hk_task_status_'.$task->status)</span></td>
            </tr>@empty<tr><td colspan="10">@lang('hms::lang.hk_task_empty')</td></tr>@endforelse</tbody>
        </table></div>
        @if(auth()->user()->can('hms.housekeeping_tasks_assign') && auth()->user()->can('hms.housekeeping_tasks_all'))
            <div class="row tw-mt-4">
                <div class="col-sm-4 form-group"><label for="bulk-assignee">@lang('hms::lang.hk_task_assignee')</label><select id="bulk-assignee" class="form-control" name="assignee_id" required><option value="">@lang('hms::lang.hk_choose')</option>@foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>
                <div class="col-sm-8 form-group"><label for="bulk-notes">@lang('hms::lang.hk_reason')</label><input id="bulk-notes" class="form-control" name="notes" maxlength="2000" required></div>
            </div>
            <div class="tw-flex tw-justify-end"><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-user-plus" aria-hidden="true"></i> @lang('hms::lang.hk_task_bulk_assign')</button></div>
        @endif
    </form>
    @endcomponent
    @endif
    {{ $tasks->links() }}
</section>
@endsection
