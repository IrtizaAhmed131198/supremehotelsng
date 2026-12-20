@extends('layouts.app')
@section('title',__('hms::lang.ho_room_qr').' '.$room->room_number)
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $room->room_number }} · {{ $room->roomType->type }}</h1></section>
<section class="content">
@component('components.widget')
<p>@lang('hms::lang.hk_readiness'): <strong>@lang('hms::lang.hk_'.(optional($room->housekeepingState)->status??'unverified'))</strong></p>
@if(optional($room->housekeepingState)->dnd)<p class="label label-warning">@lang('hms::lang.hk_dnd')</p>@endif
@if($blocked)<p class="label label-danger">@lang('hms::lang.hk_blocked')</p>@endif
@include('hms::housekeeping.tickets.shortcuts',['ticketRoomId'=>$room->id])
@endcomponent
@foreach($ownTasks as $task)
@component('components.widget',['title'=>$task->reference])
<p>@lang('hms::lang.hk_task_priority_'.$task->priority) · {{ $task->due_at }}</p><p class="tw-whitespace-pre-wrap">{{ $task->instructions }}</p>
@include('hms::housekeeping.tasks.actions')
@endcomponent
@endforeach
<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tasks.mine') }}">@lang('hms::lang.hk_my_tasks')</a>
</section>
@endsection
