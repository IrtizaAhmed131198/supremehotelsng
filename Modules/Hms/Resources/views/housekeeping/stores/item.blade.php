@extends('layouts.app')
@section('title', __('hms::lang.hs_title'))
@section('content')
@include('hms::layouts.nav')
@php
    $tab = request('tab', 'stock');
    $groups = ['stock' => $item->mode === 'reusable' ? ['register','release'] : [], 'issue' => $item->mode === 'reusable' ? ['issue','return'] : ['issue','return','consume'], 'laundry' => $item->mode === 'reusable' ? ['laundry','clean'] : [], 'disposal' => $item->mode === 'reusable' ? ['damage','missing','dispose'] : ['missing','dispose'], 'history' => []];
    $actions = array_filter($groups[$tab] ?? [], fn ($action) => auth()->user()->can('hms.supplies_'.(in_array($action,['register','release']) ? 'manage' : (in_array($action,['missing','dispose']) ? 'dispose' : 'move'))));
@endphp
<section class="content-header"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ $item->variation->product->name }} · {{ $item->location->name }}</h1></section>
<section class="content">
@if($tab==='stock')
@can('hms.supplies_manage')
@component('components.widget',['title'=>__('hms::lang.hs_minimum')])
<form method="post" action="{{ route('hms.housekeeping.stock.minimum',$item->id) }}">@csrf<input type="hidden" name="version" value="{{ $item->version }}"><div class="form-group"><label for="minimum_qty">@lang('hms::lang.hs_minimum')</label><input id="minimum_qty" name="minimum_qty" type="number" min="0" max="999999999" step="0.0001" class="form-control" value="{{ $item->minimum_qty }}" required></div><div class="form-group"><label for="minimum-reason">@lang('hms::lang.hk_reason')</label><input id="minimum-reason" name="reason" class="form-control" maxlength="2000" required></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">@lang('hms::lang.hk_save')</button></form>
@endcomponent
@endcan
@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="alert alert-info">@lang('hms::lang.hs_native_help')</div>
<ul class="nav nav-tabs tw-mb-4">@foreach(['stock','issue','laundry','disposal','history'] as $page)<li class="{{ $page === $tab ? 'active' : '' }}"><a href="{{ route('hms.housekeeping.stock.show', ['item'=>$item->id, 'tab'=>$page]) }}">@lang('hms::lang.hs_tab_'.$page)</a></li>@endforeach</ul>
@component('components.widget', ['title' => __('hms::lang.hs_native_qty').': '.$native])
<p>@lang('hms::lang.hs_mode'): @lang('hms::lang.hs_'.$item->mode) · @lang('hms::lang.hs_base_unit_label'): {{ $item->variation->product->unit->short_name }} · @lang('hms::lang.hs_minimum'): {{ $item->minimum_qty }}</p>
@if($native < $item->balances->sum('quantity'))<div class="alert alert-warning">@lang('hms::lang.hs_reconcile')</div>@endif
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hs_state')</th><th>@lang('hms::lang.hs_custodian')</th><th>@lang('hms::lang.hs_quantity')</th></tr></thead><tbody>@foreach($item->balances as $balance)<tr><td>@lang('hms::lang.hs_state_'.$balance->state)</td><td>{{ $balance->custodian_id ?: '—' }}</td><td>{{ $balance->quantity }}</td></tr>@endforeach</tbody></table></div>
@endcomponent
@if($actions)
@component('components.widget', ['title' => __('hms::lang.hs_movements')])
<form method="post" action="{{ route('hms.housekeeping.stock.move',$item->id) }}">@csrf
<input type="hidden" name="version" value="{{ $item->version }}"><input type="hidden" name="operation_key" value="{{ old('operation_key', (string)\Illuminate\Support\Str::uuid()) }}">
<div class="row"><div class="col-sm-6 form-group"><label for="action">@lang('hms::lang.hk_action')</label><select id="action" name="action" class="form-control" required>@foreach($actions as $action)<option value="{{ $action }}">@lang('hms::lang.hs_action_'.$action)</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="quantity">@lang('hms::lang.hs_quantity')</label><input id="quantity" name="quantity" type="number" min="0.0001" max="999999999" step="{{ $item->variation->product->unit->allow_decimal ? '0.0001' : '1' }}" class="form-control" required></div>
<div class="col-sm-6 form-group"><label for="custodian_id">@lang('hms::lang.hs_custodian')</label><select id="custodian_id" name="custodian_id" class="form-control"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->first_name }} {{ $person->last_name }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="from_state">@lang('hms::lang.hs_from')</label><select id="from_state" name="from_state" class="form-control"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($item->mode === 'reusable' ? ['clean','in_use','laundry','damaged'] : ['store','custody'] as $state)<option value="{{ $state }}">@lang('hms::lang.hs_state_'.$state)</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="room_id">@lang('hms::lang.rooms')</label><select id="room_id" name="room_id" class="form-control"><option value="">@lang('hms::lang.hk_choose')</option>@foreach($rooms as $room)<option value="{{ $room->id }}">{{ $room->room_number }}</option>@endforeach</select></div>
<div class="col-sm-6 form-group"><label for="task_id">@lang('hms::lang.hk_ticket_task_id')</label><input id="task_id" type="number" min="1" name="task_id" class="form-control"></div>
<div class="col-xs-12 form-group"><label for="lot_id">@lang('hms::lang.hs_lot')</label><select id="lot_id" name="lot_id" class="form-control"><option value="">@lang('hms::lang.hs_auto_lot')</option>@foreach($lots as $lot)<option value="{{ $lot->id }}">#{{ $lot->id }} · {{ $lot->lot_number }} · {{ $lot->exp_date }}</option>@endforeach</select></div>
<div class="col-xs-12 form-group"><label for="reason">@lang('hms::lang.hk_reason')</label><textarea id="reason" name="reason" class="form-control" maxlength="3000" required></textarea></div></div>
<p class="help-block">@lang('hms::lang.hs_movement_help')</p><button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">@lang('hms::lang.hk_save')</button></form>
@endcomponent
@endif
@component('components.widget', ['title' => __('hms::lang.hs_tab_history')])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>@lang('hms::lang.hk_updated')</th><th>@lang('hms::lang.hk_action')</th><th>@lang('hms::lang.hs_quantity')</th><th>@lang('hms::lang.hs_custodian')</th><th>@lang('hms::lang.hs_native_reference')</th><th>@lang('hms::lang.hk_actor')</th><th>@lang('hms::lang.hk_reason')</th></tr></thead><tbody>@foreach($history as $move)<tr><td>{{ $move->created_at }}</td><td>@lang('hms::lang.hs_action_'.$move->action)</td><td>{{ $move->quantity }}</td><td>{{ $move->custodian_id ?: '—' }}</td><td>{{ $move->native_transaction_id ?? '—' }}</td><td>#{{ $move->actor_id }}</td><td>{{ $move->reason }}</td></tr>@endforeach</tbody></table></div>{{ $history->withQueryString()->links() }}
@endcomponent
</section>
@endsection
