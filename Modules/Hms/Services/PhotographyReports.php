<?php
namespace Modules\Hms\Services;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Validator};
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;
use App\{Transaction,TransactionPayment};

class PhotographyReports extends PhotographyAccess
{
    public const TYPES=['bookings'=>'Bookings / no-shows','sessions'=>'Session attendance','overtime'=>'Overtime charges','financial'=>'Billed / due / refunds',
        'payments'=>'Collections / refunds by payment date','revenue'=>'Category / venue revenue','mobile'=>'Mobile photography revenue',
        'exemptions'=>'Guest exemptions / approvers','permits'=>'Permits','incidents'=>'Private incidents','staff'=>'Staff activity'];
    public function data($actor,$business,array $input): array
    {
        $this->authorize($actor,$business,'hms.photography_reports');
        $zone=$this->timezone($business);$today=Clock::now($zone);
        $f=Validator::make($input+['report'=>'bookings','from'=>$today->startOfMonth()->toDateString(),'to'=>$today->toDateString()],
            ['report'=>'required|in:'.implode(',',array_keys(self::TYPES)),'from'=>'required|date_format:Y-m-d','to'=>'required|date_format:Y-m-d|after_or_equal:from',
                'venue_id'=>'nullable|integer|min:1','category_id'=>'nullable|integer|min:1','location_id'=>'nullable|integer|min:1',
                'visitor_type'=>'nullable|in:external,in_house','status'=>'nullable|in:pending_approval,reserved,in_progress,completed,no_show,rejected,cancelled'])->validate();
        abort_if(Clock::parse($f['from'])->diffInDays(Clock::parse($f['to']))>365,422,'Choose a report period of at most 366 days.');
        if(in_array($f['report'],['financial','payments','overtime','revenue','mobile']))$this->authorize($actor,$business,'hms.photography_financial_reports');
        if($f['report']==='incidents')$this->authorize($actor,$business,'hms.photography_incidents');
        $venueScope=app(PhotographyIncidents::class)->venues($actor,$business);
        if(!empty($f['venue_id']))(clone $venueScope)->findOrFail($f['venue_id']);
        if(!empty($f['category_id']))$this->settings($actor,$business,'category')->findOrFail($f['category_id']);
        if(!empty($f['location_id']))abort_unless((clone $venueScope)->where('location_id',$f['location_id'])->exists(),404);
        return DB::transaction(function()use($actor,$business,$f,$zone,$venueScope){
            $headers=[];$rows=[];$notes='Booking-date cohort; balances and permit/session states are current at generation. Quotes are not duplicate revenue.';
            $fromUtc=Clock::parse($f['from'],$zone)->startOfDay()->utc()->format('Y-m-d H:i:s');$toUtc=Clock::parse($f['to'],$zone)->endOfDay()->utc()->format('Y-m-d H:i:s');
            if($f['report']==='incidents'){
                $q=app(PhotographyIncidents::class)->records($actor,$business)->whereBetween('occurred_at',[$fromUtc,$toUtc]);
                if(!empty($f['venue_id']))$q->where('venue_id',$f['venue_id']);if(!empty($f['location_id']))$q->whereIn('venue_id',(clone $venueScope)->where('location_id',$f['location_id'])->select('id'));
                if(!empty($f['category_id']) || !empty($f['visitor_type']) || !empty($f['status']))$q->whereIn('booking_id',$this->filtered($actor,$business,$f)->select('id'));
                $records=$q->orderBy('occurred_at')->limit(10001)->get();$headers=['Incident','Venue','Booking','Occurred at (UTC)','Category','State','Description','Evidence notes','Resolution','Reported by','Resolved by'];
                foreach($records as $r)$rows[]=[$r->id,$r->venue_id,$r->booking_id ?: 'Unlinked',$r->occurred_at,$r->category,$r->state,$r->description,$r->evidence_note,$r->resolution,$r->reported_by,$r->resolved_by];
                $notes='Incident-occurrence period. Booking filters exclude unlinked incidents. Private incident permission and current venue/customer access apply.';
            }else{
                $q=$this->filtered($actor,$business,$f);
                if(in_array($f['report'],['bookings','financial','revenue','mobile','exemptions','permits']))$q->whereBetween('operating_date',[$f['from'],$f['to']]);
                if($f['report']==='sessions')$q->whereIn('id',DB::table('hms_photography_sessions')->where('business_id',$business)->whereBetween('started_at',[$fromUtc,$toUtc])->select('booking_id'));
                if($f['report']==='overtime')$q->whereIn('id',DB::table('hms_photography_sessions')->where('business_id',$business)->whereBetween('ended_at',[$fromUtc,$toUtc])->select('booking_id'));
                if($f['report']==='staff')$q->whereIn('id',DB::table('hms_photography_operations')->where('business_id',$business)->whereBetween('created_at',[$f['from'].' 00:00:00',$f['to'].' 23:59:59'])->select('booking_id'));
                if($f['report']==='payments'){
                    $parents=DB::table('transaction_payments as p')->join('transactions as t','t.id','=','p.transaction_id')->where('p.business_id',$business)->where('t.business_id',$business)->where('t.source','hms_photography')
                        ->whereBetween('p.paid_on',[$f['from'].' 00:00:00',$f['to'].' 23:59:59'])->selectRaw('COALESCE(t.return_parent_id,t.id)');
                    $q->where(fn($q)=>$q->whereIn('sale_id',clone $parents)->orWhereIn('id',DB::table('hms_photography_fees')->where('business_id',$business)->whereIn('sale_id',clone $parents)->select('booking_id')));
                }
                $bookings=$q->orderBy('id')->limit(2001)->get();abort_if($bookings->count()>2000,422,'Narrow the filters; this run is limited to 2,000 bookings.');$ids=$bookings->pluck('id');
                $fees=DB::table('hms_photography_fees')->where('business_id',$business)->whereIn('booking_id',$ids)->orderBy('id')->limit(10001)->get();abort_if($fees->count()>10000,422,'Narrow the charge history for this report.');
                if($f['report']==='bookings'){
                    $headers=['Booking','Category','Guest type','State','Current date','Start (UTC)','End (UTC)','People','Crew','Original quote','Agreed quote','Currency'];
                    foreach($bookings as $b)$rows[]=[$b->reference,$b->snapshot['category']['name'],$b->visitor_type,$b->status,$b->operating_date,$b->starts_at,$b->ends_at,$b->people,$b->crew,$b->total,$b->current_total ?? $b->total,$b->snapshot['currency']['code']];
                }elseif($f['report']==='sessions'){
                    $headers=['Booking','Started (UTC)','Actual exit (UTC)','Participants','Crew','Actual equipment','Recorded by'];
                    foreach(DB::table('hms_photography_sessions')->where('business_id',$business)->whereIn('booking_id',$ids)->whereBetween('started_at',[$fromUtc,$toUtc])->get() as $s)$rows[]=['PHOTO-'.$s->booking_id,$s->started_at,$s->ended_at ?: 'Still present',$s->people,$s->crew,$s->equipment,$s->started_by];
                    $notes='Actual session-start period. Still-present status is current at generation; scheduled expiry is never treated as an exit.';
                }elseif($f['report']==='overtime'){
                    $headers=['Booking','Actual exit (UTC)','Chargeable seconds by venue','Quoted overtime','Billed invoice','Currency'];
                    foreach($fees->where('kind','overtime') as $fee){$detail=json_decode($fee->snapshot,true);if(($detail['actual_exit'] ?? '')<$fromUtc || ($detail['actual_exit'] ?? '')>$toUtc)continue;
                        $b=$bookings->firstWhere('id',$fee->booking_id);$rows[]=[$b->reference,$detail['actual_exit'],json_encode($detail['detail']),$fee->amount,$fee->sale_id ?: 'Unbilled',$b->snapshot['currency']['code']];}
                    $notes='Actual-exit period. Overtime uses saved grace/rates, proportional elapsed minutes, no guest waiver. Unbilled charges are labelled.';
                }elseif($f['report']==='financial'){
                    $headers=['Booking','Currency','Quoted charges','Native billed','Native credits','Net billed','Collected','Refunded','Due','Refund due'];
                    foreach($bookings as $b){$m=app(PhotographyBilling::class)->balance($b);$rows[]=array_merge([$b->reference,$b->snapshot['currency']['code']],array_map(fn($key)=>PhotographyBilling::decimal($m[$key]),['gross','billed','credited']),[PhotographyBilling::decimal($m['billed']-$m['credited'])],array_map(fn($key)=>PhotographyBilling::decimal($m[$key]),['paid','refunded','due','refund_due']));}
                }elseif($f['report']==='payments'){
                    $headers=['Booking','Currency','Payment reference','Paid on (business local)','Type','Amount','Method','Original receipt'];
                    foreach($bookings as $b){$m=app(PhotographyBilling::class)->balance($b);foreach($m['payments'] as $p){if($p->paid_on<$f['from'].' 00:00:00' || $p->paid_on>$f['to'].' 23:59:59')continue;$rows[]=[$b->reference,$b->snapshot['currency']['code'],$p->payment_ref_no,$p->paid_on,$p->parent_id ? 'Refund' : 'Collection',$p->amount,$p->method,$p->parent_id];}}
                    $notes='Actual native payment-date period in the business timezone; booking dates may be outside this period. Refunds link to their original collection.';
                }elseif(in_array($f['report'],['revenue','mobile'])){
                    $headers=['Category','Venue','Currency','Native billed','Native credits','Net billed'];$groups=[];
                    foreach($bookings as $b){if($f['report']==='mobile' && $b->snapshot['category']['config']['code']!=='mobile')continue;
                        $contracts=[];if($b->sale_id)$contracts[]=[$b->sale_id,$b->snapshot];foreach($fees->where('booking_id',$b->id) as $fee)if($fee->sale_id)$contracts[]=[$fee->sale_id,json_decode($fee->snapshot,true)];
                        app(PhotographyBilling::class)->balance($b);
                        foreach($contracts as [$sale,$contract]){$credit=Transaction::where('business_id',$business)->where('source','hms_photography')->where('type','sell_return')->where('return_parent_id',$sale)->sum('final_total');
                            foreach($contract['lines'] as $line){if(!empty($f['venue_id']) && (int)$line['venue']['id']!==(int)$f['venue_id'])continue;$key=$b->category_id.':'.$line['venue']['id'].':'.$b->snapshot['currency']['code'];$g=$groups[$key] ?? [$b->snapshot['category']['name'],$line['venue']['name'],$b->snapshot['currency']['code'],0,0];$u=PhotographyBilling::units($line['total']);$g[3]+=$u;if($credit>0)$g[4]+=$u;$groups[$key]=$g;}}
                    }
                    foreach($groups as $g)$rows[]=[$g[0],$g[1],$g[2],PhotographyBilling::decimal($g[3]),PhotographyBilling::decimal($g[4]),PhotographyBilling::decimal($g[3]-$g[4])];
                    $notes='Booking-date cohort. Only canonical billed sales and full cancellation credits count as revenue; quotes/unbilled fees are excluded. Currency groups remain separate.';
                }elseif($f['report']==='exemptions'){
                    $headers=['Booking','Venue','Guest rule','Waiver %','Booking approver','Exemption approver'];
                    foreach($bookings as $b)foreach(PhotographyContract::snapshot($b)['lines'] as $line)if($line['exemption'])$rows[]=[$b->reference,$line['venue']['name'],$line['exemption']['name'],$line['exemption']['config']['waiver_percent'],$b->approved_by,$b->exemption_approved_by];
                }elseif($f['report']==='permits'){
                    $headers=['Reference','Booking','State','Issued at','Issued by','Version'];foreach(Permit::where('business_id',$business)->whereIn('booking_id',$ids)->get() as $p)$rows[]=[$p->reference,'PHOTO-'.$p->booking_id,$p->state,$p->issued_at,$p->issued_by,$p->version];
                    $notes='Booking-date cohort; stored permit state is current. Check the authoritative verification screen for time/current eligibility before entry.';
                }else{
                    $headers=['Booking','Staff','Action','Reason','Recorded at'];
                    $ops=DB::table('hms_photography_operations')->where('business_id',$business)->whereIn('booking_id',$ids)->whereBetween('created_at',[$f['from'].' 00:00:00',$f['to'].' 23:59:59'])->orderBy('id')->limit(10001)->get();
                    foreach($ops as $op)$rows[]=['PHOTO-'.$op->booking_id,$op->actor_id,$op->action,in_array($op->action,['collect','refund']) && !$actor->can('hms.photography_financial_reports') ? 'Restricted payment notes' : $op->reason,$op->created_at];
                    if($actor->can('hms.photography_incidents')){
                        $incidentQuery=app(PhotographyIncidents::class)->records($actor,$business);
                        if(!empty($f['venue_id']))$incidentQuery->where('venue_id',$f['venue_id']);
                        if(!empty($f['location_id']))$incidentQuery->whereIn('venue_id',(clone $venueScope)->where('location_id',$f['location_id'])->select('id'));
                        if(!empty($f['category_id']) || !empty($f['visitor_type']) || !empty($f['status']))$incidentQuery->whereIn('booking_id',$this->filtered($actor,$business,$f)->select('id'));
                        $start=$f['from'].' 00:00:00';$end=$f['to'].' 23:59:59';
                        $incidentQuery->where(fn($q)=>$q->whereBetween('created_at',[$start,$end])->orWhereBetween('resolved_at',[$start,$end]));
                        foreach($incidentQuery->limit(10001)->get() as $incident){
                            if($incident->created_at>=$start && $incident->created_at<=$end)$rows[]=[$incident->booking_id ? 'PHOTO-'.$incident->booking_id : 'Unlinked incident',$incident->reported_by,'incident_reported','Private incident activity',$incident->created_at];
                            if($incident->resolved_at && $incident->resolved_at>=$start && $incident->resolved_at<=$end)$rows[]=[$incident->booking_id ? 'PHOTO-'.$incident->booking_id : 'Unlinked incident',$incident->resolved_by,'incident_resolved','Private incident activity',$incident->resolved_at];
                        }
                    }
                    $notes='Actual operation-date period, including authorised incident staff actions. Booking/customer scope is retained; private payment notes require financial-report permission.';
                }
            }
            abort_if(count($rows)>10000,422,'Narrow the filters; exports are limited to 10,000 rows.');
            return ['filters'=>$f,'headers'=>$headers,'rows'=>$rows,'notes'=>$notes,'timezone'=>$zone,'generated_at'=>Clock::now($zone)->format('Y-m-d H:i:s'),'title'=>self::TYPES[$f['report']]];
        });
    }
    private function filtered($actor,$business,array $f)
    {
        $q=$this->bookings($actor,$business);foreach(['category_id','visitor_type','status'] as $key)if(!empty($f[$key]))$q->where($key,$f[$key]);
        if(!empty($f['venue_id']))$q->whereIn('id',DB::table('hms_photography_booking_venues')->where('venue_id',$f['venue_id'])->select('booking_id'));
        if(!empty($f['location_id']))$q->whereIn('id',DB::table('hms_photography_booking_venues as pv')->join('hms_photography_settings as v','v.id','=','pv.venue_id')->where('v.business_id',$business)->where('v.location_id',$f['location_id'])->select('pv.booking_id'));
        return $q;
    }
}
