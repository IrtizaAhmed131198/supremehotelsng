@extends('layouts.app')
@section('title', __('hms::lang.hk_task_create'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_task_create')</h1></section>
<section class="content">
    @if($errors->any())<div class="alert alert-danger"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @component('components.widget')
    <form method="post" action="{{ route('hms.housekeeping.tasks.store') }}">
        @csrf
        <input type="hidden" name="creation_key" value="{{ old('creation_key', $creationKey) }}">
        <div class="row">
            <div class="col-sm-6 form-group"><label for="rooms">@lang('hms::lang.rooms') <span class="text-danger">*</span></label><select id="rooms" class="form-control select2" name="rooms[]" multiple required>@foreach($rooms as $room)<option value="{{ $room->id }}" @selected(in_array($room->id, old('rooms', [])))>{{ $room->room_number }} · {{ $room->roomType->type }} · {{ optional($room->roomType->floor)->name }}</option>@endforeach</select><p class="help-block">@lang('hms::lang.hk_task_multi_help')</p></div>
            <div class="col-sm-6 form-group"><label for="type">@lang('hms::lang.hk_task_type') <span class="text-danger">*</span></label><select id="type" name="type" class="form-control" required>@foreach($options['task_types'] as $value)<option value="{{ $value }}" @selected(old('type') === $value)>@lang('hms::lang.hk_task_type_'.$value)</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="priority">@lang('hms::lang.hk_task_priority') <span class="text-danger">*</span></label><select id="priority" name="priority" class="form-control" required>@foreach($options['priorities'] as $value)<option value="{{ $value }}" @selected(old('priority', 'normal') === $value)>@lang('hms::lang.hk_task_priority_'.$value)</option>@endforeach</select></div>
            <div class="col-sm-6 form-group"><label for="due_at">@lang('hms::lang.hk_task_due') <span class="text-danger">*</span></label><input id="due_at" type="datetime-local" class="form-control" name="due_at" value="{{ old('due_at', $options['default_due_minutes'] !== null ? now()->addMinutes($options['default_due_minutes'])->format('Y-m-d\TH:i') : '') }}" required></div>
            <div class="col-sm-6 form-group"><label for="expected_minutes">@lang('hms::lang.hk_task_duration')</label><input id="expected_minutes" type="number" min="1" max="1440" class="form-control" name="expected_minutes" value="{{ old('expected_minutes', $options['expected_minutes']) }}"></div>
            @can('hms.housekeeping_tasks_assign')<div class="col-sm-6 form-group"><label for="assignee_id">@lang('hms::lang.hk_task_assignee')</label><select id="assignee_id" name="assignee_id" class="form-control"><option value="">@lang('hms::lang.hk_task_unassigned')</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(old('assignee_id') == $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>@endcan
            <div class="col-xs-12 form-group"><label for="instructions">@lang('hms::lang.hk_task_instructions')</label><textarea id="instructions" class="form-control" name="instructions" rows="4" maxlength="5000">{{ old('instructions') }}</textarea></div>
        </div>
        <div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5">
            <a class="tw-dw-btn tw-dw-btn-ghost tw-rounded-full" href="{{ route('hms.housekeeping.tasks.index') }}">@lang('messages.cancel')</a>
            <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-save" aria-hidden="true"></i> @lang('hms::lang.hk_task_create')</button>
        </div>
    </form>
    @endcomponent
</section>
@endsection
