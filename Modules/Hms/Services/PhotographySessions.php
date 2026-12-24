<?php
namespace Modules\Hms\Services;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

class PhotographySessions
{
    public function fee($actor,$b,string $kind,array $lines,array $details=[]): ?object
    {
        $amount=array_sum(array_map(fn($line)=>PhotographyBilling::units($line['total']),$lines));if(!$amount)return null;
        abort_if($amount>999999999999999999,422,'The additional charge exceeds the supported amount.');
        $id=DB::table('hms_photography_fees')->insertGetId(['business_id'=>$b->business_id,'booking_id'=>$b->id,'kind'=>$kind,
            'amount'=>PhotographyBilling::decimal($amount),'snapshot'=>json_encode(['lines'=>$lines]+$details),'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('hms_photography_fees')->find($id);
    }
    private function percent(int $amount,$percent): int
    {
        $rate=PhotographyBilling::units($percent);return intdiv($amount,1000000)*$rate+intdiv(($amount%1000000)*$rate+500000,1000000);
    }
    public function overtime($b,string $exit): array
    {
        $contract=PhotographyContract::snapshot($b);$seconds=max(0,Clock::parse($b->ends_at,'UTC')->diffInSeconds(Clock::parse($exit,'UTC'),false));$lines=[];$detail=[];
        foreach($contract['lines'] as $line){
            $r=$line['rate']['config'];$charged=max(0,$seconds-(int)$r['grace_minutes']*60);
            // Charge every elapsed second proportionally (not rounded-up hours or
            // whole minutes), equivalent to the agreed proportional minute policy.
            $raw=PhotographyBilling::units($r['overtime_hour_price']);$base=intdiv($raw,3600)*$charged+intdiv(($raw%3600)*$charged+1800,3600);
            $service=$this->percent($base,$r['service_percent']);$tax=$this->percent($base+$service,$line['tax_percent']);
            $detail[]=['venue_id'=>$line['venue']['id'],'elapsed_seconds'=>$seconds,'chargeable_seconds'=>$charged,'grace_minutes'=>(int)$r['grace_minutes'],'hourly_rate'=>$r['overtime_hour_price']];
            $line['base']=PhotographyBilling::decimal($base);$line['extras']=$line['waiver']='0.0000';$line['exemption']=null;
            $line['service']=PhotographyBilling::decimal($service);$line['tax']=PhotographyBilling::decimal($tax);$line['total']=PhotographyBilling::decimal($base+$service+$tax);$lines[]=$line;
        }
        return ['lines'=>$lines,'detail'=>$detail,'actual_exit'=>$exit,'policy'=>'proportional_minutes_after_saved_grace_no_exemption'];
    }
    public function run($actor,$b,$venues,array $v): array
    {
        $session=DB::table('hms_photography_sessions')->where('business_id',$b->business_id)->where('booking_id',$b->id)->lockForUpdate()->first();
        $now=Clock::now('UTC')->format('Y-m-d H:i:s');
        if($v['action']==='check_in'){
            abort_unless(!$session && $b->status==='reserved',422,'This booking already has a session or is not reserved.');
            $p=Permit::where('business_id',$b->business_id)->where('booking_id',$b->id)->lockForUpdate()->firstOrFail();
            $verification=app(PhotographyPermits::class)->verify($actor,$b->business_id,$p->reference);
            abort_unless($verification['status']==='Valid',422,'A currently valid fully cleared permit is required.');
            $people=(int)($v['people'] ?? 0);$crew=(int)($v['crew'] ?? 0);
            abort_unless($people>0 && $people<=$b->people && $crew<=$b->crew,422,'Actual participants/crew exceed the permit limits.');
            $equipment=$v['equipment'] ?? [];$limits=collect($b->equipment)->keyBy('name');
            foreach($equipment as $e)abort_unless(isset($limits[$e['name']]) && (int)$e['quantity']<=(int)$limits[$e['name']]['quantity'],422,'Actual equipment exceeds the permit limits.');
            foreach($venues as $venue){$available=app(PhotographyBooking::class)->availability($venue,$now,$b->ends_at,true,$b->id);abort_if($available['remaining']<$b->people+$b->crew,422,'Other reservations or overdue sessions consume the available venue capacity.');}
            $id=DB::table('hms_photography_sessions')->insertGetId(['business_id'=>$b->business_id,'booking_id'=>$b->id,'people'=>$people,'crew'=>$crew,
                'equipment'=>json_encode($equipment),'started_at'=>$now,'started_by'=>$actor->id,'contract'=>json_encode(PhotographyContract::snapshot($b)),'created_at'=>now(),'updated_at'=>now()]);
            $b->status='in_progress';return ['session_id'=>$id,'started_at'=>$now];
        }
        if($v['action']==='no_show'){
            abort_unless(!$session && $b->status==='reserved' && $now>=$b->ends_at,422,'No-show is available only after the booked window without check-in.');
            $b->status='no_show';return ['status'=>'no_show'];
        }
        abort_unless($session && !$session->ended_at && $b->status==='in_progress',422,'No open session to check out.');
        abort_unless($now>=$session->started_at,422,'Server time is before the recorded entry; reconcile the clock before checkout.');
        $calculation=$this->overtime($b,$now);$fee=$this->fee($actor,$b,'overtime',$calculation['lines'],$calculation);
        DB::table('hms_photography_sessions')->where('id',$session->id)->update(['ended_at'=>$now,'ended_by'=>$actor->id,'exit_calculation'=>json_encode($calculation),'updated_at'=>now()]);
        foreach($venues as $venue)DB::table('hms_photography_booking_venues')->where('booking_id',$b->id)->where('venue_id',$venue->id)->update(['buffered_end'=>Clock::parse($now,'UTC')->addMinutes($venue->config['buffer_minutes'])->format('Y-m-d H:i:s')]);
        $b->status='completed';return ['session_id'=>$session->id,'ended_at'=>$now,'overtime_fee_id'=>$fee?->id,'overtime'=>$fee ? PhotographyBilling::decimal(PhotographyBilling::units($fee->amount)) : '0.0000'];
    }
}
