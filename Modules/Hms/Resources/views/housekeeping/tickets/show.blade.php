@extends('layouts.app')
@section('title', $ticket->reference)
@section('content')
@include('hms::layouts.nav')
@php
    $prefix = $kind === 'request' ? 'requests_' : 'maintenance_';
    $manager = auth()->user()->can('hms.'.$prefix.'all');
    $actions = [];
    if ((int)$ticket->assignee_id === (int)auth()->id() && auth()->user()->can('hms.'.$prefix.'update')) {
        if ($ticket->status === 'assigned') $actions[] = 'start';
        if ($ticket->status === 'in_progress') $actions[] = $kind === 'request' ? 'complete' : 'resolve';
    }
    if ($manager && auth()->user()->can('hms.'.$prefix.'assign') && in_array($ticket->status, ['new','open','assigned','in_progress'])) {
        $actions[] = 'assign'; if ($kind === 'request') $actions[] = 'cancel';
    }
    if ($kind === 'maintenance' && $manager) {
        if (auth()->user()->can('hms.maintenance_close') && $ticket->status === 'resolved' && (!$ticket->unavailable_id || $ticket->block_released_at)) $actions[] = 'close';
        if (auth()->user()->can('hms.maintenance_block')) {
            if (!$ticket->unavailable_id && in_array($ticket->status, ['open','assigned','in_progress'])) $actions[] = 'block';
            if ($ticket->unavailable_id && !$ticket->block_released_at && $ticket->status === 'resolved') $actions[] = 'unblock';
        }
    }
@endphp
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $ticket->reference }} · {{ $ticket->room->room_number }}</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="tw-flex tw-justify-end tw-gap-2.5 tw-mb-4"><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tickets.index', ['kind' => $routeKind]) }}"><i class="fa fa-arrow-left" aria-hidden="true"></i> @lang('hms::lang.hk_'.($kind === 'request' ? 'requests' : 'maintenance'))</a>
@if($kind === 'request')
@can('hms.maintenance_create')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tickets.create', ['kind' => 'maintenance', 'room' => $ticket->hms_room_id, 'request_id' => $ticket->id]) }}">@lang('hms::lang.hk_ticket_create_maintenance')</a>@endcan
@endif
</div>
<div class="row"><div class="col-sm-6">
@component('components.widget', ['title' => $ticket->category])
<p><span class="label label-info">@lang('hms::lang.hk_ticket_status_'.$ticket->status)</span> <span class="label label-warning">@lang('hms::lang.hk_task_priority_'.$ticket->priority)</span></p>
<p>@lang('hms::lang.hk_ticket_source'): {{ $ticket->source_department }} · @lang('hms::lang.hk_actor'): #{{ $ticket->reporter_id }}</p>
<p>@lang('hms::lang.hk_task_assignee'): {{ optional($ticket->assignee)->first_name }} {{ optional($ticket->assignee)->last_name }}</p>
<p>@lang('hms::lang.hk_ticket_received'): {{ $ticket->received_at }}</p><p>@lang('hms::lang.hk_task_due'): {{ $ticket->due_at ?? '—' }}</p>
@foreach(['booking_id','task_id','inspection_id','request_id'] as $context)
@if($ticket->$context)<p>@lang('hms::lang.hk_ticket_'.$context): #{{ $ticket->$context }}</p>@endif
@endforeach
<p class="tw-whitespace-pre-wrap">{{ $ticket->description }}</p>
@if($ticket->availability_impact)<p>@lang('hms::lang.hk_ticket_impact'): @lang('hms::lang.hk_ticket_impact_'.($ticket->availability_impact === 'none' ? 'none' : 'block'))</p>@endif
@foreach(['started_at','completed_at','resolved_at','closed_at','block_released_at'] as $time)
@if($ticket->$time)<p>@lang('hms::lang.hk_ticket_'.$time): {{ $ticket->$time }}</p>@endif
@endforeach
@if($ticket->resolution_notes)<p class="tw-whitespace-pre-wrap">{{ $ticket->resolution_notes }}</p>@endif
@if($block)<div class="alert alert-warning">@lang('hms::lang.hk_blocked'): {{ $block->date_from }} → {{ $block->date_to }}<br>@lang('hms::lang.hk_ticket_block_notice')</div>@endif
@foreach($photos as $photo)<p><a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" target="_blank" rel="noopener" href="{{ route('hms.housekeeping.tickets.photo', ['kind' => $routeKind, 'ticket' => $ticket->id, 'photo' => $photo->id]) }}">@lang('hms::lang.hk_ticket_photo') #{{ $loop->iteration }}</a></p>@endforeach
@endcomponent
</div><div class="col-sm-6">
@if($actions)
@component('components.widget', ['title' => __('hms::lang.hk_action')])
<form method="post" action="{{ route('hms.housekeeping.tickets.update', ['kind' => $routeKind, 'ticket' => $ticket->id]) }}">
@csrf
<input type="hidden" name="version" value="{{ $ticket->version }}">
<div class="form-group"><label for="ticket-action">@lang('hms::lang.hk_action')</label><select id="ticket-action" name="action" class="form-control" required><option value="">@lang('hms::lang.hk_choose')</option>@foreach($actions as $action)<option value="{{ $action }}">@lang('hms::lang.hk_ticket_action_'.$action)</option>@endforeach</select></div>
@if(in_array('assign', $actions))<div class="form-group" data-ticket-field="assign"><label for="assignee_id">@lang('hms::lang.hk_task_assignee')</label><select id="assignee_id" name="assignee_id" class="form-control"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>@endif
@if(in_array('block', $actions))<div data-ticket-field="block"><div class="form-group"><label for="date_from">@lang('hms::lang.hk_ticket_from')</label><input id="date_from" name="date_from" type="date" class="form-control"></div><div class="form-group"><label for="date_to">@lang('hms::lang.hk_ticket_to')</label><input id="date_to" name="date_to" type="date" class="form-control"></div><p class="help-block">@lang('hms::lang.hk_ticket_block_help')</p></div>@endif
<div class="form-group"><label for="notes">@lang('hms::lang.hk_reason') <span class="text-danger">*</span></label><textarea id="notes" name="notes" rows="3" class="form-control" maxlength="3000" required></textarea></div>
<button class="tw-dw-btn tw-w-full tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-save" aria-hidden="true"></i> @lang('hms::lang.hk_save')</button>
</form>
@endcomponent
@endif
</div></div>
@component('components.widget', ['title' => __('hms::lang.hk_history')])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_updated')</th><th>@lang('hms::lang.hk_actor')</th><th>@lang('hms::lang.hk_action')</th><th>@lang('hms::lang.hk_task_status')</th><th>@lang('hms::lang.hk_task_assignee')</th><th>@lang('hms::lang.hk_task_notes')</th></tr></thead><tbody>
@foreach($history as $entry)
@php($before = json_decode($entry->before ?? '{}', true))
@php($after = json_decode($entry->after, true))
<tr><td>{{ $entry->created_at }}</td><td>#{{ $entry->actor_id }}</td><td>@lang('hms::lang.hk_ticket_action_'.$entry->action)</td><td>{{ isset($before['status']) ? __('hms::lang.hk_ticket_status_'.$before['status']) : '—' }} → @lang('hms::lang.hk_ticket_status_'.$after['status'])</td><td>{{ $before['assignee_id'] ?? '—' }} → {{ $after['assignee_id'] ?? '—' }}</td><td class="tw-whitespace-pre-wrap">{{ $entry->notes }}</td></tr>
@endforeach
</tbody></table></div>{{ $history->links() }}
@endcomponent
</section>
@endsection
@section('javascript')
<script>
document.addEventListener('DOMContentLoaded', function () {
    var action = document.getElementById('ticket-action');
    if (!action) return;
    function refreshFields() {
        document.querySelectorAll('[data-ticket-field]').forEach(function (group) {
            var active = group.getAttribute('data-ticket-field') === action.value;
            group.hidden = !active;
            group.querySelectorAll('input, select').forEach(function (field) { field.disabled = !active; field.required = active; });
        });
    }
    action.addEventListener('change', refreshFields); refreshFields();
});
</script>
@endsection
