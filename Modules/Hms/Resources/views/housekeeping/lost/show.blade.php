@extends('layouts.app')
@section('title', $item->reference)
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $item->reference }} · @lang('hms::lang.hl_title')</h1></section>
<section class="content">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@component('components.widget')
<p><span class="label label-info">@lang('hms::lang.hl_status_'.$item->status)</span></p><p class="tw-whitespace-pre-wrap">{{ $item->description }}</p>
<p>@lang('hms::lang.hl_place'): {{ $item->found_place }} · {{ optional($item->room)->room_number }}</p><p>@lang('hms::lang.hl_found_at'): {{ $item->found_at }}</p><p>@lang('hms::lang.hl_finder'): {{ optional($item->finder)->first_name }} {{ optional($item->finder)->last_name }}</p><p>@lang('hms::lang.hl_storage'): {{ $item->storage_location }}</p><p class="tw-whitespace-pre-wrap">{{ $item->notes }}</p>
@can('hms.lost_found_guest')<p>@lang('hms::lang.hl_guest'): {{ optional($guest)->name }}</p><p>@lang('hms::lang.hl_recipient'): {{ $item->recipient }}</p><p>@lang('hms::lang.hl_evidence'): {{ $item->handover_evidence }}</p>@endcan
@if($item->released_at)<p>@lang('hms::lang.hl_released'): {{ $item->released_at }} · #{{ $item->released_by }}</p>@endif
@if($item->photo_path)<a href="{{ route('hms.housekeeping.lost.photo',$item->id) }}" target="_blank" rel="noopener" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.hl_photo')</a>@endif
@endcomponent
@if(in_array($item->status,['found','stored']))
@foreach(['store','return','dispose'] as $action)
@if($action === 'store' || $item->status === 'stored')
@can('hms.lost_found_'.$action)
@component('components.widget', ['title'=>__('hms::lang.hl_action_'.$action)])
<form method="post" action="{{ route('hms.housekeeping.lost.update',$item->id) }}">@csrf<input type="hidden" name="version" value="{{ $item->version }}"><input type="hidden" name="action" value="{{ $action }}">
@if($action === 'store')<div class="form-group"><label for="storage_location">@lang('hms::lang.hl_storage')</label><input id="storage_location" name="storage_location" class="form-control" maxlength="191" value="{{ $item->storage_location }}" required></div>@endif
@if($action === 'return')<div class="form-group"><label for="recipient">@lang('hms::lang.hl_recipient')</label><input id="recipient" name="recipient" class="form-control" maxlength="191" required></div><div class="form-group"><label for="handover_evidence">@lang('hms::lang.hl_evidence')</label><textarea id="handover_evidence" name="handover_evidence" class="form-control" maxlength="3000" required></textarea></div>@endif
<div class="form-group"><label for="reason-{{ $action }}">@lang('hms::lang.hk_reason')</label><textarea id="reason-{{ $action }}" name="reason" class="form-control" maxlength="3000" required></textarea></div>
@if($action === 'dispose')<p><label><input type="checkbox" name="confirm_disposal" value="1" required> @lang('hms::lang.hl_confirm_disposal')</label></p>@endif
<button class="tw-dw-btn {{ $action === 'dispose' ? 'tw-dw-btn-outline tw-dw-btn-error' : 'tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none' }} tw-rounded-full">@lang('hms::lang.hl_action_'.$action)</button></form>
@endcomponent
@endcan
@endif
@endforeach
@endif
@component('components.widget', ['title'=>__('hms::lang.hk_history')])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_updated')</th><th>@lang('hms::lang.hk_actor')</th><th>@lang('hms::lang.hk_action')</th><th>@lang('hms::lang.hl_storage')</th><th>@lang('hms::lang.hk_reason')</th></tr></thead><tbody>@foreach($history as $entry)
@php($snapshot = json_decode($entry->after,true))
<tr><td>{{ $entry->created_at }}</td><td>#{{ $entry->actor_id }}</td><td>@lang('hms::lang.hl_action_'.$entry->action)</td><td>{{ $snapshot['storage_location'] }}</td><td>{{ $entry->reason }}</td></tr>@endforeach</tbody></table></div>{{ $history->links() }}
@endcomponent
</section>
@endsection
