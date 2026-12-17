@extends('layouts.app')
@section('title', __('hms::lang.hk_'.($kind === 'request' ? 'requests' : 'maintenance')))
@section('content')
@include('hms::layouts.nav')
@php($prefix = $kind === 'request' ? 'requests_' : 'maintenance_')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_'.($kind === 'request' ? 'requests' : 'maintenance'))</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@component('components.widget', ['title' => __('hms::lang.hk_filter')])
<form method="get"><div class="row">
<div class="col-sm-3 form-group"><label for="status">@lang('hms::lang.hk_task_status')</label><select id="status" name="status" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HmsServiceTicketService::STATUSES[$kind] as $value)<option value="{{ $value }}" @selected(request('status') === $value)>@lang('hms::lang.hk_ticket_status_'.$value)</option>@endforeach</select></div>
<div class="col-sm-3 form-group"><label for="room">@lang('hms::lang.rooms')</label><input id="room" name="room" class="form-control" value="{{ request('room') }}"></div>
<div class="col-sm-3 form-group"><label for="priority">@lang('hms::lang.hk_task_priority')</label><select id="priority" name="priority" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingTaskService::PRIORITIES as $value)<option value="{{ $value }}" @selected(request('priority') === $value)>@lang('hms::lang.hk_task_priority_'.$value)</option>@endforeach</select></div>
<div class="col-sm-3 form-group"><label for="date">@lang('hms::lang.hk_ticket_received')</label><input id="date" name="date" type="date" class="form-control" value="{{ request('date') }}"></div>
@if($staff->isNotEmpty())<div class="col-sm-4 form-group"><label for="assignee">@lang('hms::lang.hk_task_assignee')</label><select id="assignee" name="assignee" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(request('assignee') == $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>@endif
<div class="col-sm-4 form-group"><label for="booking_id">@lang('hms::lang.hk_ticket_booking')</label><input id="booking_id" name="booking_id" type="number" min="1" class="form-control" value="{{ request('booking_id') }}"></div>
<div class="col-sm-4 form-group"><label><input name="overdue" type="checkbox" value="1" @checked(request('overdue'))> @lang('hms::lang.hk_task_overdue')</label></div>
</div><div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5"><a href="{{ route('hms.housekeeping.tickets.index', ['kind' => $routeKind]) }}" class="tw-dw-btn tw-dw-btn-ghost tw-rounded-full">@lang('hms::lang.hk_reset')</a><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_filter')</button></div></form>
@endcomponent
@can('hms.'.$prefix.'create')<div class="tw-flex tw-justify-end tw-mb-4"><a class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full" href="{{ route('hms.housekeeping.tickets.create', ['kind' => $routeKind]) }}"><i class="fa fa-plus" aria-hidden="true"></i> @lang('hms::lang.hk_ticket_create_'.$kind)</a></div>@endcan
@component('components.widget')
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_task_reference')</th><th>@lang('hms::lang.rooms')</th><th>@lang('hms::lang.hk_ticket_category')</th><th>@lang('hms::lang.hk_task_priority')</th><th>@lang('hms::lang.hk_ticket_source')</th><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.hk_task_status')</th><th>@lang('hms::lang.hk_ticket_received')</th><th>@lang('hms::lang.hk_task_due')</th></tr></thead><tbody>
@forelse($tickets as $ticket)
<tr><td><a href="{{ route('hms.housekeeping.tickets.show', ['kind' => $routeKind, 'ticket' => $ticket->id]) }}">{{ $ticket->reference }}</a></td><td>{{ $ticket->room->room_number }}</td><td>{{ $ticket->category }}</td><td><span class="label {{ in_array($ticket->priority, ['high','urgent']) ? 'label-danger' : 'label-default' }}">@lang('hms::lang.hk_task_priority_'.$ticket->priority)</span></td><td>{{ $ticket->source_department }}</td><td>{{ optional($ticket->assignee)->first_name }} {{ optional($ticket->assignee)->last_name }}</td><td><span class="label {{ in_array($ticket->status, ['completed','closed']) ? 'label-success' : 'label-info' }}">@lang('hms::lang.hk_ticket_status_'.$ticket->status)</span></td><td>{{ $ticket->received_at }}</td><td>{{ $ticket->due_at ?? '—' }}</td></tr>
@empty
<tr><td colspan="9">@lang('hms::lang.hk_ticket_empty')</td></tr>
@endforelse
</tbody></table></div>{{ $tickets->links() }}
@endcomponent
</section>
@endsection
