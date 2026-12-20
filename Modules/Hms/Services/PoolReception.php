<?php
namespace Modules\Hms\Services;

use App\{Business,Transaction,TransactionPayment};
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Validator};
use Modules\Hms\Entities\HmsPoolBooking as Booking;

class PoolReception
{
    public const POLICY=['unpaid_admission'=>true,'partial_admission'=>true,'release_on_actual_exit'=>true,'admission_after_slot_end'=>false];
    public function __construct(private PoolService $pool,private PoolNativeBilling $billing) {}
    public const PERMISSIONS=['admit'=>'hms.pool_reception','exit'=>'hms.pool_reception','complete'=>'hms.pool_reception','no_show'=>'hms.pool_reception',
        'collect'=>'hms.pool_collect','room_charge'=>'hms.pool_room_charge','cancel'=>'hms.pool_cancel','refund'=>'hms.pool_refund','reschedule'=>'hms.pool_reschedule'];

    public function booking($actor,$business,$id,bool $lock=false): Booking
    {
        $facilities=$this->pool->facilities($actor,$business)->pluck('id');
        $q=Booking::where('business_id',$business)->whereIn('facility_id',$facilities);if($lock)$q->lockForUpdate();
        $b=$q->findOrFail($id);$this->pool->contacts($actor,$business)->whereKey($b->contact_id)->firstOrFail();return $b;
    }

    public function attendance($facility,bool $lock=false)
    {
        $q=DB::table('hms_pool_attendances')->where('facility_id',$facility);if($lock)$q->lockForUpdate();return $q->get();
    }
    public function present($rows): int {return (int)$rows->sum(fn($r)=>$r->adults+$r->children-$r->exited_adults-$r->exited_children);}

    public function run($actor,$business,$id,array $input): array
    {
        $v=Validator::make($input,[
            'action'=>'required|in:'.implode(',',array_keys(self::PERMISSIONS)),'operation_id'=>'required|uuid','version'=>'required|integer|min:1','reason'=>'required|string|max:1000',
            'adults'=>'nullable|integer|between:0,10000','children'=>'nullable|integer|between:0,10000','attendance_id'=>'nullable|integer',
            'pass_reference'=>'nullable|string|max:100','amount'=>'nullable|numeric|gt:0|max:10000000000000|regex:/^\d+(\.\d{1,4})?$/',
            'method'=>'nullable|string|max:30','account_id'=>'nullable|integer','room_id'=>'nullable|integer','original_payment_id'=>'nullable|integer',
            'disposition'=>'nullable|in:keep_charge,full_credit','operating_date'=>'nullable|date_format:Y-m-d','slot'=>'nullable|string|max:30',
        ])->validate();
        $this->pool->authorize($actor,$business,self::PERMISSIONS[$v['action']]);
        $fingerprint=hash('sha256',json_encode([$id,$actor->id,collect($v)->except('operation_id')->map(fn($value)=>(string)($value??''))->sortKeys()->all()]));
        // Same business lock/order as native guest settlement and online/offline sales.
        return DB::transaction(function()use($actor,$business,$id,$v,$fingerprint){
            Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $preview=$this->booking($actor,$business,$id);
            $f=$this->pool->facilities($actor,$business)->lockForUpdate()->findOrFail($preview->facility_id);
            if($preview->stay_id)DB::table('transactions')->where('business_id',$business)->where('id',$preview->stay_id)->lockForUpdate()->first();
            $b=$this->booking($actor,$business,$id,true);
            $prior=DB::table('hms_pool_operations')->where('business_id',$business)->where('operation_id',$v['operation_id'])->lockForUpdate()->first();
            if($prior){abort_unless(hash_equals($prior->fingerprint,$fingerprint),409,'Operation reference already used.');return json_decode($prior->result,true);}
            abort_unless($b->version===(int)$v['version'],409,'Reservation changed. Reload before continuing.');
            $before=$b->toArray();$result=[];$now=Clock::now('UTC')->format('Y-m-d H:i:s');
            $visits=$this->attendance($f->id,true);$own=$visits->where('booking_id',$b->id);
            $money=$this->billing->balance($b,true);
            switch($v['action']){
                case 'collect':
                    abort_unless(in_array($b->status,['reserved','completed','no_show']) || ($b->status==='cancelled' && !$b->credit_id),422,'This reservation is not collectible.');
                    abort_unless(!empty($v['method']) && isset($v['amount']),422,'Enter payment amount and method.');
                    $amount=PoolNativeBilling::units($v['amount']);abort_if($amount>$money['due'],422,'Payment exceeds the current outstanding balance.');
                    $sale=$this->billing->bill($actor,$f,$b);$p=$this->billing->payment($actor,$sale,$v,PoolNativeBilling::decimal($amount));
                    $result=['payment_id'=>$p->id,'payment_ref'=>$p->payment_ref_no,'amount'=>PoolNativeBilling::decimal($amount),'method'=>$p->method,'account_id'=>$p->account_id];break;
                case 'room_charge':
                    abort_unless(in_array($b->status,['reserved','completed']) && $b->visitor_type==='in_house' && !$b->credit_id && $money['due']>0 && !empty($v['room_id']),422,'Room charge requires an in-house balance and its assigned room.');
                    $sale=$this->billing->chargeStay($actor,$f,$b,(int)$v['room_id']);$result=['sale_id'=>$sale->id,'invoice_no'=>$sale->invoice_no,'stay_id'=>$b->stay_id,'room_id'=>$v['room_id']];break;
                case 'admit':
                    app(PoolSafety::class)->assertAdmission($f,$b->operating_date);
                    abort_unless($b->status==='reserved' && $f->active && $this->pool->locations($actor,$business)->whereKey($f->location_id)->exists(),422,'Reservation or facility is not active.');
                    abort_unless($b->starts_at<=$now && $now<$b->ends_at,422,'Admission is allowed only during the booked session, before its end.');
                    $adults=(int)($v['adults']??0);$children=(int)($v['children']??0);$people=$adults+$children;
                    abort_unless($people>0 && $adults+$own->sum('adults')<=$b->adults && $children+$own->sum('children')<=$b->children,422,'Admission exceeds the remaining booked adult/child counts. Re-entry is not a new admission.');
                    $closed=DB::table('hms_pool_closures')->where('facility_id',$f->id)->whereNull('released_at')->where('starts_at','<',$b->buffered_end)->where('ends_at','>',$now)->lockForUpdate()->first();abort_if($closed,422,'Facility is closed for this session.');
                    abort_if($this->present($visits)+$people>$f->capacity,422,'Actual occupancy, including overdue exits, would exceed facility capacity.');
                    $slot=['start'=>$now,'buffered_end'=>$b->buffered_end];
                    $capacity=$this->pool->availability($f,$slot,true);
                    abort_if($capacity['reserved']>min($f->capacity,$f->slot_capacity),422,'Reserved capacity needs reconciliation.');
                    // Honour other reservations as well as attendees who remain after their slot.
                    $expired=Booking::where('facility_id',$f->id)->where('buffered_end','<=',$now)->lockForUpdate()->pluck('id')->all();
                    $overdue=$visits->filter(fn($a)=>$a->booking_id!=$b->id && in_array($a->booking_id,$expired));
                    abort_if($capacity['reserved']+$this->present($overdue)>$f->capacity,422,'Overdue visitors must exit before reserved admissions can proceed.');
                    // User approved unpaid admission; create the native debt first for traceability.
                    if(PoolNativeBilling::units($b->total)>0)$this->billing->bill($actor,$f,$b);
                    $visit=DB::table('hms_pool_attendances')->insertGetId(['business_id'=>$business,'facility_id'=>$f->id,'booking_id'=>$b->id,'adults'=>$adults,'children'=>$children,
                        'pass_reference'=>$v['pass_reference']??null,'admitted_at'=>$now,'admitted_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
                    $result=['attendance_id'=>$visit,'adults'=>$adults,'children'=>$children,'admitted_at'=>$now,'policy'=>self::POLICY];break;
                case 'exit':
                    $visit=$own->firstWhere('id',(int)($v['attendance_id']??0));abort_unless($visit,422,'Choose an admission belonging to this reservation.');
                    $adults=(int)($v['adults']??0);$children=(int)($v['children']??0);
                    abort_unless($adults+$children>0 && $adults<=$visit->adults-$visit->exited_adults && $children<=$visit->children-$visit->exited_children,422,'Exit exceeds the visitors currently inside.');
                    DB::table('hms_pool_attendances')->where('id',$visit->id)->update(['exited_adults'=>$visit->exited_adults+$adults,'exited_children'=>$visit->exited_children+$children,'last_exit_at'=>$now,'last_exit_by'=>$actor->id,'updated_at'=>now()]);
                    $result=['attendance_id'=>$visit->id,'adults'=>$adults,'children'=>$children,'exited_at'=>$now];break;
                case 'complete':
                    abort_unless($b->status==='reserved' && $this->present($own)===0 && $own->count()>0,422,'Record actual exits for all admitted visitors before completing.');
                    $b->status='completed';$b->completed_at=$now;break;
                case 'no_show':
                    abort_unless($b->status==='reserved' && $own->isEmpty() && $now>=$b->ends_at,422,'No-show is available only after session end with no admissions.');
                    $b->status='no_show';break;
                case 'cancel':
                    abort_unless($b->status==='reserved' && $own->isEmpty() && !empty($v['disposition']),422,'Only an unadmitted reservation can be cancelled; select its charge disposition.');
                    if($v['disposition']==='keep_charge' && PoolNativeBilling::units($b->total)>0)$this->billing->bill($actor,$f,$b);
                    if($v['disposition']==='full_credit' && $b->sale_id){$this->pool->authorize($actor,$business,'hms.pool_refund');$credit=$this->billing->credit($actor,$b,$v['reason']);$result=['credit_id'=>$credit->id,'credit_ref'=>$credit->invoice_no];}
                    $b->status='cancelled';$result['disposition']=$v['disposition'];break;
                case 'refund':
                    abort_unless($b->credit_id && !empty($v['original_payment_id']) && isset($v['amount'],$v['method']),422,'Refund requires an existing credit, original payment and refund method.');
                    $amount=PoolNativeBilling::units($v['amount']);abort_if($amount>$money['refund_due'],422,'Refund exceeds the refundable balance.');
                    $original=TransactionPayment::where('business_id',$business)->where('transaction_id',$b->sale_id)->where('is_return',0)->lockForUpdate()->findOrFail($v['original_payment_id']);
                    // Native parent_id maintains the original collection/refund association.
                    $previous=TransactionPayment::where('parent_id',$original->id)->where('transaction_id',$b->credit_id)->lockForUpdate()->get()->sum(fn($p)=>PoolNativeBilling::units($p->amount));
                    abort_if($amount+$previous>PoolNativeBilling::units($original->amount),422,'Refund exceeds this original receipt.');
                    $credit=Transaction::whereKey($b->credit_id)->lockForUpdate()->firstOrFail();$p=$this->billing->payment($actor,$credit,$v,PoolNativeBilling::decimal($amount));
                    app(PoolPosting::class)->run(function()use($p,$original){$p->parent_id=$original->id;$p->save();});
                    $this->billing->reverseAccounting($actor,null,$original->id,null,$p->id,PoolNativeBilling::decimal($amount),'sell_return_payment');
                    $result=['payment_id'=>$p->id,'payment_ref'=>$p->payment_ref_no,'original_payment_id'=>$original->id,'amount'=>PoolNativeBilling::decimal($amount),'method'=>$p->method,'account_id'=>$p->account_id];break;
                case 'reschedule':
                    app(PoolSafety::class)->assertNoHold($f->id,true);
                    abort_unless($b->status==='reserved' && $own->isEmpty() && !empty($v['operating_date']) && !empty($v['slot']),422,'Reschedule requires an unadmitted reservation and a new session.');
                    $rate=$b->snapshot['rate'];abort_unless($rate['effective_from']<=$v['operating_date'] && $v['operating_date']<=$rate['effective_to'],422,'The original rate does not cover this date.');
                    $slot=collect($this->pool->slots($f,$v['operating_date']))->firstWhere('key',$v['slot']);
                    abort_unless($slot && $slot['start']>$now && $f->active && $this->pool->locations($actor,$business)->whereKey($f->location_id)->exists(),422,'Select an active future session.');
                    abort_if($b->starts_at===$slot['start'],422,'Select a different session.');
                    $a=$this->pool->availability($f,$slot,true,$b->id);abort_if($a['closed'] || $a['remaining']<$b->people,422,'The replacement session is closed or full.');
                    $b->operating_date=$v['operating_date'];$b->starts_at=$slot['start'];$b->ends_at=$slot['end'];$b->buffered_end=$slot['buffered_end'];
                    $result=['previous_session'=>[$before['operating_date'],$before['starts_at'],$before['ends_at']],'new_session'=>[$b->operating_date,$b->starts_at,$b->ends_at],'price_preserved'=>$b->total];break;
            }
            $b->version++;$b->save();$money=$this->billing->balance($b,true);
            $b->payment_status=$this->billing->status($b,$money);$b->save();
            $result+=['booking_id'=>$b->id,'action'=>$v['action'],'reason'=>$v['reason'],'actor_id'=>$actor->id,'version'=>$b->version,'created_at'=>$now];
            $op=DB::table('hms_pool_operations')->insertGetId(['business_id'=>$business,'facility_id'=>$f->id,'booking_id'=>$b->id,'actor_id'=>$actor->id,'operation_id'=>$v['operation_id'],'action'=>$v['action'],'fingerprint'=>$fingerprint,'result'=>json_encode($result),'created_at'=>$now]);
            DB::table('hms_pool_audits')->insert(['business_id'=>$business,'facility_id'=>$f->id,'actor_id'=>$actor->id,'action'=>$v['action'],'details'=>json_encode(['operation_id'=>$op,'before'=>$before,'result'=>$result]),'created_at'=>now()]);
            app(PoolAlerts::class)->record($business,$f->id,'booking',$b->id,$b->version,$v['action'],$b->reference);
            return $result;
        },3);
    }
}
