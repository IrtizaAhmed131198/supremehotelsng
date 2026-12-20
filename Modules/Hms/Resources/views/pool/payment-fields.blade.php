<div class="row">
    <div class="col-sm-4 form-group"><label for="amount_{{ $action }}">Amount ({{ $booking->snapshot['currency']['code'] }})</label><input id="amount_{{ $action }}" name="amount" type="number" min="0.0001" step="0.0001" max="{{ \Modules\Hms\Services\PoolNativeBilling::decimal($maximum) }}" class="form-control" required></div>
    <div class="col-sm-4 form-group"><label for="method_{{ $action }}">Payment method</label><select id="method_{{ $action }}" name="method" class="form-control" required>@foreach($methods as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select></div>
    <div class="col-sm-4 form-group"><label for="account_{{ $action }}">Payment account</label><select id="account_{{ $action }}" name="account_id" class="form-control"><option value="">No account allocation</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select></div>
</div>
