@php($inside=app(\Modules\Hms\Services\PoolReception::class)->present($attendances))
@component('components.widget',['title'=>'Reception & billing'])
<div class="row">
    @foreach(['Inside now'=>$inside,'Collected'=>\Modules\Hms\Services\PoolNativeBilling::decimal($money['paid']),'Balance due'=>\Modules\Hms\Services\PoolNativeBilling::decimal($money['due']),'Credit issued'=>\Modules\Hms\Services\PoolNativeBilling::decimal($money['credited']),'Refunded'=>\Modules\Hms\Services\PoolNativeBilling::decimal($money['refunded']),'Refund due'=>\Modules\Hms\Services\PoolNativeBilling::decimal($money['refund_due'])] as $label=>$value)<div class="col-sm-4 form-group"><strong>{{ $label }}</strong><div class="tw-text-lg">{{ $value }}</div></div>@endforeach
</div>
<p>Unpaid admission is allowed; the balance remains due. Partial admission is allowed. Actual exits release occupancy; session expiry never checks visitors out. Admission ends at the booked session end.</p>
@if($booking->sale_id)<p>Native sale #{{ $booking->sale_id }} · @if($roomCharged)<a href="{{ route('hms.guest-folio.show',$booking->stay_id) }}">Guest account</a>@endif</p>@endif
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Admission</th><th>Adults / children</th><th>Exited adults / children</th><th>Pass / wristband</th><th>Last exit</th></tr></thead><tbody>@forelse($attendances as $a)<tr><td>#{{ $a->id }} · {{ \Carbon\CarbonImmutable::parse($a->admitted_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M H:i') }} · Staff #{{ $a->admitted_by }}</td><td>{{ $a->adults }} / {{ $a->children }}</td><td>{{ $a->exited_adults }} / {{ $a->exited_children }}</td><td>{{ $a->pass_reference }}</td><td>{{ $a->last_exit_at ? \Carbon\CarbonImmutable::parse($a->last_exit_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M H:i') : 'Awaiting exit' }}</td></tr>@empty<tr><td colspan="5">No admissions recorded.</td></tr>@endforelse</tbody></table></div>
@endcomponent
<div class="print-hide">
@can('hms.pool_reception')
@if($booking->status==='reserved')
@component('hms::pool.action',['booking'=>$booking,'action'=>'admit','label'=>'Admit visitors'])
<p>Already admitted: {{ $attendances->sum('adults') }} adults / {{ $attendances->sum('children') }} children. Booked: {{ $booking->adults }} / {{ $booking->children }}. Previously exited visitors cannot be admitted again on the same reservation.</p>
<div class="row">@foreach(['adults'=>'Adults to admit','children'=>'Children to admit'] as $field=>$label)<div class="col-sm-6 form-group"><label for="admit_{{ $field }}">{{ $label }}</label><input id="admit_{{ $field }}" class="form-control" type="number" min="0" name="{{ $field }}" required></div>@endforeach</div>
<div class="form-group"><label for="pass_reference">Wristband / pass identifiers (optional)</label><input class="form-control" id="pass_reference" name="pass_reference" maxlength="100"></div>
@endcomponent
@endif
@if($inside>0)
@component('hms::pool.action',['booking'=>$booking,'action'=>'exit','label'=>'Record actual exit'])
<div class="form-group"><label for="attendance_id">Admission group</label><select id="attendance_id" name="attendance_id" class="form-control" required>@foreach($attendances as $a)@if($a->adults+$a->children>$a->exited_adults+$a->exited_children)<option value="{{ $a->id }}">#{{ $a->id }} · Inside: {{ $a->adults-$a->exited_adults }} adults / {{ $a->children-$a->exited_children }} children</option>@endif @endforeach</select></div>
<div class="row">@foreach(['adults'=>'Adults exiting','children'=>'Children exiting'] as $field=>$label)<div class="col-sm-6 form-group"><label for="exit_{{ $field }}">{{ $label }}</label><input id="exit_{{ $field }}" class="form-control" type="number" min="0" name="{{ $field }}" required></div>@endforeach</div>
@endcomponent
@endif
@if($booking->status==='reserved' && $inside===0 && $attendances->count())@component('hms::pool.action',['booking'=>$booking,'action'=>'complete','label'=>'Complete session'])<p>Close this session and release any unused reserved places. Outstanding debt remains collectible.</p>@endcomponent @endif
@if($booking->status==='reserved' && !$attendances->count())@component('hms::pool.action',['booking'=>$booking,'action'=>'no_show','label'=>'Mark no-show'])<p>Available after session end only. This action does not waive the quoted charge or refund money.</p>@endcomponent @endif
@endcan
@can('hms.pool_collect')@if($money['due']>0 && !$booking->credit_id)
@component('hms::pool.action',['booking'=>$booking,'action'=>'collect','label'=>'Collect payment'])
@include('hms::pool.payment-fields',['action'=>'collect','maximum'=>$money['due']])
@endcomponent
@endif @endcan
@can('hms.pool_room_charge')@if($booking->visitor_type==='in_house' && !$roomCharged && !$booking->credit_id && $money['due']>0 && in_array($booking->status,['reserved','completed']))
@component('hms::pool.action',['booking'=>$booking,'action'=>'room_charge','label'=>'Charge active guest account'])
<p>This links one native service sale to the active stay. Existing collections remain attached; the outstanding balance appears in the guest account.</p><div class="form-group"><label for="room_id">Room assigned to this stay</label><select id="room_id" name="room_id" class="form-control" required>@foreach($rooms as $room)<option value="{{ $room->id }}">{{ $room->room_number }}</option>@endforeach</select></div>
@endcomponent
@endif @endcan
@can('hms.pool_reschedule')@if($booking->status==='reserved' && !$attendances->count())
@component('components.widget',['title'=>'Choose replacement operating date'])<form method="get"><div class="form-group"><label for="reschedule_date">Operating date ({{ $booking->snapshot['timezone'] }})</label><input type="date" name="reschedule_date" id="reschedule_date" class="form-control" value="{{ $rescheduleDate }}" required></div><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Load replacement sessions</button></form>@endcomponent
@component('hms::pool.action',['booking'=>$booking,'action'=>'reschedule','label'=>'Reschedule reservation'])
<p>The original price and payments remain unchanged. Choose the same facility within the original rate's effective dates. Capacity and closures are rechecked.</p><input type="hidden" name="operating_date" value="{{ $rescheduleDate }}"><div class="form-group"><label for="new_slot">New session</label><select id="new_slot" name="slot" class="form-control" required>@foreach($newSlots as $slot)<option value="{{ $slot['key'] }}">{{ $slot['label'] }}</option>@endforeach</select></div>
@endcomponent
@endif @endcan
@can('hms.pool_cancel')@if($booking->status==='reserved' && !$attendances->count())
@component('hms::pool.action',['booking'=>$booking,'action'=>'cancel','label'=>'Cancel reservation'])
<div class="form-group"><label for="disposition">Charge disposition</label><select id="disposition" name="disposition" class="form-control" required><option value="">Choose explicitly</option><option value="keep_charge">Retain the full charge / balance</option><option value="full_credit">Waive unbilled quote / issue full native credit (requires credit permission if billed)</option></select></div><p>Refund money separately against its original receipt. No cancellation fee is invented.</p>
@endcomponent
@endif @endcan
@can('hms.pool_refund')@if($money['refund_due']>0 && $booking->credit_id)
@component('hms::pool.action',['booking'=>$booking,'action'=>'refund','label'=>'Approve & issue refund'])
<div class="form-group"><label for="original_payment_id">Original collection receipt</label><select id="original_payment_id" name="original_payment_id" class="form-control" required>@foreach($money['payments'] as $payment)@if($payment->transaction_id==$booking->sale_id && !$payment->is_return)<option value="{{ $payment->id }}">{{ $payment->payment_ref_no }} · {{ $payment->amount }}</option>@endif @endforeach</select></div>
@include('hms::pool.payment-fields',['action'=>'refund','maximum'=>$money['refund_due']])
@endcomponent
@endif @endcan
</div>
@component('components.widget',['title'=>'Operation history & receipts'])
<div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Action</th><th>Staff</th><th>Time</th><th>Reason</th><th>Receipt</th></tr></thead><tbody>@foreach($operations as $op)@php($detail=json_decode($op->result,true))<tr><td>{{ ucfirst(str_replace('_',' ',$op->action)) }}</td><td>#{{ $op->actor_id }}</td><td>{{ \Carbon\CarbonImmutable::parse($op->created_at,'UTC')->tz($booking->snapshot['timezone'])->format('d M H:i') }}</td><td>{{ $detail['reason'] }}</td><td>@if(in_array($op->action,['collect','refund']))<a href="{{ route('hms.pool.receipt',['booking'=>$booking->id,'operation'=>$op->id]) }}">{{ $detail['payment_ref'] }}</a>@else — @endif</td></tr>@endforeach</tbody></table></div>
@endcomponent
