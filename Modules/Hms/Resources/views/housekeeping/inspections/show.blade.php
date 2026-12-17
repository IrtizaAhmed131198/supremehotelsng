@extends('layouts.app')
@section('title', __('hms::lang.hk_inspect').' '.$task->reference)
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_inspect'): {{ $task->room->room_number }} · {{ $task->reference }}</h1></section>
<section class="content">
@include('hms::housekeeping.tickets.shortcuts', ['ticketRoomId' => $task->hms_room_id, 'ticketTaskId' => $task->id])
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="tw-flex tw-justify-end tw-mb-4"><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.inspections.index') }}">@lang('hms::lang.hk_inspections')</a></div>
@if($selfRestricted)<div class="alert alert-info">@lang('hms::lang.hk_self_inspection_denied')</div>@endif
@if(!$selfRestricted && $task->status === 'completed' && !$task->inspection_decision && optional($task->room->housekeepingState)->status === 'awaiting_inspection')
@component('components.widget', ['title' => $snapshot['name'].' · v'.$snapshot['revision']])
<p>@lang('hms::lang.hk_task_assignee'): {{ optional($task->assignee)->first_name }} {{ optional($task->assignee)->last_name }}</p>
<p class="tw-whitespace-pre-wrap">{{ $task->completion_notes }}</p>
<form method="post" action="{{ route('hms.housekeeping.inspections.store', $task->id) }}">
@csrf
<input type="hidden" name="version" value="{{ $task->version }}"><input type="hidden" name="room_version" value="{{ $task->room->housekeepingState->version }}"><input type="hidden" name="checklist_id" value="{{ $snapshot['id'] }}">
@foreach($snapshot['items'] as $index => $item)
<div class="form-group"><label for="result-{{ $index }}">{{ $item }}</label><select id="result-{{ $index }}" name="results[{{ $index }}]" class="form-control" required><option value="">@lang('hms::lang.hk_choose')</option>@foreach(['pass', 'fail', 'na'] as $value)<option value="{{ $value }}" @selected(old('results.'.$index) === $value)>@lang('hms::lang.hk_result_'.$value)</option>@endforeach</select></div>
@endforeach
<div class="form-group"><label for="comments">@lang('hms::lang.hk_inspection_comments') <span class="text-danger">*</span></label><textarea id="comments" name="comments" rows="3" maxlength="5000" class="form-control" required>{{ old('comments') }}</textarea></div>
<div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5">
<button name="decision" value="rejected" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-error tw-rounded-full">@lang('hms::lang.hk_reject')</button>
<button name="decision" value="approved" class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_approve')</button>
</div>
</form>
@endcomponent
@endif
@foreach($history as $inspection)
@php($checklist = json_decode($inspection->checklist, true))
@php($results = json_decode($inspection->results, true))
@component('components.widget', ['title' => __('hms::lang.hk_decision_'.$inspection->decision).' · '.$inspection->created_at])
<p>@lang('hms::lang.hk_inspector'): #{{ $inspection->inspector_id }} · {{ $checklist['name'] }} v{{ $checklist['revision'] }}</p>
<ul>@foreach($checklist['items'] as $index => $item)<li>{{ $item }}: @lang('hms::lang.hk_result_'.$results[$index])</li>@endforeach</ul>
<p class="tw-whitespace-pre-wrap">{{ $inspection->comments }}</p>
@endcomponent
@endforeach
</section>
@endsection
