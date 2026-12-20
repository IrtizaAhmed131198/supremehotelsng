@component('components.widget',['title'=>$label])
<form method="post" action="{{ route('hms.pool.safety.mutate',['facility'=>$facility->id,'action'=>$action]) }}">@csrf
    <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
    {{ $slot }}
    <div class="form-group"><label>Reason / findings / corrective notes<input class="form-control" name="reason" maxlength="3000" required></label></div>
    <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">{{ $label }}</button>
</form>
@endcomponent
