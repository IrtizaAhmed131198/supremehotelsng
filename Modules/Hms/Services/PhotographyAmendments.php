<?php
namespace Modules\Hms\Services;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Validator};
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

class PhotographyAmendments extends PhotographyAccess
{
    public function quote($actor,$business,$b,array $input,bool $locked=false): array
    {
        $v=Validator::make($input,['kind'=>'required|in:extend,reschedule','starts_at'=>'required|date_format:Y-m-d\TH:i','ends_at'=>'required|date_format:Y-m-d\TH:i|after:starts_at'])->validate();
        $this->authorize($actor,$business,$v['kind']==='extend' ? 'hms.photography_extend' : 'hms.photography_reschedule');
        $zone=$b->snapshot['timezone'];$start=Clock::parse($v['starts_at'],$zone)->utc();$end=Clock::parse($v['ends_at'],$zone)->utc();$now=Clock::now('UTC');
        abort_unless(in_array($b->status,['reserved','in_progress']),422,'Only an approved reservation or open session can be amended.');
        if($v['kind']==='extend')abort_unless($start->format('Y-m-d H:i:s')===$b->starts_at && $end->format('Y-m-d H:i:s')>$b->ends_at && $now<Clock::parse($b->ends_at,'UTC'),422,'Extend before the current end; keep the original start.');
        else abort_unless($b->status==='reserved' && $now<Clock::parse($b->starts_at,'UTC') && $start>$now
            && !DB::table('hms_photography_sessions')->where('booking_id',$b->id)->exists(),422,'Reschedule only before the booked start and actual check-in.');
        $p=Permit::where('booking_id',$b->id)->first();abort_if($p && $p->state!=='active',422,'Resolve the permit suspension/revocation before changing its time.');
        $data=PhotographyContract::snapshot($b)['input'];$data['starts_at']=$v['starts_at'];$data['ends_at']=$v['ends_at'];
        $quote=app(PhotographyBooking::class)->quote($actor,$business,$data,$locked,$b);
        abort_unless((int)$quote['snapshot']['currency']['id']===(int)$b->snapshot['currency']['id'] && $quote['snapshot']['timezone']===$b->snapshot['timezone'],422,'Business currency/timezone changed. Reconcile the original contract before amending.');
        $old=PhotographyBilling::units($b->current_total ?? $b->total);
        $new=PhotographyBilling::units($quote['snapshot']['total']);$agreed=max($old,$new);$difference=$agreed-$old;
        $out=['kind'=>$v['kind'],'contract'=>$quote['snapshot'],'previous_total'=>PhotographyBilling::decimal($old),'new_quote'=>PhotographyBilling::decimal($new),
            'agreed_total'=>PhotographyBilling::decimal($agreed),'difference'=>PhotographyBilling::decimal($difference),'version'=>$b->version];
        $out['token']=hash('sha256',json_encode($out));return $out;
    }
    public function apply($actor,$b,$venues,array $v): array
    {
        $this->authorize($actor,$b->business_id,'hms.photography_approve');
        $q=$this->quote($actor,$b->business_id,$b,['kind'=>$v['action'],'starts_at'=>$v['starts_at'] ?? '', 'ends_at'=>$v['ends_at'] ?? ''],true);
        abort_unless(isset($v['quote_token']) && hash_equals($q['token'],$v['quote_token']),409,'The amendment quote changed. Review it again.');
        $contract=$q['contract'];$before=['starts_at'=>$b->starts_at,'ends_at'=>$b->ends_at,'current_total'=>$b->current_total ?? $b->total,'contract'=>PhotographyContract::snapshot($b)];
        foreach($contract['lines'] as $line)if($line['exemption'] && ($line['exemption']['config']['approval_required'] || PhotographyBilling::units($q['agreed_total'])===0)){
            $this->authorize($actor,$b->business_id,'hms.photography_waiver_approve');$b->exemption_approved_by=$actor->id;$b->exemption_approved_at=now();
        }
        $delta=PhotographyBilling::units($q['difference']);$result=[];
        if($delta>0){
            $this->authorize($actor,$b->business_id,'hms.photography_collect');abort_unless(!empty($v['method']),422,'Choose a payment method for the full price difference.');
            $priced=array_values(array_filter($contract['lines'],fn($line)=>PhotographyBilling::units($line['total'])>0));
            $remaining=$delta;$den=array_sum(array_map(fn($l)=>PhotographyBilling::units($l['total']),$priced));$lines=[];
            foreach($priced as $i=>$line){
                $gross=PhotographyBilling::units($line['total']);$allocation=$i===count($priced)-1 ? $remaining : PhotographyContract::ratio($delta,$gross,$den);$remaining-=$allocation;
                $tax=$gross ? PhotographyContract::ratio($allocation,PhotographyBilling::units($line['tax']),$gross) : 0;
                $service=$gross ? PhotographyContract::ratio($allocation,PhotographyBilling::units($line['service']),$gross) : 0;
                $line['base']=PhotographyBilling::decimal($allocation-$tax-$service);$line['extras']=$line['waiver']='0.0000';$line['exemption']=null;
                $line['service']=PhotographyBilling::decimal($service);$line['tax']=PhotographyBilling::decimal($tax);$line['total']=PhotographyBilling::decimal($allocation);$lines[]=$line;
            }
            $fee=app(PhotographySessions::class)->fee($actor,$b,$v['action'],$lines,['quote'=>$q]);$billing=app(PhotographyBilling::class);
            $sale=$billing->bill($actor,$b,$venues,$fee);$p=$billing->payment($actor,$sale,$v,$q['difference']);
            $result=['payment_id'=>$p->id,'payment_ref'=>$p->payment_ref_no,'amount'=>$q['difference'],'method'=>$p->method,'sale_id'=>$sale->id,'fee_id'=>$fee->id];
        }
        $b->starts_at=Clock::parse($contract['input']['starts_at'],$contract['timezone'])->utc()->format('Y-m-d H:i:s');
        $b->ends_at=Clock::parse($contract['input']['ends_at'],$contract['timezone'])->utc()->format('Y-m-d H:i:s');$b->operating_date=substr($contract['input']['starts_at'],0,10);
        $b->current_total=$q['agreed_total'];$b->operational_snapshot=$contract;$b->approved_by=$actor->id;$b->approved_at=now();
        foreach($contract['lines'] as $line)DB::table('hms_photography_booking_venues')->where('booking_id',$b->id)->where('venue_id',$line['venue']['id'])->update(['starts_at'=>$b->starts_at,'buffered_end'=>$line['buffered_end']]);
        $p=Permit::where('booking_id',$b->id)->lockForUpdate()->first();if($p){$old=$p->toArray();$snapshot=$p->snapshot;$snapshot['starts_at']=$b->starts_at;$snapshot['ends_at']=$b->ends_at;
            $snapshot['approved_by']=$actor->id;$snapshot['exemption_approved_by']=$b->exemption_approved_by;$snapshot['payment_clearance']=PhotographyBilling::units($q['agreed_total'])>0 ? 'fully_paid' : 'approved_full_exemption';
            $snapshot['venues']=array_map(fn($l)=>['id'=>$l['venue']['id'],'name'=>$l['venue']['name'],'rules'=>$l['venue']['config']['rules']],$contract['lines']);
            $p->snapshot=$snapshot;$p->version++;$p->save();$this->audit($actor,$b->business_id,'permit_amended',['before'=>$old,'after'=>$p->toArray(),'reason'=>$v['reason']],null,$b->id);
        }
        DB::table('hms_photography_amendments')->insert(['business_id'=>$b->business_id,'booking_id'=>$b->id,'kind'=>$v['action'],'before'=>json_encode($before),
            'after'=>json_encode($q),'approved_by'=>$actor->id,'reason'=>$v['reason'],'created_at'=>now(),'updated_at'=>now()]);
        return $result+['current_total'=>$q['agreed_total'],'difference'=>$q['difference'],'ends_at'=>$b->ends_at];
    }
}
