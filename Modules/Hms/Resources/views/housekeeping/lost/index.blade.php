@extends('layouts.app')
@section('title', __('hms::lang.hl_title'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hl_title')</h1></section>
<section class="content">
@can('hms.lost_found_create')<div class="tw-flex tw-justify-end tw-mb-4"><a href="{{ route('hms.housekeeping.lost.create') }}" class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hl_found')</a></div>@endcan
@component('components.widget')
<form method="get" class="form-inline"><label for="status">@lang('hms::lang.hk_task_status')</label><select id="status" name="status" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(['found','stored','returned','disposed'] as $state)<option value="{{ $state }}" @selected(request('status') === $state)>@lang('hms::lang.hl_status_'.$state)</option>@endforeach</select> <button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.hk_filter')</button></form>
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_task_reference')</th><th>@lang('hms::lang.hl_description')</th><th>@lang('hms::lang.hl_place')</th><th>@lang('hms::lang.hl_found_at')</th><th>@lang('hms::lang.hl_storage')</th><th>@lang('hms::lang.hk_task_status')</th></tr></thead><tbody>@forelse($items as $item)<tr><td><a href="{{ route('hms.housekeeping.lost.show',$item->id) }}">{{ $item->reference }}</a></td><td>{{ \Illuminate\Support\Str::limit($item->description,100) }}</td><td>{{ $item->found_place }}</td><td>{{ $item->found_at }}</td><td>{{ $item->storage_location }}</td><td>@lang('hms::lang.hl_status_'.$item->status)</td></tr>@empty<tr><td colspan="6">@lang('hms::lang.hl_empty')</td></tr>@endforelse</tbody></table></div>{{ $items->links() }}
@endcomponent
</section>
@endsection
