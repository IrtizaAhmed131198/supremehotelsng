<?php
namespace Modules\Hms\Services;

use App\Business;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Schema,Validator};
use Modules\Hms\Entities\HmsPoolFacility as Facility;

class PoolSafety
{
    public const KINDS=['opening','closing','water','cleaning','inspection'];
    public const ACTIONS=['checklist'=>'hms.pool_settings','log'=>'hms.pool_safety','incident'=>'hms.pool_incidents','resolve'=>'hms.pool_incident_resolve',
        'hold'=>'hms.pool_closures','closure'=>'hms.pool_closures','release_hold'=>'hms.pool_release','release_closure'=>'hms.pool_release'];
    public function __construct(private PoolService $pool) {}
    public function latest($facility,$kind,bool $lock=false)
    {
        $q=DB::table('hms_pool_checklists')->where('facility_id',$facility)->where('kind',$kind)->orderByDesc('revision');if($lock)$q->lockForUpdate();return $q->first();
    }
    public function holds($facility,bool $lock=false)
    {
        $q=DB::table('hms_pool_holds')->where('facility_id',$facility)->whereNull('released_at');if($lock)$q->lockForUpdate();return $q;
    }
    public function assertNoHold($facility,bool $lock=false): void
    {
        if(!Schema::hasTable('hms_pool_holds'))return;
        abort_if($this->holds($facility,$lock)->first(),422,'Pool safety hold is active. Authorised inspection and release are required.');
    }
    public function opening($f,string $date,bool $lock=false)
    {
        $template=$this->latest($f->id,'opening',$lock);if(!$template)return null;
        $q=DB::table('hms_pool_safety_logs')->where('facility_id',$f->id)->where('kind','opening')->where('operating_date',$date)->orderByDesc('id');if($lock)$q->lockForUpdate();
        $log=$q->first();$now=Clock::now('UTC')->format('Y-m-d H:i:s');
        return $log && $log->passed && $log->checklist_id===$template->id && $log->performed_at<=$now && $now<$log->valid_until ? $log : null;
    }
    public function assertAdmission($f,$date): void
    {
        abort_unless(Schema::hasTable('hms_pool_safety_logs'),503,'Install Pool safety migrations before admission.');
        $this->assertNoHold($f->id,true);
        abort_unless($this->opening($f,$date,true),422,'A current passing opening check for this operating date and checklist revision is required.');
    }
    public function incidents($actor,$business)
    {
        $this->pool->authorize($actor,$business,'hms.pool_incidents');
        $q=DB::table('hms_pool_incidents')->where('business_id',$business)->whereIn('facility_id',$this->pool->facilities($actor,$business)->select('id'));
        if($actor->can('customer.view') || $actor->can('customer.view_own')){
            $contacts=$this->pool->contacts($actor,$business)->select('contacts.id');
            $q->where(fn($q)=>$q->whereNull('booking_id')->orWhereIn('booking_id',DB::table('hms_pool_bookings')->where('business_id',$business)->whereIn('contact_id',$contacts)->select('id')));
        }else $q->whereNull('booking_id');
        return $q;
    }
    public function mutate($actor,$business,$facility,string $action,array $input): array
    {
        abort_unless(isset(self::ACTIONS[$action]),404);$this->pool->authorize($actor,$business,self::ACTIONS[$action]);
        $v=Validator::make($input,['operation_id'=>'required|uuid','reason'=>'required|string|max:3000','version'=>'nullable|integer|min:0'])->validate();
        $payload=collect($input)->except(['_token','operation_id'])->sortKeys()->all();$fingerprint=hash('sha256',json_encode([$facility,$action,$actor->id,$payload]));
        return DB::transaction(function()use($actor,$business,$facility,$action,$input,$v,$fingerprint){
            Business::whereKey($business)->lockForUpdate()->firstOrFail();$f=$this->pool->facilities($actor,$business)->lockForUpdate()->findOrFail($facility);
            $prior=DB::table('hms_pool_safety_receipts')->where('business_id',$business)->where('operation_id',$v['operation_id'])->lockForUpdate()->first();
            if($prior){abort_unless(hash_equals($prior->fingerprint,$fingerprint),409,'Safety operation reference already used.');return json_decode($prior->result,true);}
            $now=Clock::now('UTC')->format('Y-m-d H:i:s');$result=[];
            if($action==='checklist')$result=$this->checklist($actor,$f,$input,$now);
            elseif($action==='log')$result=$this->log($actor,$f,$input,$now);
            elseif($action==='incident')$result=$this->incident($actor,$f,$input,$now);
            elseif($action==='hold')$result=['hold_id'=>$this->hold($actor,$f,'manual',null,$v['reason'],$now)];
            elseif($action==='closure')$result=['closure_id'=>$this->pool->close($actor,$business,$f->id,$input)];
            elseif($action==='resolve'){
                $data=Validator::make($input,['id'=>'required|integer','version'=>'required|integer|min:1','corrective_action'=>'required|string|max:3000'])->validate();
                $incident=$this->incidents($actor,$business)->where('facility_id',$f->id)->where('id',$data['id'])->lockForUpdate()->first();abort_unless($incident,404);
                abort_unless((int)$incident->version===(int)$data['version'],409,'Incident changed. Reload it.');abort_unless($incident->status==='open',422,'Incident is already resolved.');
                DB::table('hms_pool_incidents')->where('id',$incident->id)->update(['status'=>'resolved','version'=>$incident->version+1,'corrective_action'=>$data['corrective_action'],'resolved_at'=>$now,'resolved_by'=>$actor->id]);
                $result=['incident_id'=>$incident->id,'version'=>$incident->version+1];
            }else{
                $data=Validator::make($input,['id'=>'required|integer','version'=>'required|integer|min:1','inspection_id'=>'required|integer'])->validate();
                $table=$action==='release_hold'?'hms_pool_holds':'hms_pool_closures';$row=DB::table($table)->where('business_id',$business)->where('facility_id',$f->id)->where('id',$data['id'])->lockForUpdate()->first();abort_unless($row,404);
                abort_unless((int)$row->version===(int)$data['version'],409,'Closure/hold changed. Reload it.');abort_if($row->released_at,422,'This hold/closure has already been released.');
                $template=$this->latest($f->id,'inspection',true);abort_unless($template,422,'Configure a supervisor inspection checklist first.');
                $inspection=DB::table('hms_pool_safety_logs')->where('facility_id',$f->id)->where('kind','inspection')->orderByDesc('id')->lockForUpdate()->first();
                $after=$action==='release_hold'?$row->opened_at:$row->created_at;
                abort_unless($inspection && (int)$inspection->id===(int)$data['inspection_id'] && (int)$inspection->id>(int)$row->inspection_after_id && $inspection->passed && $inspection->supervisor && $inspection->checklist_id===$template->id && $inspection->performed_at>=$after && $now<$inspection->valid_until,422,'The latest valid passing supervisor inspection after this hold/closure is required.');
                if($action==='release_hold' && $row->source_kind==='incident'){
                    $incident=$this->incidents($actor,$business)->where('id',$row->source_id)->lockForUpdate()->first();abort_unless($incident && $incident->status==='resolved',422,'Resolve the linked critical incident before release.');
                }
                DB::table($table)->where('id',$row->id)->update(['released_at'=>$now,'released_by'=>$actor->id,'release_reason'=>$v['reason'],'inspection_id'=>$inspection->id,'version'=>$row->version+1]);
                $result=['released_id'=>$row->id,'inspection_id'=>$inspection->id,'version'=>$row->version+1];
            }
            DB::table('hms_pool_audits')->insert(['business_id'=>$business,'facility_id'=>$f->id,'actor_id'=>$actor->id,'action'=>'safety_'.$action,'details'=>json_encode(['reason'=>$v['reason'],'result'=>$result]),'created_at'=>$now]);
            DB::table('hms_pool_safety_receipts')->insert(['business_id'=>$business,'facility_id'=>$f->id,'actor_id'=>$actor->id,'operation_id'=>$v['operation_id'],'action'=>$action,'fingerprint'=>$fingerprint,'result'=>json_encode($result),'created_at'=>$now]);
            app(PoolAlerts::class)->record($business,$f->id,'facility',$f->id,(int)DB::table('hms_pool_safety_receipts')->where('business_id',$business)->where('operation_id',$v['operation_id'])->value('id'),'safety_'.$action,'POOL-F'.$f->id);
            return $result;
        },3);
    }
    private function checklist($actor,$f,$input,$now): array
    {
        $v=Validator::make($input,['kind'=>'required|in:'.implode(',',self::KINDS),'version'=>'required|integer|min:0','name'=>'required|string|max:150','valid_minutes'=>'required|integer|between:1,1440','items'=>'required|array|min:1|max:30',
            'items.*.label'=>'required|string|max:150','items.*.type'=>'required|in:pass_fail,numeric','items.*.critical'=>'required|boolean','items.*.unit'=>'nullable|string|max:30','items.*.min'=>'nullable|numeric|between:-1000000,1000000','items.*.max'=>'nullable|numeric|between:-1000000,1000000'])->validate();
        $latest=$this->latest($f->id,$v['kind'],true);abort_unless((int)($latest->revision??0)===(int)$v['version'],409,'Checklist changed. Reload it.');
        foreach($v['items'] as $index=>&$item){
            if($item['type']==='numeric')abort_unless(isset($item['min'],$item['max']) && $item['min']<=$item['max'] && !empty(trim($item['unit']??'')),422,'Every numeric check needs an explicit unit and minimum/maximum.');
            else{$item['unit']=null;$item['min']=null;$item['max']=null;}
            $item['key']='item_'.$index;$item['critical']=(bool)$item['critical'];
        }unset($item);
        $id=DB::table('hms_pool_checklists')->insertGetId(['business_id'=>$f->business_id,'facility_id'=>$f->id,'kind'=>$v['kind'],'revision'=>($latest->revision??0)+1,'name'=>$v['name'],'valid_minutes'=>$v['valid_minutes'],'items'=>json_encode(array_values($v['items'])),'created_by'=>$actor->id,'reason'=>$input['reason'],'created_at'=>$now]);
        return ['checklist_id'=>$id,'revision'=>($latest->revision??0)+1];
    }
    private function log($actor,$f,$input,$now): array
    {
        $v=Validator::make($input,['kind'=>'required|in:'.implode(',',self::KINDS),'checklist_id'=>'required|integer','operating_date'=>'required|date_format:Y-m-d','answers'=>'required|array','evidence'=>'nullable|string|max:5000'])->validate();
        if($v['kind']==='inspection')$this->pool->authorize($actor,$f->business_id,'hms.pool_release');
        $template=$this->latest($f->id,$v['kind'],true);abort_unless($template && (int)$template->id===(int)$v['checklist_id'],409,'Checklist changed. Reload before recording.');
        $slots=$this->pool->slots($f,$v['operating_date']);if($v['kind']==='opening')abort_unless($slots,422,'Choose an operating day for this facility.');
        $localDate=Clock::now($this->pool->timezone($f->business_id))->toDateString();
        abort_unless($v['operating_date']===$localDate || ($slots && $v['operating_date']===Clock::now($this->pool->timezone($f->business_id))->subDay()->toDateString() && (end($slots)['end']>$now || ($v['kind']==='closing' && Clock::parse(end($slots)['end'],'UTC')->tz($this->pool->timezone($f->business_id))->toDateString()===$localDate))),422,'Record checks for the current operating day.');
        $items=json_decode($template->items,true);$results=[];$passed=true;$critical=false;
        abort_unless(count($v['answers'])===count($items),422,'Answer every configured check.');
        foreach($items as $item){$answer=$v['answers'][$item['key']]??null;
            if($item['type']==='numeric'){
                abort_unless(is_scalar($answer) && is_numeric($answer) && is_finite((float)$answer) && abs((float)$answer)<=1000000,422,'Enter a valid numeric reading.');
                $ok=(float)$answer>=(float)$item['min'] && (float)$answer<=(float)$item['max'];
            }else{abort_unless(in_array($answer,['pass','fail'],true),422,'Mark every check Pass or Fail.');$ok=$answer==='pass';}
            $results[]=['key'=>$item['key'],'value'=>(string)$answer,'passed'=>$ok];$passed=$passed&&$ok;$critical=$critical||(!$ok && $item['critical']);
        }
        $validUntil=Clock::parse($now,'UTC')->addMinutes($template->valid_minutes)->format('Y-m-d H:i:s');
        if($v['kind']==='opening')$validUntil=min($validUntil,end($slots)['end']);
        $id=DB::table('hms_pool_safety_logs')->insertGetId(['business_id'=>$f->business_id,'facility_id'=>$f->id,'checklist_id'=>$template->id,'kind'=>$v['kind'],'operating_date'=>$v['operating_date'],'snapshot'=>json_encode((array)$template),
            'results'=>json_encode($results),'passed'=>$passed,'critical_failure'=>$critical,'supervisor'=>$actor->can('hms.pool_release'),'notes'=>$input['reason'],'evidence'=>$v['evidence']??null,'created_by'=>$actor->id,'performed_at'=>$now,'valid_until'=>$validUntil]);
        if($critical)$this->hold($actor,$f,'log',$id,'Critical safety check LOG-'.$id,$now);
        return ['log_id'=>$id,'passed'=>$passed,'critical_failure'=>$critical];
    }
    private function incident($actor,$f,$input,$now): array
    {
        $v=Validator::make($input,['title'=>'required|string|max:150','severity'=>'required|in:low,medium,high,critical','details'=>'required|string|max:5000','evidence'=>'nullable|string|max:5000','booking_id'=>'nullable|integer',
            'happened_at'=>'required|date_format:Y-m-d\TH:i'])->validate();
        if(!empty($v['booking_id'])){ $b=app(PoolReception::class)->booking($actor,$f->business_id,$v['booking_id'],true);abort_unless((int)$b->facility_id===(int)$f->id,422,'Reservation belongs to another facility.'); }
        $happened=Clock::parse($v['happened_at'],$this->pool->timezone($f->business_id))->utc()->format('Y-m-d H:i:s');abort_if($happened>$now,422,'Incident time cannot be in the future.');
        $id=DB::table('hms_pool_incidents')->insertGetId(['business_id'=>$f->business_id,'facility_id'=>$f->id,'booking_id'=>($v['booking_id']??null)?:null,'severity'=>$v['severity'],'title'=>$v['title'],'details'=>$v['details'],'evidence'=>$v['evidence']??null,'happened_at'=>$happened,'created_at'=>$now,'created_by'=>$actor->id]);
        if($v['severity']==='critical')$this->hold($actor,$f,'incident',$id,'Critical incident INC-'.$id,$now);
        return ['incident_id'=>$id];
    }
    private function hold($actor,$f,$kind,$id,$reason,$now): int
    {
        $inspection=DB::table('hms_pool_safety_logs')->where('facility_id',$f->id)->where('kind','inspection')->orderByDesc('id')->lockForUpdate()->first();
        return DB::table('hms_pool_holds')->insertGetId(['business_id'=>$f->business_id,'facility_id'=>$f->id,'source_kind'=>$kind,'source_id'=>$id,'reason'=>$reason,'opened_at'=>$now,'created_by'=>$actor->id,'inspection_after_id'=>$inspection->id??0]);
    }
}
