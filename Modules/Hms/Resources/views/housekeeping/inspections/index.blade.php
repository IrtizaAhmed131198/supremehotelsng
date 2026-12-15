@extends('layouts.app')
@section('title', __('hms::lang.hk_inspections'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_inspections')</h1></section>
<section class="content">
@component('components.widget')
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.rooms')</th><th>@lang('hms::lang.hk_task_reference')</th><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.hk_task_priority')</th><th>@lang('hms::lang.hk_task_completed')</th><th>@lang('hms::lang.hk_waiting')</th><th>@lang('hms::lang.hk_action')</th></tr></thead><tbody>
@forelse($tasks as $task)
<tr><td>{{ $task->room->room_number }}</td><td>{{ $task->reference }}</td><td>{{ optional($task->assignee)->first_name }} {{ optional($task->assignee)->last_name }}</td><td>@lang('hms::lang.hk_task_priority_'.$task->priority)</td><td>{{ $task->completed_at }}</td><td>{{ optional($task->completed_at)->diffForHumans() }}</td><td><a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.inspections.show', $task->id) }}">@lang('hms::lang.hk_inspect')</a></td></tr>
@empty
<tr><td colspan="7">@lang('hms::lang.hk_task_empty')</td></tr>
@endforelse
</tbody></table></div>{{ $tasks->links() }}
@endcomponent
</section>
@endsection
