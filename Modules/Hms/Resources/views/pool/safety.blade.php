@extends('layouts.app')
@section('title','Pool Operations & Safety')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-pool"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Pool Operations &amp; Safety</h1>@include('hms::pool.toolbar')
@component('components.widget')
<form method="get"><div class="row"><div class="col-sm-4 form-group"><label for="facility_id">Facility</label><select id="facility_id" name="facility_id" class="form-control">@foreach($facilities as $f)<option value="{{ $f->id }}" @selected($facility && $facility->id==$f->id)>{{ $f->name }}</option>@endforeach</select></div><div class="col-sm-4 form-group"><label for="kind">Check category</label><select id="kind" name="kind" class="form-control">@foreach(\Modules\Hms\Services\PoolSafety::KINDS as $k)<option value="{{ $k }}" @selected($kind===$k)>{{ ucfirst($k) }}</option>@endforeach</select></div><div class="col-sm-4 form-group"><label for="date">Operating date ({{ $zone }})</label><input type="date" id="date" name="date" value="{{ $date }}" class="form-control" required></div></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">View operations</button></form>
@if($facility)<p class="tw-mt-4"><strong>{{ $opening ? 'Opening check valid until '.\Carbon\CarbonImmutable::parse($opening->valid_until,'UTC')->tz($zone)->format('H:i') : 'Admission blocked: current opening check required' }}</strong></p><p>Active safety holds: <strong>{{ $holds->whereNull('released_at')->count() }}</strong>. Each hold/closure needs its own authorised release. Exits and billing remain available.</p>@endif
@endcomponent
@if($facility)
@can('hms.pool_safety')
@if($template && ($kind!=='inspection' || auth()->user()->can('hms.pool_release')))
@component('hms::pool.safety-form',['facility'=>$facility,'action'=>'log','label'=>'Record '.ucfirst($kind).' Check'])
<input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="checklist_id" value="{{ $template->id }}"><input type="hidden" name="operating_date" value="{{ $date }}">
<p>{{ $template->name }} · Revision {{ $template->revision }}. Performed now; validity {{ $template->valid_minutes }} minutes, capped at session closing for opening checks.</p>
@foreach(json_decode($template->items,true) as $item)<div class="form-group"><label for="answer_{{ $loop->index }}">{{ $item['label'] }} @if($item['critical'])<span class="label label-danger">Critical</span>@endif</label>
@if($item['type']==='numeric')<p>Approved range: {{ $item['min'] }}–{{ $item['max'] }} {{ $item['unit'] }}. Record actual out-of-range readings too.</p><input id="answer_{{ $loop->index }}" name="answers[{{ $item['key'] }}]" class="form-control" type="number" step="any" required>
@else<select id="answer_{{ $loop->index }}" name="answers[{{ $item['key'] }}]" class="form-control" required><option value="">Select actual result</option><option value="pass">Pass</option><option value="fail">Fail</option></select>@endif</div>@endforeach
<div class="form-group"><label>Evidence / readings reference<textarea name="evidence" class="form-control" maxlength="5000"></textarea></label></div>
@endcomponent
@else<div class="alert alert-info">Configure this category's checklist first. Supervisor inspection recording also requires release permission.</div>@endif
@endcan
@can('hms.pool_settings')
@component('hms::pool.safety-form',['facility'=>$facility,'action'=>'checklist','label'=>'Save '.$kind.' checklist revision'])
<input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="version" value="{{ $template->revision ?? 0 }}">
<p>Enter approved hotel checks, units and limits. No sample safety thresholds are supplied. A new revision invalidates prior opening/inspection eligibility while retaining historical records.</p>
<div class="row"><div class="col-sm-8 form-group"><label>Checklist name<input class="form-control" name="name" maxlength="150" value="{{ $template->name ?? '' }}" required></label></div><div class="col-sm-4 form-group"><label>Validity (minutes)<input class="form-control" name="valid_minutes" type="number" min="1" max="1440" value="{{ $template->valid_minutes ?? '' }}" required></label></div></div>
<div class="table-responsive"><table class="table table-bordered"><thead><tr><th>Check</th><th>Type</th><th>Critical</th><th>Unit</th><th>Minimum</th><th>Maximum</th><th></th></tr></thead><tbody id="pool-checklist-rows">@foreach($template ? json_decode($template->items,true) : [['label'=>'','type'=>'pass_fail','critical'=>false,'unit'=>'','min'=>'','max'=>'']] as $item)
@include('hms::pool.checklist-row',['index'=>$loop->index,'item'=>$item])
@endforeach</tbody></table></div><button type="button" id="pool-add-check" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Add check</button>
@endcomponent
<template id="pool-checklist-row">@include('hms::pool.checklist-row',['index'=>'__INDEX__','item'=>['label'=>'','type'=>'pass_fail','critical'=>false,'unit'=>'','min'=>'','max'=>'']])</template>
@endcan
@can('hms.pool_incidents')
@component('hms::pool.safety-form',['facility'=>$facility,'action'=>'incident','label'=>'Record incident'])
<div class="row"><div class="col-sm-8 form-group"><label>Title<input name="title" class="form-control" maxlength="150" required></label></div><div class="col-sm-4 form-group"><label>Severity<select name="severity" class="form-control" required>@foreach(['low','medium','high','critical'] as $severity)<option value="{{ $severity }}">{{ ucfirst($severity) }}</option>@endforeach</select></label></div><div class="col-sm-6 form-group"><label>Occurred ({{ $zone }})<input name="happened_at" type="datetime-local" class="form-control" required></label></div><div class="col-sm-6 form-group"><label>Linked reservation ID (optional)<input name="booking_id" type="number" min="1" class="form-control"></label></div></div>
<div class="form-group"><label>Incident details<textarea name="details" class="form-control" maxlength="5000" required></textarea></label></div><div class="form-group"><label>Evidence / witness reference<textarea name="evidence" class="form-control" maxlength="5000"></textarea></label></div><p>Critical incidents immediately create a safety hold. Resolving the incident does not release the hold.</p>
@endcomponent
@component('components.widget',['title'=>'Incidents'])
@forelse($incidents as $incident)<div class="tw-mb-4"><strong>INC-{{ $incident->id }} · {{ $incident->title }} · {{ $incident->severity }} · {{ $incident->status }}</strong><p>{{ $incident->details }}</p><p>{{ $incident->evidence }}</p>@if($incident->corrective_action)<p>Corrective action: {{ $incident->corrective_action }}</p>@endif
@can('hms.pool_incident_resolve')@if($incident->status==='open')<form method="post" action="{{ route('hms.pool.safety.mutate',['facility'=>$facility->id,'action'=>'resolve']) }}">@csrf<input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="id" value="{{ $incident->id }}"><input type="hidden" name="version" value="{{ $incident->version }}"><div class="form-group"><label>Corrective action<textarea name="corrective_action" class="form-control" maxlength="3000" required></textarea></label></div><div class="form-group"><label>Resolution reason<input name="reason" class="form-control" maxlength="3000" required></label></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Resolve incident</button></form>@endif @endcan
</div>@empty<p>No visible incidents.</p>@endforelse
@endcomponent
@endcan
@can('hms.pool_closures')
@component('hms::pool.safety-form',['facility'=>$facility,'action'=>'hold','label'=>'Place immediate safety hold'])<p>Blocks new reservations and admissions, including existing reservations. It does not cancel guests, post refunds or record exits. Use this for urgent closures; supervisor inspection is required to release.</p>@endcomponent
@component('hms::pool.safety-form',['facility'=>$facility,'action'=>'closure','label'=>'Schedule planned closure'])<p>Planned closures reject overlapping reservations. Use a safety hold for urgent closure when guests are already booked.</p><div class="row">@foreach(['starts_at'=>'Starts','ends_at'=>'Ends'] as $field=>$label)<div class="col-sm-6 form-group"><label>{{ $label }} ({{ $zone }})<input type="datetime-local" name="{{ $field }}" class="form-control" required></label></div>@endforeach</div>@endcomponent
@endcan
@foreach(['hold'=>$holds,'closure'=>$closures] as $type=>$records)
@component('components.widget',['title'=>ucfirst($type).' history'])
@forelse($records as $record)<div class="tw-mb-4"><strong>#{{ $record->id }} · {{ $record->reason }}</strong><p>{{ $record->released_at ? 'Released at '.$record->released_at.' UTC · '.$record->release_reason : 'Active' }} @if($type==='closure')· {{ $record->starts_at }} – {{ $record->ends_at }} UTC @endif</p>
@can('hms.pool_release')@if(!$record->released_at)<form method="post" action="{{ route('hms.pool.safety.mutate',['facility'=>$facility->id,'action'=>'release_'.$type]) }}">@csrf<input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="id" value="{{ $record->id }}"><input type="hidden" name="version" value="{{ $record->version }}"><div class="form-group"><label>Latest passing supervisor inspection<select name="inspection_id" class="form-control" required><option value="">Select inspection</option>@foreach($inspections as $inspection)<option value="{{ $inspection->id }}">LOG-{{ $inspection->id }} · {{ $inspection->performed_at }} UTC</option>@endforeach</select></label></div><div class="form-group"><label>Release reason<input name="reason" class="form-control" maxlength="3000" required></label></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Release {{ $type }}</button></form>@endif @endcan
</div>@empty<p>No {{ $type }} records.</p>@endforelse
@endcomponent
@endforeach
@component('components.widget',['title'=>'Immutable check history (latest 100)'])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Log</th><th>Check / time</th><th>Result</th><th>Recorded readings / findings</th></tr></thead><tbody>@foreach($logs as $log)@php($snapshot=json_decode($log->snapshot,true))<tr><td>LOG-{{ $log->id }}</td><td>{{ $log->kind }} · {{ $log->performed_at }} UTC · Revision {{ $snapshot['revision'] }}</td><td>{{ $log->passed?'Pass':'Fail' }} {{ $log->critical_failure?'(critical)':'' }}</td><td>@foreach(json_decode($log->results,true) as $result){{ collect(json_decode($snapshot['items'],true))->firstWhere('key',$result['key'])['label'] }}: {{ $result['value'] }}; @endforeach<br>{{ $log->notes }}<br>{{ $log->evidence }}</td></tr>@endforeach</tbody></table></div>
@endcomponent
@else<div class="alert alert-info">Configure a Pool facility first.</div>@endif
</section>
@endsection
@section('javascript')<script src="{{ asset('js/hms-pool-safety.js') }}"></script>@endsection
