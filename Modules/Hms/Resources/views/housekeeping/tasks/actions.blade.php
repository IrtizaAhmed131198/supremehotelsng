@php
    $nextAction = ['assigned' => 'accept', 'accepted' => 'start', 'in_progress' => 'complete'][$task->status] ?? null;
@endphp
@if($nextAction && (int)$task->assignee_id === (int)auth()->id() && auth()->user()->can('hms.housekeeping_tasks_own') && auth()->user()->can('hms.housekeeping_tasks_update_own'))
<form method="post" action="{{ route('hms.housekeeping.tasks.update', $task->id) }}" class="tw-mt-4">
    @csrf
    <input type="hidden" name="version" value="{{ $task->version }}">
    <input type="hidden" name="action" value="{{ $nextAction }}">
    <div class="form-group">
        <label for="task-notes-{{ $task->id }}">@lang('hms::lang.hk_task_notes') <span class="text-danger">*</span></label>
        <textarea id="task-notes-{{ $task->id }}" name="notes" class="form-control" rows="2" maxlength="2000" required></textarea>
    </div>
    <button type="submit" class="tw-dw-btn tw-w-full tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_task_action_'.$nextAction)</button>
</form>
@endif
