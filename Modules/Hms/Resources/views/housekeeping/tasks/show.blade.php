@extends('layouts.app')
@section('title', $task->reference)
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $task->reference }} · {{ $task->room->room_number }}</h1></section>
<section class="content">
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="tw-flex tw-justify-end tw-mb-4"><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route(auth()->user()->can('hms.housekeeping_tasks_all') ? 'hms.housekeeping.tasks.index' : 'hms.housekeeping.tasks.mine') }}"><i class="fa fa-arrow-left" aria-hidden="true"></i> @lang('hms::lang.hk_tasks')</a></div>
    <div class="row"><div class="col-sm-6">
        @component('components.widget', ['title' => __('hms::lang.hk_task_details')])
            <p><span class="label label-info">@lang('hms::lang.hk_task_status_'.$task->status)</span> <span class="label label-warning">@lang('hms::lang.hk_task_priority_'.$task->priority)</span></p>
            <p>{{ $task->room->room_number }} · {{ $task->room->roomType->type }} · {{ optional($task->room->roomType->floor)->name }}</p>
            <p>@lang('hms::lang.hk_task_type'): @lang('hms::lang.hk_task_type_'.$task->type)</p>
            <p>@lang('hms::lang.hk_task_assignee'): {{ optional($task->assignee)->first_name }} {{ optional($task->assignee)->last_name }} @if(!$task->assignee_id)@lang('hms::lang.hk_task_unassigned')@endif</p>
            <p>@lang('hms::lang.hk_task_due'): {{ $task->due_at->format('d-m-Y H:i') }}</p>
            <p>@lang('hms::lang.hk_task_duration'): {{ $task->expected_minutes ?? '—' }}</p>
            <p>@lang('hms::lang.hk_task_started'): {{ optional($task->started_at)->format('d-m-Y H:i') ?? '—' }}</p>
            <p>@lang('hms::lang.hk_task_completed'): {{ optional($task->completed_at)->format('d-m-Y H:i') ?? '—' }}</p>
            <strong>@lang('hms::lang.hk_task_instructions')</strong><p class="tw-whitespace-pre-wrap">{{ $task->instructions }}</p>
            @if($task->completion_notes)<strong>@lang('hms::lang.hk_task_notes')</strong><p class="tw-whitespace-pre-wrap">{{ $task->completion_notes }}</p>@endif
            @if($task->status === 'completed' && !$task->inspection_decision)<div class="alert alert-info">@lang('hms::lang.hk_task_inspection_pending')</div>@endif
            @can('hms.housekeeping_inspect')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.inspections.show', $task->id) }}">@lang('hms::lang.hk_inspect')</a>@endcan
            @include('hms::housekeeping.tasks.actions')
            @include('hms::housekeeping.tickets.shortcuts', ['ticketRoomId' => $task->hms_room_id, 'ticketTaskId' => $task->id])
        @endcomponent
    </div><div class="col-sm-6">
        @if(auth()->user()->can('hms.housekeeping_tasks_all') && auth()->user()->can('hms.housekeeping_tasks_create') && in_array($task->status, ['new', 'assigned', 'accepted']))
        @component('components.widget', ['title' => __('hms::lang.hk_task_edit')])
            <form method="post" action="{{ route('hms.housekeeping.tasks.edit', $task->id) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $task->version }}">
                <div class="form-group"><label for="edit-priority">@lang('hms::lang.hk_task_priority')</label><select id="edit-priority" class="form-control" name="priority" required>@foreach(\Modules\Hms\Services\HousekeepingTaskService::PRIORITIES as $value)<option value="{{ $value }}" @selected(old('priority', $task->priority) === $value)>@lang('hms::lang.hk_task_priority_'.$value)</option>@endforeach</select></div>
                <div class="form-group"><label for="edit-due">@lang('hms::lang.hk_task_due')</label><input id="edit-due" type="datetime-local" name="due_at" class="form-control" value="{{ old('due_at', $task->due_at->format('Y-m-d\TH:i')) }}" required></div>
                <div class="form-group"><label for="edit-duration">@lang('hms::lang.hk_task_duration')</label><input id="edit-duration" type="number" min="1" max="1440" name="expected_minutes" class="form-control" value="{{ old('expected_minutes', $task->expected_minutes) }}"></div>
                <div class="form-group"><label for="edit-instructions">@lang('hms::lang.hk_task_instructions')</label><textarea id="edit-instructions" name="instructions" class="form-control" maxlength="5000">{{ old('instructions', $task->instructions) }}</textarea></div>
                <div class="form-group"><label for="edit-notes">@lang('hms::lang.hk_reason')</label><textarea id="edit-notes" name="notes" class="form-control" maxlength="2000" required></textarea></div>
                <button class="tw-dw-btn tw-w-full tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-save" aria-hidden="true"></i> @lang('hms::lang.hk_save')</button>
            </form>
        @endcomponent
        @endif
        @if(auth()->user()->can('hms.housekeeping_tasks_all') && auth()->user()->can('hms.housekeeping_tasks_assign') && in_array($task->status, \Modules\Hms\Services\HousekeepingTaskService::OPEN))
        @component('components.widget', ['title' => __('hms::lang.hk_task_assign')])
            <p class="help-block">@lang('hms::lang.hk_task_reassign_help')</p>
            <form method="post" action="{{ route('hms.housekeeping.tasks.assign') }}">
                @csrf
                <input type="hidden" name="selected[]" value="{{ $task->id }}"><input type="hidden" name="versions[{{ $task->id }}]" value="{{ $task->version }}">
                <div class="form-group"><label for="assignee_id">@lang('hms::lang.hk_task_assignee')</label><select id="assignee_id" name="assignee_id" class="form-control" required><option value="">@lang('hms::lang.hk_choose')</option>
                    @foreach($staff as $person)
                        @if($person->id != $task->assignee_id)
                            <option value="{{ $person->id }}">{{ $person->first_name }} {{ $person->last_name }}</option>
                        @endif
                    @endforeach
                </select></div>
                <div class="form-group"><label for="assign-notes">@lang('hms::lang.hk_reason')</label><textarea id="assign-notes" name="notes" class="form-control" maxlength="2000" required></textarea></div>
                <button class="tw-dw-btn tw-w-full tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_task_assign')</button>
            </form>
            <form method="post" action="{{ route('hms.housekeeping.tasks.update', $task->id) }}" class="tw-mt-4 tw-pt-4 tw-border-t tw-border-gray-200">
                @csrf
                <input type="hidden" name="version" value="{{ $task->version }}"><input type="hidden" name="action" value="cancel">
                <div class="form-group"><label for="cancel-notes">@lang('hms::lang.hk_reason')</label><textarea id="cancel-notes" name="notes" class="form-control" maxlength="2000" required></textarea></div>
                <button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-error tw-rounded-full">@lang('hms::lang.hk_task_action_cancel')</button>
            </form>
        @endcomponent
        @endif
    </div></div>
    @component('components.widget', ['title' => __('hms::lang.hk_history')])
    <div class="table-responsive"><table class="table table-bordered table-striped">
        <thead><tr><th>@lang('hms::lang.hk_updated')</th><th>@lang('hms::lang.hk_actor')</th><th>@lang('hms::lang.hk_action')</th><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.hk_task_status')</th><th>@lang('hms::lang.hk_task_notes')</th></tr></thead>
        <tbody>@foreach($history as $entry)
            @php($before = json_decode($entry->before ?? '{}', true))
            @php($after = json_decode($entry->after, true))
            <tr><td>{{ $entry->created_at }}</td><td>#{{ $entry->actor_id }}</td><td>@lang('hms::lang.hk_task_action_'.$entry->action)</td><td>{{ $before['assignee_id'] ?? '—' }} → {{ $after['assignee_id'] ?? '—' }}</td><td>{{ isset($before['status']) ? __('hms::lang.hk_task_status_'.$before['status']) : '—' }} → @lang('hms::lang.hk_task_status_'.$after['status'])</td><td class="tw-whitespace-pre-wrap">{{ $entry->notes }}</td></tr>
        @endforeach</tbody>
    </table></div>{{ $history->links() }}
    @endcomponent
</section>
@endsection
