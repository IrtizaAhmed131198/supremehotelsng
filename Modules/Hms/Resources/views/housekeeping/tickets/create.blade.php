@extends('layouts.app')
@section('title', __('hms::lang.hk_ticket_create_'.$kind))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_ticket_create_'.$kind)</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@component('components.widget')
<form method="post" enctype="multipart/form-data" action="{{ route('hms.housekeeping.tickets.store', ['kind' => $routeKind]) }}">
@csrf
<input type="hidden" name="creation_key" value="{{ old('creation_key', $creationKey) }}">
@foreach(['task_id', 'inspection_id', 'request_id'] as $context)<input type="hidden" name="{{ $context }}" value="{{ old($context, request($context)) }}">@endforeach
<div class="row">
<div class="col-sm-6 form-group"><label for="hms_room_id">@lang('hms::lang.rooms') <span class="text-danger">*</span></label><select id="hms_room_id" name="hms_room_id" class="form-control select2" required><option value="">@lang('hms::lang.hk_choose')</option>@foreach($rooms as $room)<option value="{{ $room->id }}" @selected(old('hms_room_id', request('room')) == $room->id)>{{ $room->room_number }} · {{ $room->roomType->type }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="booking_id">@lang('hms::lang.hk_ticket_active_stay')</label><select id="booking_id" name="booking_id" class="form-control"><option value="">@lang('hms::lang.hk_ticket_no_stay')</option>@foreach($stays as $stay)<option value="{{ $stay->id }}" @selected(old('booking_id', request('booking_id')) == $stay->id)>{{ $stay->ref_no }} (#{{ $stay->id }})</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="category">@lang('hms::lang.hk_ticket_category') <span class="text-danger">*</span></label><input id="category" name="category" class="form-control" maxlength="191" value="{{ old('category') }}" required></div>
<div class="col-sm-6 form-group"><label for="source_department">@lang('hms::lang.hk_ticket_source') <span class="text-danger">*</span></label><input id="source_department" name="source_department" class="form-control" maxlength="191" value="{{ old('source_department') }}" required></div>
<div class="col-sm-6 form-group"><label for="priority">@lang('hms::lang.hk_task_priority')</label><select id="priority" name="priority" class="form-control" required>@foreach(\Modules\Hms\Services\HousekeepingTaskService::PRIORITIES as $value)<option value="{{ $value }}" @selected(old('priority', 'normal') === $value)>@lang('hms::lang.hk_task_priority_'.$value)</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="due_at">@lang('hms::lang.hk_task_due') @if($kind === 'request')<span class="text-danger">*</span>@endif</label><input id="due_at" name="due_at" type="datetime-local" class="form-control" value="{{ old('due_at') }}" @required($kind === 'request')></div>
@if($staff->isNotEmpty())<div class="col-sm-6 form-group"><label for="assignee_id">@lang('hms::lang.hk_task_assignee')</label><select id="assignee_id" name="assignee_id" class="form-control"><option value="">@lang('hms::lang.hk_task_unassigned')</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(old('assignee_id') == $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>@endif
@if($kind === 'maintenance')
<div class="col-sm-6 form-group"><label for="availability_impact">@lang('hms::lang.hk_ticket_impact')</label><select id="availability_impact" name="availability_impact" class="form-control"><option value="none" @selected(old('availability_impact') === 'none')>@lang('hms::lang.hk_ticket_impact_none')</option><option value="block_requested" @selected(old('availability_impact') === 'block_requested')>@lang('hms::lang.hk_ticket_impact_block')</option></select><p class="help-block">@lang('hms::lang.hk_ticket_block_help')</p></div>
<div class="col-xs-12 form-group"><label for="photos">@lang('hms::lang.hk_ticket_photos')</label><input id="photos" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" multiple class="form-control"><p class="help-block">@lang('hms::lang.hk_ticket_photos_help')</p></div>
@endif
<div class="col-xs-12 form-group"><label for="description">@lang('hms::lang.hk_ticket_description') <span class="text-danger">*</span></label><textarea id="description" name="description" class="form-control" rows="4" maxlength="5000" required>{{ old('description') }}</textarea></div>
</div>
<div class="tw-flex tw-flex-wrap tw-justify-end tw-gap-2.5"><a class="tw-dw-btn tw-dw-btn-ghost tw-rounded-full" href="{{ route('hms.housekeeping.tickets.index', ['kind' => $routeKind]) }}">@lang('messages.cancel')</a><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full"><i class="fa fa-save" aria-hidden="true"></i> @lang('hms::lang.hk_save')</button></div>
</form>
@endcomponent
</section>
@endsection
