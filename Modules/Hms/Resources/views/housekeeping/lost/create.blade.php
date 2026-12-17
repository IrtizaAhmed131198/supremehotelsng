@extends('layouts.app')
@section('title', __('hms::lang.hl_found'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hl_found')</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@component('components.widget')
<form method="post" enctype="multipart/form-data" action="{{ route('hms.housekeeping.lost.store') }}">@csrf
<input type="hidden" name="creation_key" value="{{ old('creation_key',(string)\Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="task_id" value="{{ old('task_id',request('task_id')) }}">
<div class="row"><div class="col-sm-6 form-group"><label for="room_id">@lang('hms::lang.rooms')</label><select id="room_id" name="room_id" class="form-control"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($rooms as $room)<option value="{{ $room->id }}" @selected(old('room_id',request('room')) == $room->id)>{{ $room->room_number }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="found_place">@lang('hms::lang.hl_place')</label><input id="found_place" name="found_place" class="form-control" maxlength="191" value="{{ old('found_place') }}" required></div>
<div class="col-sm-6 form-group"><label for="found_at">@lang('hms::lang.hl_found_at')</label><input id="found_at" name="found_at" type="datetime-local" class="form-control" value="{{ old('found_at') }}" required></div>
<div class="col-sm-6 form-group"><label for="finder_id">@lang('hms::lang.hl_finder')</label><select id="finder_id" name="finder_id" class="form-control" required>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(old('finder_id', auth()->id()) == $person->id)>{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="storage_location">@lang('hms::lang.hl_storage')</label><input id="storage_location" name="storage_location" class="form-control" maxlength="191" value="{{ old('storage_location') }}" required></div>
@can('hms.lost_found_guest')<div class="col-sm-6 form-group"><label for="guest_id">@lang('hms::lang.hl_guest')</label><select id="guest_id" name="guest_id" class="form-control select2"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($guests as $guest)<option value="{{ $guest->id }}" @selected(old('guest_id') == $guest->id)>{{ $guest->name }}</option>@endforeach</select></div>@endcan
<div class="col-xs-12 form-group"><label for="description">@lang('hms::lang.hl_description')</label><textarea id="description" name="description" class="form-control" rows="3" maxlength="5000" required>{{ old('description') }}</textarea></div>
<div class="col-xs-12 form-group"><label for="notes">@lang('hms::lang.hk_task_notes')</label><textarea id="notes" name="notes" class="form-control" rows="2" maxlength="3000">{{ old('notes') }}</textarea></div>
<div class="col-xs-12 form-group"><label for="photo">@lang('hms::lang.hl_photo')</label><input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" class="form-control"><p class="help-block">@lang('hms::lang.hl_photo_help')</p></div></div>
<button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_save')</button></form>
@endcomponent
</section>
@endsection
