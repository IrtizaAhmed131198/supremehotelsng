@extends('layouts.app')
@section('title', $module_category_data['heading'] ?? __('essentials::lang.designations'))
@section('content')
@includeIf('essentials::layouts.nav_hrm')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('essentials::lang.designations') <small class="tw-text-sm md:tw-text-base tw-text-gray-700 tw-font-semibold">@lang('essentials::lang.manage_designations')</small></h1>
</section>
<section class="content" id="designation_workspace">
    <script type="application/json" id="designation_data">{!! json_encode($designation_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <div class="alert alert-info" id="designation_status" role="status">Loading designations…</div>
    <div id="designation_list" hidden>
        @component('components.widget', ['class' => 'box-solid', 'can_add' => true])
            @slot('tool')
                <div class="box-tools">
                    <a class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full" href="{{ url('taxonomies/create') }}?type=hrm_designation">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-plus">
                            <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                            <path d="M12 5l0 14" /><path d="M5 12l14 0" />
                        </svg> @lang('messages.add')
                    </a>
                </div>
            @endslot
        <div class="table-responsive">
            <table id="designation_table" class="table table-bordered table-striped">
                <thead><tr><th>@lang('essentials::lang.designation')</th><th>@lang('business.location')</th><th>@lang('lang_v1.description')</th><th>@lang('messages.action')</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
        @endcomponent
    </div>
    <div id="designation_form_box" hidden>
        @component('components.widget', ['class' => 'box-solid'])
            @slot('header')
                <h3 class="box-title" id="designation_form_heading"></h3>
            @endslot
            <form id="designation_form">
                <div class="form-group"><label for="designation_name">@lang('essentials::lang.designation'):*</label><input class="form-control" id="designation_name" name="name" required maxlength="191"></div>
                <div class="form-group"><label for="designation_description">@lang('lang_v1.description'):</label><textarea class="form-control" id="designation_description" name="description" maxlength="5000"></textarea></div>
                <div class="form-group"><label>@lang('business.location'):</label>
                    <div class="checkbox"><label><input type="checkbox" id="designation_all_locations"> Select All</label></div>
                    @foreach($designation_data['locations'] as $id => $name)
                        <div class="checkbox"><label><input type="checkbox" name="business_location[]" value="{{ $id }}"> {{ $name }}</label></div>
                    @endforeach
                </div>
                <div class="form-group"><label for="designation_icon">Icon:</label><input type="file" id="designation_icon" name="icon" accept="image/*"><p class="help-block">Images can be uploaded when connected. Existing images are preserved with offline edits.</p><img id="designation_current_icon" alt="" height="30" hidden></div>
                <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white">@lang('messages.save')</button>
                <a class="tw-dw-btn tw-dw-btn-neutral tw-text-white" href="{{ url('taxonomies') }}?type=hrm_designation">@lang('messages.close')</a>
            </form>
        @endcomponent
    </div>
</section>
@endsection
