@extends('layouts.app')
@section('title',__('hms::lang.ho_dashboard'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.ho_dashboard')</h1></section>
<section class="content">
@component('components.widget')
<form method="get"><div class="row">@foreach(['building'=>$buildings,'floor'=>$floors] as $field=>$choices)<div class="col-sm-5 form-group"><label for="{{ $field }}">@lang('hms::lang.hr_'.$field.'_id')</label><select id="{{ $field }}" name="{{ $field }}" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($choices as $choice)<option value="{{ $choice->id }}" @selected(request($field)==$choice->id)>{{ $choice->name }}</option>@endforeach</select></div>@endforeach<div class="col-sm-2"><br><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_filter')</button></div></div></form>
@endcomponent
<div class="row">
@foreach($counts as $state=>$count)<div class="col-xs-6 col-md-4">
@component('components.widget',['title'=>__('hms::lang.hk_'.$state)])
<a class="tw-text-3xl tw-font-bold" href="{{ route('hms.housekeeping.board',['status'=>$state]+request()->only('building','floor')) }}">{{ $count }}</a>
@endcomponent
</div>@endforeach
</div>
@component('components.widget')
<p>@lang('hms::lang.ho_total_rooms'): {{ $rooms->count() }} · @lang('hms::lang.hk_blocked'): {{ $blocked }}</p>
@if($overdue!==null)<p><a href="{{ route('hms.housekeeping.tasks.index',['overdue'=>1,'floor'=>request('floor')]) }}">@lang('hms::lang.hk_task_overdue'): {{ $overdue }}</a></p>@endif
@if($faults!==null)<p><a href="{{ route('hms.housekeeping.tickets.index',['kind'=>'maintenance']) }}">@lang('hms::lang.ho_open_faults'): {{ $faults }}</a></p>@endif
@endcomponent
@component('components.widget',['title'=>__('hms::lang.ho_priority_tasks')])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_task_reference')</th><th>@lang('hms::lang.rooms')</th><th>@lang('hms::lang.hk_task_priority')</th><th>@lang('hms::lang.hk_task_due')</th></tr></thead><tbody>@forelse($priorityTasks as $task)<tr><td><a href="{{ route('hms.housekeeping.tasks.show',$task->id) }}">{{ $task->reference }}</a></td><td>{{ $task->room->room_number }}</td><td>@lang('hms::lang.hk_task_priority_'.$task->priority)</td><td>{{ $task->due_at }}</td></tr>@empty<tr><td colspan="4">@lang('hms::lang.hk_task_empty')</td></tr>@endforelse</tbody></table></div>
@endcomponent
@component('components.widget',['title'=>__('hms::lang.ho_workload')])
<p class="help-block">@lang('hms::lang.ho_workload_help')</p><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.ho_pending')</th></tr></thead><tbody>@foreach($workload as $row)<tr><td>{{ $row->assignee_id??__('hms::lang.hk_task_unassigned') }}</td><td>{{ $row->pending_count }}</td></tr>@endforeach</tbody></table>
@endcomponent
</section>
@endsection
