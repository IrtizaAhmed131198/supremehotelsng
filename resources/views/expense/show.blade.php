@extends('layouts.app')
@section('title', __('lang_v1.expense'))
@section('content')
<section class="content">
    @include('expense.partials.details')
    <a href="{{ action([\App\Http\Controllers\ExpenseController::class, 'index']) }}" class="btn btn-default">@lang('expense.all_expenses')</a>
</section>
@endsection
