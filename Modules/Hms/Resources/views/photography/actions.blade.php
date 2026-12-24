@component('components.widget',['title'=>'Approvals, payments & permit'])
    <dl class="photo-summary"><dt>Booking state</dt><dd>{{ ucwords(str_replace('_',' ',$booking->status)) }}</dd><dt>Payment state</dt><dd>{{ ucfirst($money['status']) }}</dd><dt>Collected</dt><dd>{{ $booking->snapshot['currency']['code'] }} {{ \Modules\Hms\Services\PhotographyBilling::decimal($money['paid']) }}</dd><dt>Balance due</dt><dd>{{ \Modules\Hms\Services\PhotographyBilling::decimal($money['due']) }}</dd></dl>
    <p>Permits require full payment or an authorised full guest exemption. A deposit or partial payment does not authorise entry.</p>
    @if($booking->approved_at)<p>Booking approved by staff #{{ $booking->approved_by }} at {{ $booking->approved_at }}.</p>@endif
    @if($booking->exemption_approved_at)<p>Guest exemption approved by staff #{{ $booking->exemption_approved_by }} at {{ $booking->exemption_approved_at }}.</p>@endif
    @if($permit)<p><strong>Permit {{ $permit->reference }}</strong> &middot; {{ ucfirst($permit->state) }}</p><div class="photo-toolbar">@can('hms.photography_permit')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.permit',$booking->id) }}">View / Print Permit</a>@endcan @can('hms.photography_verify')<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.verify',['reference'=>$permit->reference]) }}">Verify Permit</a>@endcan</div>@endif
    @php
        $hasWaiver=collect($booking->snapshot['lines'])->contains(fn($line)=>!empty($line['exemption']));
        $actions=[
            'approve'=>['Approve Booking',$booking->status==='pending_approval'],
            'reject'=>['Reject Booking',$booking->status==='pending_approval'],
            'approve_exemption'=>['Approve Guest Exemption',$hasWaiver && !$booking->exemption_approved_at && in_array($booking->status,['reserved','pending_approval'])],
            'collect'=>['Collect Payment',in_array($booking->status,['reserved','in_progress','completed','no_show']) && $money['due']>0],
            'issue'=>['Issue Permit',$booking->status==='reserved' && !$permit],
            'suspend'=>['Suspend Permit',$permit && $permit->state==='active'],
            'resume'=>['Resume Permit',$permit && $permit->state==='suspended'],
            'revoke'=>['Revoke Permit',$permit && in_array($permit->state,['active','suspended'])],
        ];
    @endphp
    <div class="row">@foreach($actions as $action=>[$label,$visible])
    @if($visible && auth()->user()->can(\Modules\Hms\Services\PhotographyWorkflow::PERMISSIONS[$action]))
        <div class="col-sm-6"><details class="photo-action"><summary>{{ $label }}</summary>
        <form method="post" action="{{ route('hms.photography.operate',$booking->id) }}">@csrf
            <input type="hidden" name="action" value="{{ $action }}"><input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $booking->version }}">
            @if($action==='collect')
                <div class="form-group"><label for="charge_id">Charge to collect</label><select class="form-control" id="charge_id" name="fee_id">
                @php $basePaid=$money['payments']->where('transaction_id',$booking->sale_id)->sum(fn($p)=>$p->is_return ? -\Modules\Hms\Services\PhotographyBilling::units($p->amount) : \Modules\Hms\Services\PhotographyBilling::units($p->amount)); $baseDue=\Modules\Hms\Services\PhotographyBilling::units($booking->total)-$basePaid; @endphp
                <option value="" @disabled($baseDue<=0)>Original booking — due {{ \Modules\Hms\Services\PhotographyBilling::decimal(max(0,$baseDue)) }}</option>
                @foreach($fees as $fee)@php $paid=$fee->sale_id ? $money['payments']->where('transaction_id',$fee->sale_id)->sum(fn($p)=>\Modules\Hms\Services\PhotographyBilling::units($p->amount)) : 0; $due=\Modules\Hms\Services\PhotographyBilling::units($fee->amount)-$paid; @endphp<option value="{{ $fee->id }}" @disabled($due<=0 || $fee->credit_id)>{{ ucfirst($fee->kind) }} — due {{ \Modules\Hms\Services\PhotographyBilling::decimal(max(0,$due)) }}</option>@endforeach</select></div>
                <div class="form-group"><label for="payment_amount">Amount</label><input class="form-control" id="payment_amount" name="amount" type="number" min="0.0001" max="{{ \Modules\Hms\Services\PhotographyBilling::decimal($money['due']) }}" step="0.0001" required></div>
                <div class="form-group"><label for="payment_method">Payment method</label><select class="form-control" id="payment_method" name="method" required><option value="">Choose method</option>@foreach($methods as $key=>$value)<option value="{{ $key }}">{{ $value }}</option>@endforeach</select></div>
                <div class="form-group"><label for="payment_account">Payment account (optional)</label><select class="form-control" id="payment_account" name="account_id"><option value="">No account selected</option>@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></div>
            @endif
            <div class="form-group"><label for="reason_{{ $action }}">{{ $action==='reject' ? 'Rejection reason' : 'Reason / notes' }}</label><input class="form-control" id="reason_{{ $action }}" name="reason" required maxlength="1000"></div>
            <button class="tw-dw-btn tw-dw-btn-primary tw-rounded-full">{{ $label }}</button>
        </form></details></div>
    @endif @endforeach</div>
    @canany(['hms.photography_collect','hms.photography_refund'])<h3 class="tw-font-bold">Payment / refund receipts</h3><ul>@foreach($operations as $op)@php $result=json_decode($op->result,true); @endphp@if(isset($result['payment_id']) && auth()->user()->can($op->action==='refund' ? 'hms.photography_refund' : 'hms.photography_collect'))<li><a href="{{ route('hms.photography.receipt',[$booking->id,$op->operation_id]) }}">{{ $result['payment_ref'] }} &middot; {{ $result['amount'] }} &middot; {{ $op->created_at }} @if($op->action==='refund') (Refund) @endif</a></li>@endif @endforeach</ul>@endcanany
@endcomponent
