@component('components.widget',['title'=>$label])
<form method="post" action="{{ route('hms.pool.operate',$booking->id) }}">@csrf
    <input type="hidden" name="action" value="{{ $action }}"><input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $booking->version }}">
    {{ $slot }}
    <div class="form-group"><label for="reason_{{ $action }}">Reason / attendant notes</label><input class="form-control" id="reason_{{ $action }}" name="reason" maxlength="1000" required></div>
    <button class="tw-dw-btn tw-bg-gradient-to-r tw-from-indigo-600 tw-to-blue-500 tw-font-bold tw-text-white tw-border-none tw-rounded-full">{{ $label }}</button>
</form>
@endcomponent
