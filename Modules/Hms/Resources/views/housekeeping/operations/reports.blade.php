@extends('layouts.app')
@section('title',__('hms::lang.hr_title'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hr_title')</h1></section>
<section class="content hk-operations">
<link rel="stylesheet" href="{{ asset('css/hms-housekeeping-operations.css') }}">
<div class="tw-flex tw-flex-wrap tw-gap-2.5 tw-mb-4">@can('hms.housekeeping_settings')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.settings') }}">@lang('hms::lang.hr_settings_link')</a>@endcan @can('hms.housekeeping_view')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.dashboard') }}">@lang('hms::lang.ho_dashboard')</a>@endcan</div>
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@component('components.widget',['title'=>__('hms::lang.hk_filter')])
<form method="get"><div class="row">
<div class="col-sm-4 form-group"><label for="report">@lang('hms::lang.hr_report')</label><select id="report" name="report" class="form-control">@foreach($available as $type)<option value="{{ $type }}" @selected($data['filters']['report']===$type)>@lang('hms::lang.hr_'.$type)</option>@endforeach</select></div>
@foreach(['date_from','date_to'] as $field)<div class="col-sm-4 form-group"><label for="{{ $field }}">@lang('hms::lang.hr_'.$field)</label><input id="{{ $field }}" name="{{ $field }}" type="date" class="form-control" value="{{ $data['filters'][$field] }}" required></div>@endforeach
@foreach(['building_id'=>$buildings,'floor_id'=>$floors,'room_id'=>$rooms] as $field=>$choices)<div class="col-sm-4 form-group"><label for="{{ $field }}">@lang('hms::lang.hr_'.$field)</label><select id="{{ $field }}" name="{{ $field }}" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($choices as $choice)<option value="{{ $choice->id }}" @selected(($data['filters'][$field]??null)==$choice->id)>{{ $field==='room_id'?$choice->room_number:$choice->name }}</option>@endforeach</select></div>@endforeach
<div class="col-sm-4 form-group"><label for="staff_id">@lang('hms::lang.hr_staff_id')</label><select id="staff_id" name="staff_id" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected(($data['filters']['staff_id']??'')==$person->id)>{{ trim($person->first_name.' '.$person->last_name) ?: $person->username }} (#{{ $person->id }})</option>@endforeach</select></div>
<div class="col-sm-4 form-group"><label for="location_id">@lang('hms::lang.hr_location_id')</label><select id="location_id" name="location_id" class="form-control" @disabled($data['filters']['report']!=='supplies')><option value="">@lang('hms::lang.hk_all')</option>@foreach($locations as $location)<option value="{{ $location->id }}" @selected(($data['filters']['location_id']??'')==$location->id)>{{ $location->name }}</option>@endforeach</select></div>
<div class="col-sm-4 form-group"><label for="status">@lang('hms::lang.hr_status')</label><select id="status" name="status" class="form-control" @disabled(!$statuses)><option value="">@lang('hms::lang.hk_all')</option>@foreach($statuses as $value=>$label)<option value="{{ $value }}" @selected(($data['filters']['status']??'')===$value)>{{ $label }}</option>@endforeach</select></div>
<div class="col-sm-4 form-group"><label for="task_type">@lang('hms::lang.hk_task_type')</label><select id="task_type" name="task_type" class="form-control"><option value="">@lang('hms::lang.hk_all')</option>@foreach(\Modules\Hms\Services\HousekeepingTaskService::TYPES as $type)<option value="{{ $type }}" @selected(($data['filters']['task_type']??'')===$type)>@lang('hms::lang.hk_task_type_'.$type)</option>@endforeach</select></div>
</div><p class="help-block">@lang('hms::lang.hr_filter_help')</p><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_filter')</button></form>
@endcomponent
@component('components.widget')
<p>@lang('hms::lang.hr_generated'): {{ $data['generated_at'] }} · @lang('hms::lang.hr_timezone'): {{ $data['timezone'] }}</p><p>{{ $data['notes'] }}</p>
<div class="tw-flex tw-flex-wrap tw-gap-2.5 tw-mb-4">@foreach($data['metrics'] as $key=>$value)<span class="label label-info">{{ ucwords(str_replace('_',' ',$key)) }}: {{ $value??'—' }}</span>@endforeach</div>
@can('hms.housekeeping_export')<div class="tw-flex tw-justify-end tw-gap-2.5 tw-mb-4">@foreach(['pdf','xlsx'] as $format)<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.reports.export',['format'=>$format]+$data['filters']) }}">{{ strtoupper($format) }}</a>@endforeach</div>@endcan
@if($data['filters']['report']==='readiness')<p class="help-block">@lang('hms::lang.hr_readiness_help')</p>@endif
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr>@foreach($data['headers'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead><tbody>@forelse($rows as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($data['headers']) }}">@lang('hms::lang.hr_empty')</td></tr>@endforelse</tbody></table></div>{{ $rows->links() }}
@endcomponent
</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-housekeeping-reports.js') }}"></script>@endsection
