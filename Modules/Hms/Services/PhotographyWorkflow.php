<?php
namespace Modules\Hms\Services;

use App\Business;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB, Validator};
use Modules\Hms\Entities\{HmsPhotographyBooking as Booking, HmsPhotographyPermit as Permit};

class PhotographyWorkflow extends PhotographyAccess
{
    public const PERMISSIONS=['approve'=>'hms.photography_approve','reject'=>'hms.photography_approve','approve_exemption'=>'hms.photography_waiver_approve',
        'check_in'=>'hms.photography_sessions','check_out'=>'hms.photography_sessions','no_show'=>'hms.photography_sessions',
        'extend'=>'hms.photography_extend','reschedule'=>'hms.photography_reschedule','cancel'=>'hms.photography_cancel','refund'=>'hms.photography_refund',
        'collect'=>'hms.photography_collect','issue'=>'hms.photography_permit',
        'suspend'=>'hms.photography_permit_manage','revoke'=>'hms.photography_permit_manage','resume'=>'hms.photography_permit_manage'];

    public function venueEligibility(Booking $b,$venues): ?string
    {
        $category=\Modules\Hms\Entities\HmsPhotographySetting::where('business_id',$b->business_id)->where('kind','category')->find($b->category_id);
        if(!$category || !$category->active)return 'Category is inactive.';
        foreach(PhotographyContract::snapshot($b)['lines'] as $line){
            $venue=$venues->firstWhere('id',$line['venue']['id']);
            if(!$venue || !$venue->active || $venue->config['state']==='prohibited')return 'Venue is inactive or prohibited.';
            if((int)$venue->location_id!==(int)$line['venue']['location_id'])return 'Venue accounting location requires reconciliation.';
            $c=$venue->config;
            if(!in_array((int)$b->category_id,$c['category_ids'],true))return 'Activity is no longer allowed at this venue.';
            foreach($b->equipment as $e)if(!in_array($e['name'],$c['equipment'],true))return 'Equipment is no longer allowed at this venue.';
            if(in_array($line['operating_date'],$c['blocked_dates'],true))return 'Venue is blocked for this booking date.';
            $start=Clock::parse($b->starts_at,'UTC')->tz($b->snapshot['timezone']);
            $end=Clock::parse($line['buffered_end'],'UTC')->tz($b->snapshot['timezone']);
            for($d=$start->startOfDay();$d<$end;$d=$d->addDay())if(in_array($d->toDateString(),$c['blocked_dates'],true))return 'Venue is blocked for this booking date.';
            $date=Clock::parse($line['operating_date'],$b->snapshot['timezone']);
            $open=Clock::parse($date->format('Y-m-d').' '.$c['opens'],$b->snapshot['timezone']);
            $close=Clock::parse($date->format('Y-m-d').' '.$c['closes'],$b->snapshot['timezone']);if($close<=$open)$close=$close->addDay();
            if(!in_array($open->isoWeekday(),$c['weekdays'],true) || $start<$open || $end>$close)return 'Booking is outside current venue operating hours.';
            if($b->people+$b->crew>$c['capacity'])return 'Party exceeds venue capacity.';
            // Current configuration may make an originally unrestricted booking restricted.
            if(($c['state']==='restricted' || $c['approval_required']) && !$b->approved_at && $b->status!=='pending_approval')return 'Current venue policy requires booking approval.';
        }
        return null;
    }

    public function guestEligibility(Booking $b): ?string
    {
        if($b->visitor_type!=='in_house')return null;
        $stay=$this->stays($b->business_id,$b->contact_id)->where('id',$b->stay_id)->first();
        if(!$stay)return 'The linked hotel stay is no longer checked in.';
        $zone=$b->snapshot['timezone'];
        if(empty($stay->hms_booking_arrival_date_time) || empty($stay->hms_booking_departure_date_time)
            || Clock::parse($b->starts_at,'UTC')<Clock::parse($stay->hms_booking_arrival_date_time,$zone)
            || Clock::parse($b->ends_at,'UTC')>Clock::parse($stay->hms_booking_departure_date_time,$zone))return 'Photography is outside the linked stay dates.';
        return null;
    }

    public function run($actor,$business,$id,array $input): array
    {
        $this->authorize($actor,$business);
        $action=$input['action'] ?? '';abort_unless(is_string($action) && isset(self::PERMISSIONS[$action]),422,'Choose a valid Photography action.');
        $this->authorize($actor,$business,self::PERMISSIONS[$action]);
        $v=Validator::make($input,['action'=>'required|string','operation_id'=>'required|uuid','version'=>'required|integer|min:1',
            'reason'=>'required|string|max:1000','amount'=>'nullable|numeric|gt:0|max:99999999999999|regex:/^\d+(\.\d{1,4})?$/',
            'method'=>'nullable|string|max:30','account_id'=>'nullable|integer|min:1','fee_id'=>'nullable|integer|min:1','original_payment_id'=>'nullable|integer|min:1',
            'people'=>'nullable|integer|between:1,10000','crew'=>'nullable|integer|between:0,10000','equipment'=>'sometimes|array|max:30',
            'equipment.*.name'=>'required|string|max:60|distinct','equipment.*.quantity'=>'required|integer|between:1,10000',
            'starts_at'=>'nullable|date_format:Y-m-d\TH:i','ends_at'=>'nullable|date_format:Y-m-d\TH:i','quote_token'=>'nullable|string|size:64'])->validate();
        abort_if(trim($v['reason'])==='',422,'Enter a reason for this operation.');
        $fingerprint=hash('sha256',json_encode([$id,$actor->id,collect($v)->except('operation_id')->map(fn($x)=>is_array($x) ? $x : (string)($x ?? ''))->sortKeys()->all()]));
        return DB::transaction(function()use($actor,$business,$id,$v,$fingerprint){
            Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $preview=$this->bookings($actor,$business)->findOrFail($id);
            $this->settings($actor,$business,'category')->whereKey($preview->category_id)->lockForUpdate()->firstOrFail();
            $ids=array_column(array_column($preview->snapshot['lines'],'venue'),'id');sort($ids);
            $venues=\Modules\Hms\Entities\HmsPhotographySetting::where('business_id',$business)->where('kind','venue')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($venues->count()===count($ids),404);
            if($preview->stay_id)DB::table('transactions')->where('business_id',$business)->where('id',$preview->stay_id)->lockForUpdate()->first();
            $b=$this->bookings($actor,$business)->lockForUpdate()->findOrFail($id);
            $prior=DB::table('hms_photography_operations')->where('business_id',$business)->where('operation_id',$v['operation_id'])->lockForUpdate()->first();
            if($prior){abort_unless(hash_equals($prior->fingerprint,$fingerprint),409,'Operation reference already used.');return json_decode($prior->result,true);}
            abort_unless($b->version===(int)$v['version'],409,'Booking changed. Reload before continuing.');
            $before=$b->toArray();$result=[];$billing=app(PhotographyBilling::class);
            switch($v['action']){
                case 'approve':
                    abort_unless($b->status==='pending_approval',422,'Only pending bookings require approval.');
                    abort_if($b->ends_at<=Clock::now('UTC')->format('Y-m-d H:i:s'),422,'Booking has expired.');
                    $problem=$this->venueEligibility($b,$venues) ?: $this->guestEligibility($b);abort_if($problem!==null,422,$problem ?? 'Booking is unavailable.');
                    foreach($b->snapshot['lines'] as $line)if($line['exemption'] && $line['exemption']['config']['approval_required'])
                    {
                        $this->authorize($actor,$business,'hms.photography_waiver_approve');
                        $b->exemption_approved_by=$actor->id;$b->exemption_approved_at=now();
                    }
                    $b->status='reserved';$b->approved_by=$actor->id;$b->approved_at=now();$result=['status'=>'reserved','approved_by'=>$actor->id];break;
                case 'approve_exemption':
                    abort_unless(in_array($b->status,['reserved','pending_approval']) && !$b->exemption_approved_at,422,'Exemption clearance is not pending.');
                    abort_unless(collect($b->snapshot['lines'])->contains(fn($line)=>!empty($line['exemption'])),422,'This booking has no configured guest exemption.');
                    $problem=$this->guestEligibility($b);abort_if($problem!==null,422,$problem ?? 'Guest exemption is unavailable.');
                    $b->exemption_approved_by=$actor->id;$b->exemption_approved_at=now();$result=['exemption_approved_by'=>$actor->id];break;
                case 'reject':
                    abort_unless($b->status==='pending_approval' && !$b->sale_id,422,'Only an unbilled pending approval may be rejected.');
                    $b->status='rejected';$result=['status'=>'rejected'];break;
                case 'collect':
                    abort_unless(in_array($b->status,['reserved','in_progress','completed','no_show']) && (!$b->snapshot['approval_required'] || $b->approved_at),422,'Approve the booking before collection.');
                    abort_unless(isset($v['amount']) && !empty($v['method']),422,'Enter payment amount and method.');
                    $money=$billing->balance($b,true);$amount=PhotographyBilling::units($v['amount']);
                    $fee=!empty($v['fee_id']) ? DB::table('hms_photography_fees')->where('business_id',$business)->where('booking_id',$b->id)->lockForUpdate()->find($v['fee_id']) : null;
                    abort_if(!empty($v['fee_id']) && !$fee,404);$principal=$fee ? $fee->amount : $b->total;$saleId=$fee ? $fee->sale_id : $b->sale_id;
                    $already=$saleId ? \App\TransactionPayment::where('business_id',$business)->where('transaction_id',$saleId)->get()->sum(fn($p)=>$p->is_return ? -PhotographyBilling::units($p->amount) : PhotographyBilling::units($p->amount)) : 0;
                    abort_unless($amount>0 && $amount<=$money['due'] && $amount<=PhotographyBilling::units($principal)-$already,422,'Payment exceeds the selected charge balance.');
                    $sale=$billing->bill($actor,$b,$venues,$fee);$payment=$billing->payment($actor,$sale,$v,PhotographyBilling::decimal($amount));
                    $result=['payment_id'=>$payment->id,'payment_ref'=>$payment->payment_ref_no,'amount'=>PhotographyBilling::decimal($amount),'method'=>$payment->method,'sale_id'=>$sale->id];break;
                case 'check_in': case 'check_out': case 'no_show':
                    $result=app(PhotographySessions::class)->run($actor,$b,$venues,$v);break;
                case 'extend': case 'reschedule':
                    $result=app(PhotographyAmendments::class)->apply($actor,$b,$venues,$v);break;
                case 'cancel':$result=app(PhotographyRefunds::class)->cancel($actor,$b,$v);break;
                case 'refund':$result=app(PhotographyRefunds::class)->refund($actor,$b,$v);break;
                default:
                    $result=app(PhotographyPermits::class)->mutate($actor,$b,$venues,$v);
            }
            $b->payment_status=$billing->balance($b,true)['status'];$b->version++;$b->save();
            $result+=['booking_id'=>$b->id,'version'=>$b->version];
            DB::table('hms_photography_operations')->insert(['business_id'=>$business,'booking_id'=>$b->id,'actor_id'=>$actor->id,
                'operation_id'=>$v['operation_id'],'fingerprint'=>$fingerprint,'action'=>$v['action'],'reason'=>$v['reason'],
                'result'=>json_encode($result),'created_at'=>now()]);
            $this->audit($actor,$business,$v['action'],['before'=>$before,'after'=>$b->toArray(),'reason'=>$v['reason'],'result'=>$result],null,$b->id);
            return $result;
        },3);
    }
}
