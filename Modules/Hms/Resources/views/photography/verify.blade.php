@extends('layouts.app')
@section('title','Verify Photography Permit')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography"><h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Verify Photography Permit</h1><link rel="stylesheet" href="{{ asset('css/hms-photography.css') }}">
@component('components.widget',['title'=>'Check permit reference'])
<form method="get"><div class="form-group"><label for="reference">Permit reference</label><input class="form-control" id="reference" name="reference" value="{{ request('reference') }}" required maxlength="60" autocomplete="off"></div><button class="tw-dw-btn tw-dw-btn-primary tw-rounded-full">Verify Permit</button></form>
@if($result)<div class="alert {{ $result['status']==='Valid' ? 'alert-success' : 'alert-warning' }} tw-mt-4" role="status"><strong>{{ $result['status'] }}</strong><p>{{ $result['message'] }}</p></div>
@if(isset($result['reference']))<dl class="photo-summary"><dt>Reference</dt><dd>{{ $result['reference'] }}</dd><dt>Activity</dt><dd>{{ $result['category'] }} &middot; {{ $result['activity'] }}</dd><dt>Valid window</dt><dd>{{ \Carbon\CarbonImmutable::parse($result['starts_at'],'UTC')->tz($result['timezone'])->format('d M Y H:i') }} &ndash; {{ \Carbon\CarbonImmutable::parse($result['ends_at'],'UTC')->tz($result['timezone'])->format('d M Y H:i') }} ({{ $result['timezone'] }})</dd><dt>Participants / crew limits</dt><dd>{{ $result['people'] }} / {{ $result['crew'] }}</dd><dt>Equipment limits</dt><dd>@forelse($result['equipment'] as $e){{ $e['name'] }} &times; {{ $e['quantity'] }} @empty None @endforelse</dd><dt>Verified at</dt><dd>{{ $result['checked_at'] }}</dd></dl>@foreach($result['venues'] as $venue)<h3 class="tw-font-bold">{{ $venue['name'] }}</h3><p>{{ $venue['rules'] }}</p>@endforeach @endif
@endif
@endcomponent</section>
@endsection
