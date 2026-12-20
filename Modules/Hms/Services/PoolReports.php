<?php
namespace Modules\Hms\Services;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Validator};
use Modules\Hms\Entities\HmsPoolBooking as Booking;

class PoolReports
{
    public const TYPES=['bookings','utilisation','attendance','visitors','financial','payments','cancellations','safety','incidents','closures'];
    public function __construct(private PoolService $pool,private PoolNativeBilling $billing) {}
    public function data($actor,$business,array $input): array
    {
        // Keep cohort selection and canonical balances in the same read transaction.
        return DB::transaction(fn()=>$this->build($actor,$business,$input));
    }
    private function build($actor,$business,array $input): array
    {
        $this->pool->authorize($actor,$business,'hms.pool_reports');$zone=$this->pool->timezone($business);$today=Clock::now($zone)->toDateString();
        $f=Validator::make($input+['report'=>'bookings','from'=>$today,'to'=>$today],[
            'report'=>'required|in:'.implode(',',self::TYPES),'from'=>'required|date_format:Y-m-d','to'=>'required|date_format:Y-m-d|after_or_equal:from',
            'facility_id'=>'nullable|integer','location_id'=>'nullable|integer','status'=>'nullable|in:reserved,completed,cancelled,no_show,open,resolved','visitor_type'=>'nullable|in:in_house,external','source'=>'nullable|string|max:80',
        ])->validate();
        abort_if(Clock::parse($f['from'])->diffInDays(Clock::parse($f['to']))>365,422,'Choose a report period of at most 366 days.');
        if(in_array($f['report'],['financial','payments']))$this->pool->authorize($actor,$business,'hms.pool_financial_reports');
        if(in_array($f['report'],['safety','incidents','closures']))abort_if(!empty($f['source']) || !empty($f['visitor_type']) || ($f['report']!=='incidents' && !empty($f['status'])),422,'Clear booking-only filters for this operational report.');
        $facilities=$this->pool->facilities($actor,$business);if(!empty($f['facility_id']))$facilities->whereKey($f['facility_id']);if(!empty($f['location_id']))$facilities->where('location_id',$f['location_id']);$facilities=$facilities->get()->keyBy('id');
        $start=Clock::parse($f['from'],$zone)->startOfDay()->utc()->format('Y-m-d H:i:s');$end=Clock::parse($f['to'],$zone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s');
        $headers=[];$rows=[];$metrics=[];$notes='';
        if($f['report']==='closures'){
            abort_unless($actor->can('hms.pool_safety') || $actor->can('hms.pool_closures') || $actor->can('hms.pool_release'),403);
            $holds=DB::table('hms_pool_holds')->where('business_id',$business)->whereIn('facility_id',$facilities->keys())->where('opened_at','<',$end)->where(fn($q)=>$q->whereNull('released_at')->orWhere('released_at','>=',$start))->limit(2001)->get();$this->bounded($holds);
            $closures=DB::table('hms_pool_closures')->where('business_id',$business)->whereIn('facility_id',$facilities->keys())->where('starts_at','<',$end)->where('ends_at','>',$start)->limit(2001)->get();$this->bounded($closures);
            $this->bounded($holds->concat($closures));
            $headers=['Type / reference','Facility','Starts','Scheduled end','Released','Reason','Release reason','Inspector log','Recorded by','Released by'];
            foreach($holds as $h)$rows[]=['Hold #'.$h->id,$facilities[$h->facility_id]->name,$this->local($h->opened_at,$zone),'Until authorised release',$h->released_at?$this->local($h->released_at,$zone):'Not released',$h->reason,$h->release_reason,$h->inspection_id,$h->created_by,$h->released_by];
            foreach($closures as $c)$rows[]=['Closure #'.$c->id,$facilities[$c->facility_id]->name,$this->local($c->starts_at,$zone),$this->local($c->ends_at,$zone),$c->released_at?$this->local($c->released_at,$zone):'Not released',$c->reason,$c->release_reason,$c->inspection_id,$c->created_by,$c->released_by];
            $notes='Recorded closure ranges and safety holds overlapping the period. Releasing a scheduled closure ends its effect early; elapsed schedules do not imply a current safety hold.';
        }elseif($f['report']==='safety'){
            $this->pool->authorize($actor,$business,'hms.pool_safety');$logs=DB::table('hms_pool_safety_logs')->where('business_id',$business)->whereIn('facility_id',$facilities->keys())->where('performed_at','>=',$start)->where('performed_at','<',$end)->orderBy('id')->limit(2001)->get();$this->bounded($logs);
            $headers=['Log','Facility','Kind','Performed','Operating date','Checklist revision','Result','Critical failure','Staff','Notes / evidence'];
            foreach($logs as $log){$snapshot=json_decode($log->snapshot,true);$rows[]=['LOG-'.$log->id,$facilities[$log->facility_id]->name,$log->kind,$this->local($log->performed_at,$zone),$log->operating_date,$snapshot['revision'],$log->passed?'Pass':'Fail',$log->critical_failure?'Yes':'No',$log->created_by,$log->notes.' '.$log->evidence];}
            $metrics=['checks'=>$logs->count(),'failed'=>$logs->where('passed',false)->count(),'critical'=>$logs->where('critical_failure',true)->count()];
        }elseif($f['report']==='incidents'){
            $q=app(PoolSafety::class)->incidents($actor,$business)->whereIn('facility_id',$facilities->keys())->where('happened_at','>=',$start)->where('happened_at','<',$end);if(!empty($f['status']))$q->where('status',$f['status']);$incidents=$q->orderBy('id')->limit(2001)->get();$this->bounded($incidents);
            $headers=['Incident','Facility','Occurred','Severity','Status','Booking','Title','Details / evidence','Corrective action','Recorded by','Resolved by'];
            foreach($incidents as $i)$rows[]=['INC-'.$i->id,$facilities[$i->facility_id]->name,$this->local($i->happened_at,$zone),$i->severity,$i->status,$i->booking_id?'POOL-'.$i->booking_id:'',$i->title,$i->details.' '.$i->evidence,$i->corrective_action,$i->created_by,$i->resolved_by];
            $metrics=['incidents'=>$incidents->count(),'open'=>$incidents->where('status','open')->count(),'critical'=>$incidents->where('severity','critical')->count()];
        }elseif($f['report']==='utilisation'){
            abort_if(!empty($f['source']) || !empty($f['visitor_type']) || !empty($f['status']),422,'Utilisation shows complete facility capacity; clear guest/source/status filters.');
            $bookings=Booking::where('business_id',$business)->whereIn('facility_id',$facilities->keys())->whereBetween('operating_date',[$f['from'],$f['to']])->limit(2001)->get();$this->bounded($bookings);
            $visits=DB::table('hms_pool_attendances')->whereIn('booking_id',$bookings->pluck('id'))->get();
            $headers=['Facility','Operating date','Session','Session capacity','Booked visitors (excluding cancellations)','Actually admitted','Current reserved peak'];
            for($date=Clock::parse($f['from']);$date->toDateString()<=$f['to'];$date=$date->addDay())foreach($facilities as $facility){
                $sessions=collect($this->pool->slots($facility,$date->toDateString(),true,$zone))->keyBy('start')->all();
                foreach($bookings->where('facility_id',$facility->id)->where('operating_date',$date->toDateString()) as $b)if(!isset($sessions[$b->starts_at]))$sessions[$b->starts_at]=['start'=>$b->starts_at,'end'=>$b->ends_at,'buffered_end'=>$b->buffered_end,'label'=>$this->local($b->starts_at,$zone).' – '.$this->local($b->ends_at,$zone)];
                ksort($sessions);foreach($sessions as $slot){
                $matches=$bookings->where('operating_date',$date->toDateString())->where('facility_id',$facility->id)->where('starts_at',$slot['start']);$live=$bookings->where('facility_id',$facility->id)->where('status','reserved')->filter(fn($b)=>$b->starts_at<$slot['buffered_end'] && $b->buffered_end>$slot['start']);
                $events=[];foreach($live as $b){$events[]=[max($b->starts_at,$slot['start']),(int)$b->people];$events[]=[min($b->buffered_end,$slot['buffered_end']),-(int)$b->people];}usort($events,fn($a,$b)=>strcmp($a[0],$b[0])?:$a[1]<=>$b[1]);$peak=$n=0;foreach($events as $event){$n+=$event[1];$peak=max($peak,$n);}
                $admitted=$visits->whereIn('booking_id',$matches->pluck('id'))->sum(fn($a)=>$a->adults+$a->children);
                $capacities=$matches->map(fn($b)=>$b->snapshot['facility']['slot_capacity'])->unique()->implode(', ');
                $rows[]=[$facility->name,$date->toDateString(),$slot['label'],$capacities?:$facility->slot_capacity,$matches->where('status','!=','cancelled')->sum('people'),$admitted,$peak];abort_if(count($rows)>5000,422,'Too many sessions. Narrow the dates/facility.');
            }}
            $notes='Current schedule plus actual recorded reservation sessions, including historical sessions outside the current grid. Capacity uses original booking snapshots where present. Booked/admitted counts may exceed concurrent capacity through turnover. Current reserved peak is not historical physical occupancy.';
        }else{
            $contacts=$this->pool->contacts($actor,$business)->select('contacts.id');$q=Booking::where('business_id',$business)->whereIn('facility_id',$facilities->keys())->whereIn('contact_id',$contacts);
            foreach(['status','visitor_type','source'] as $key)if(!empty($f[$key]))$q->where($key,$f[$key]);
            if($f['report']==='payments'){
                $localStart=$f['from'].' 00:00:00';$localEnd=Clock::parse($f['to'])->addDay()->format('Y-m-d').' 00:00:00';
                $payments=DB::table('transaction_payments')->where('business_id',$business)->where('paid_on','>=',$localStart)->where('paid_on','<',$localEnd);
                $q->where(fn($q)=>$q->whereIn('sale_id',(clone $payments)->select('transaction_id'))->orWhereIn('credit_id',(clone $payments)->select('transaction_id')));
                $notes='Cash movements by native payment date in the business timezone, including older reservation sessions. Collections and refunds are separate signed movements.';
            }elseif($f['report']==='attendance'){
                $q->whereIn('id',DB::table('hms_pool_attendances')->where('admitted_at','>=',$start)->where('admitted_at','<',$end)->select('booking_id'));
                $notes='Admissions during this period; exited/inside counts are current at generation time, not reconstructed historical occupancy.';
            }else{$q->whereBetween('operating_date',[$f['from'],$f['to']]);$notes='Reservation cohort selected by operating date. Financial amounts, when shown, are lifetime native amounts for that cohort; quotes are separate from billed revenue.';}
            if($f['report']==='cancellations')$q->whereIn('status',['cancelled','no_show']);
            $bookings=$q->orderBy('id')->limit(2001)->get();$this->bounded($bookings);$guests=$this->pool->contacts($actor,$business)->whereIn('contacts.id',$bookings->pluck('contact_id'))->get(['contacts.id','contacts.name'])->keyBy('id');
            if(in_array($f['report'],['bookings','cancellations'])){
                $headers=['Reference','Facility','Operating date','Guest','Visitor type','Source','Status','Adults','Children','Walk-in'];
                foreach($bookings as $b)$rows[]=[$b->reference,$facilities[$b->facility_id]->name,$b->operating_date,$guests[$b->contact_id]->name,$b->visitor_type,$b->source,$b->status,$b->adults,$b->children,$b->walkin===null?'Unknown':($b->walkin?'Yes':'No')];
                $metrics=['bookings'=>$bookings->count(),'visitors'=>$bookings->sum('people'),'walkins'=>$bookings->where('walkin',true)->count(),'no_shows'=>$bookings->where('status','no_show')->count(),'cancelled'=>$bookings->where('status','cancelled')->count()];
            }elseif($f['report']==='visitors'){
                $headers=['Visitor type','Source','Reservations','Adults','Children','Distinct guests','Repeat guests in period'];
                foreach($bookings->groupBy(fn($b)=>$b->visitor_type.'|'.$b->source) as $group){$first=$group->first();$rows[]=[$first->visitor_type,$first->source,$group->count(),$group->sum('adults'),$group->sum('children'),$group->pluck('contact_id')->unique()->count(),$group->groupBy('contact_id')->filter(fn($g)=>$g->count()>1)->count()];}
            }elseif($f['report']==='attendance'){
                $headers=['Admission','Reservation','Facility','Guest','Admitted','Adults','Children','Exited adults','Exited children','Still inside now','Pass','Attendant'];
                $visits=DB::table('hms_pool_attendances')->whereIn('booking_id',$bookings->pluck('id'))->where('admitted_at','>=',$start)->where('admitted_at','<',$end)->orderBy('id')->limit(5001)->get();abort_if($visits->count()>5000,422,'Too many admissions. Narrow the filters.');$indexed=$bookings->keyBy('id');
                foreach($visits as $a){$b=$indexed[$a->booking_id];$rows[]=[$a->id,$b->reference,$facilities[$b->facility_id]->name,$guests[$b->contact_id]->name,$this->local($a->admitted_at,$zone),$a->adults,$a->children,$a->exited_adults,$a->exited_children,$a->adults+$a->children-$a->exited_adults-$a->exited_children,$a->pass_reference,$a->admitted_by];}
                $metrics=['admitted'=>$visits->sum(fn($a)=>$a->adults+$a->children),'inside_now_from_these_admissions'=>$visits->sum(fn($a)=>$a->adults+$a->children-$a->exited_adults-$a->exited_children)];
            }else{
                $headers=$f['report']==='financial'?['Reference','Currency','Quoted','Billed gross','Credits','Net billed','Collected','Refunded','Billed due','Refund due','Unbilled quote']:['Payment','Reservation','Currency','Native transaction','Date','Direction','Method','Amount'];
                foreach($bookings as $b){$m=$this->billing->balance($b);$currency=$b->snapshot['currency']['code'];
                    if($f['report']==='financial'){
                        $values=[$m['gross'],$b->sale_id?$m['gross']:0,$m['credited'],($b->sale_id?$m['gross']:0)-$m['credited'],$m['paid'],$m['refunded'],$b->sale_id?$m['due']:0,$m['refund_due'],!$b->sale_id && $b->status!=='cancelled'?$m['gross']:0];
                        $rows[]=[$b->reference,$currency,...array_map([PoolNativeBilling::class,'decimal'],$values)];
                        $metrics[$currency]??=['billed'=>0,'credits'=>0,'collected'=>0,'refunded'=>0,'due'=>0,'unbilled_quotes'=>0];foreach(['billed'=>1,'credits'=>2,'collected'=>4,'refunded'=>5,'due'=>6,'unbilled_quotes'=>8] as $key=>$index)$metrics[$currency][$key]+=$values[$index];
                    }else foreach($m['payments'] as $p){if($p->paid_on<$localStart || $p->paid_on>=$localEnd)continue;$refund=(int)$p->transaction_id!==(int)$b->sale_id;
                        $rows[]=[$p->payment_ref_no,$b->reference,$currency,$p->transaction_id,$p->paid_on,$refund?'Refund':'Collection',$p->method,PoolNativeBilling::decimal(PoolNativeBilling::units($p->amount))];
                        $metrics[$currency]??=['collections'=>0,'refunds'=>0];$metrics[$currency][$refund?'refunds':'collections']+=PoolNativeBilling::units($p->amount)*($p->is_return?-1:1);
                    }
                }
                foreach($metrics as &$totals)foreach($totals as &$value)$value=PoolNativeBilling::decimal($value);unset($totals,$value);
            }
        }
        abort_if(count($rows)>5000,422,'More than 5,000 report rows. Narrow the filters.');
        return ['headers'=>$headers,'rows'=>$rows,'metrics'=>$metrics,'notes'=>$notes,'filters'=>$f,'timezone'=>$zone,'generated_at'=>Clock::now($zone)->format('Y-m-d H:i:s')];
    }
    private function bounded($rows): void {abort_if($rows->count()>2000,422,'More than 2,000 records. Narrow the report dates/facility.');}
    private function local($value,$zone): string {return Clock::parse($value,'UTC')->tz($zone)->format('Y-m-d H:i:s');}
}
