@extends('layouts.app')
@section('title', __('hms::lang.hk_settings'))
@section('content')
@include('hms::layouts.nav')
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('hms::lang.hk_settings')</h1></section>
<section class="content hk-operations">
<link rel="stylesheet" href="{{ asset('css/hms-housekeeping-operations.css') }}">
@can('hms.housekeeping_reports')<p><a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.reports') }}">@lang('hms::lang.hr_title')</a></p>@endcan
@component('components.widget',['title'=>__('hms::lang.hk_settings_rules')])
<p>@lang('hms::lang.hk_settings_rules_help')</p>
@if($policy)<p><strong>@lang('hms::lang.hk_current_policy'):</strong> @lang('hms::lang.hk_policy_allow_self_inspection'): {{ $policy->allow_self_inspection?__('messages.yes'):__('messages.no') }} · @lang('hms::lang.hk_policy_require_ready_checkin'): {{ $policy->require_ready_checkin?__('messages.yes'):__('messages.no') }} · @lang('hms::lang.hk_checkout_due'): {{ $policy->checkout_due_minutes }}</p>@endif
@endcomponent
@include('hms::housekeeping.operations.options')
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@if(!$policy)<div class="alert alert-warning">@lang('hms::lang.hk_policy_required')</div>@endif
@component('components.widget', ['title' => __('hms::lang.hk_policy')])
<form method="post" action="{{ route('hms.housekeeping.settings.save') }}">
@csrf
<input type="hidden" name="version" value="{{ $policy->version ?? 0 }}">
<div class="row">
@foreach(['allow_self_inspection', 'require_ready_checkin'] as $field)
<div class="col-sm-4 form-group"><label for="{{ $field }}">@lang('hms::lang.hk_policy_'.$field)</label><select id="{{ $field }}" name="{{ $field }}" class="form-control" required><option value="">@lang('hms::lang.hk_choose')</option><option value="1" @selected((string)old($field, $policy->$field ?? '') === '1')>@lang('messages.yes')</option><option value="0" @selected((string)old($field, $policy->$field ?? '') === '0')>@lang('messages.no')</option></select></div>
@endforeach
<div class="col-sm-4 form-group"><label for="checkout_due_minutes">@lang('hms::lang.hk_checkout_due')</label><input id="checkout_due_minutes" type="number" min="0" max="10080" name="checkout_due_minutes" class="form-control" value="{{ old('checkout_due_minutes', $policy->checkout_due_minutes ?? '') }}" required></div>
</div>
<div class="form-group"><label for="policy_reason">@lang('hms::lang.hk_reason')</label><input id="policy_reason" name="reason" class="form-control" maxlength="2000" required></div>
<button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_save')</button>
</form>
@endcomponent
@component('components.widget', ['title' => __('hms::lang.hk_checklist_new')])
@include('hms::housekeeping.inspections.template_form', ['template' => null])
@endcomponent
@foreach($templates as $template)
@component('components.widget', ['title' => $template->name.' · v'.$template->revision.($template->active ? '' : ' · '.__('hms::lang.hk_inactive'))])
@include('hms::housekeeping.inspections.template_form')
@endcomponent
@endforeach
@include('hms::housekeeping.operations.settings_history')
</section>
@endsection
