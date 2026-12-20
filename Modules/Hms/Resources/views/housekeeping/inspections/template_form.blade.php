<form method="post" action="{{ route('hms.housekeeping.checklists.save') }}">
@csrf
<input type="hidden" name="previous_id" value="{{ $template->id ?? '' }}">
<div class="row">
<div class="col-sm-6 form-group"><label>@lang('hms::lang.hk_checklist_name')<input name="name" class="form-control" maxlength="191" value="{{ $template->name ?? '' }}" required></label></div>
<div class="col-sm-6 form-group"><label>@lang('hms::lang.hk_checklist_room_type')<select name="room_type_id" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($types as $type)<option value="{{ $type->id }}" @selected(($template->room_type_id ?? null) == $type->id)>{{ $type->type }}</option>@endforeach</select></label></div>
<div class="col-xs-12 form-group"><label>@lang('hms::lang.hk_checklist_items')</label><textarea name="items" rows="7" class="form-control" maxlength="10000" required>{{ $template ? implode("\n", json_decode($template->items, true)) : '' }}</textarea></div>
<div class="col-sm-6 form-group"><label>@lang('hms::lang.hk_active')<select name="active" class="form-control" required><option value="1" @selected(!$template || $template->active)>@lang('messages.yes')</option><option value="0" @selected($template && !$template->active)>@lang('messages.no')</option></select></label></div>
</div>
<div class="form-group"><label>@lang('hms::lang.hk_reason')<input name="reason" class="form-control" maxlength="2000" required></label></div>
<button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.hk_save_revision')</button>
</form>
