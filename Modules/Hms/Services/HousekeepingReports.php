<?php
namespace Modules\Hms\Services;
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB,Validator};
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\{HmsHousekeepingTask,HmsServiceTicket};
class HousekeepingReports
{
    public const TYPES=['readiness','tasks','overdue','performance','inspections','requests','maintenance','supplies','lost_found','handovers'];
    public function available($actor): array
    {
        return array_values(array_filter(self::TYPES,fn($type)=>match($type){
            'readiness'=>$actor->can('hms.housekeeping_view'),
            'tasks','overdue','performance'=>$actor->can('hms.housekeeping_tasks_all') || $actor->can('hms.housekeeping_tasks_own'),
            'inspections'=>$actor->can('hms.housekeeping_inspect'),
            'requests'=>$actor->can('hms.requests_all') || $actor->can('hms.requests_view'),
            'maintenance'=>$actor->can('hms.maintenance_all') || $actor->can('hms.maintenance_view'),
            'supplies'=>$actor->can('hms.supplies_view'),
            default=>$actor->can('hms.lost_found_view'),
        }));
    }
    public function statuses(string $type): array
    {
        $values=match($type){'readiness'=>HousekeepingService::STATUSES,'tasks'=>HousekeepingTaskService::STATUSES,'overdue'=>HousekeepingTaskService::OPEN,
            'inspections'=>['approved','rejected'],'requests'=>HmsServiceTicketService::STATUSES['request'],'maintenance'=>HmsServiceTicketService::STATUSES['maintenance'],
            'supplies'=>HmsSupplyService::ACTIONS,'lost_found'=>['found','stored','returned','disposed'],'handovers'=>['returned','disposed'],default=>[]};
        return array_combine($values,array_map(fn($v)=>ucwords(str_replace('_',' ',$v)),$values));
    }
    public function filters(array $input,?string $today=null): array
    {
        $today=$today??now()->toDateString();$input += ['report'=>'readiness','date_from'=>Carbon::parse($today)->startOfMonth()->toDateString(),'date_to'=>$today];
        $f=Validator::make($input,['report'=>['required',Rule::in(self::TYPES)],'date_from'=>'required|date_format:Y-m-d','date_to'=>'required|date_format:Y-m-d|after_or_equal:date_from|before_or_equal:'.$today,'building_id'=>'nullable|integer','floor_id'=>'nullable|integer','room_id'=>'nullable|integer','staff_id'=>'nullable|integer','location_id'=>'nullable|integer','status'=>'nullable|string|max:50','task_type'=>['nullable',Rule::in(HousekeepingTaskService::TYPES)]])->validate();
        abort_if(Carbon::parse($f['date_from'])->diffInDays(Carbon::parse($f['date_to']))>365,422,__('hms::lang.hr_period_limit'));
        abort_if(!empty($f['status']) && !array_key_exists($f['status'],$this->statuses($f['report'])),422,__('hms::lang.hr_filter_not_applicable'));
        return $f;
    }
    public function data($actor,$business,array $input): array
    {
        return DB::transaction(fn()=>$this->build($actor,$business,$input));
    }
    private function build($actor,$business,array $input): array
    {
        app(HousekeepingService::class)->authorize($actor,$business,'hms.housekeeping_reports');
        $available=$this->available($actor);abort_unless($available,403);
        $input+=['report'=>$available[0]];abort_unless(in_array($input['report'],$available,true),403);
        $zone=\App\Business::findOrFail($business)->time_zone?:config('app.timezone');$clock=Carbon::now($zone);
        $f=$this->filters($input,$clock->toDateString()); $type=$f['report'];$notes='';
        // Accounting locations have no verified mapping to room buildings/floors.
        abort_if(!empty($f['location_id']) && $type!=='supplies',422,__('hms::lang.hr_location_unmapped'));
        abort_if(!empty($f['task_type']) && !in_array($type,['tasks','overdue','performance','inspections']),422,__('hms::lang.hr_filter_not_applicable'));
        abort_if($type==='performance' && !empty($f['status']),422,__('hms::lang.hr_filter_not_applicable'));
        $rooms=app(HousekeepingService::class)->rooms($business)->with('roomType.floor');
        if(!empty($f['room_id']))$rooms->whereKey($f['room_id']);
        if(!empty($f['floor_id']))$rooms->whereHas('roomType.floor',fn($q)=>$q->where('business_id',$business)->where('id',$f['floor_id']));
        if(!empty($f['building_id']))$rooms->whereHas('roomType.floor',fn($q)=>$q->where('business_id',$business)->where('hms_building_id',$f['building_id']));
        $roomRecords=$rooms->orderBy('room_number')->get(); $roomIds=$roomRecords->pluck('id'); $roomNames=$roomRecords->pluck('room_number','id');
        $from=$f['date_from'].' 00:00:00';$until=$f['date_to'].' 23:59:59';
        $limited=function($query){$rows=$query->limit(10001)->get();abort_if($rows->count()>10000,422,__('hms::lang.hr_narrow'));return $rows;};
        $headers=[];$rows=[];$metrics=[];
        $date=function($q,$field)use($from,$until){$q->whereBetween($field,[$from,$until]);};
        if($type==='readiness') {
            app(HousekeepingService::class)->authorize($actor,$business);
            $current=$f['date_to']===$clock->toDateString();$asOf=$current?$clock->toDateTimeString():$until;
            $notes=__('hms::lang.hr_readiness_scope');
            $latest=DB::table('hms_housekeeping_histories')->where('business_id',$business)->whereIn('hms_room_id',$roomIds)->where('created_at','<=',$asOf)->selectRaw('MAX(id)')->groupBy('hms_room_id');
            $history=DB::table('hms_housekeeping_histories')->where('business_id',$business)->whereIn('id',$latest)->get()->keyBy('hms_room_id');
            $occupied=DB::table('hms_booking_lines as l')->join('transactions as t','t.id','=','l.transaction_id')->where('t.business_id',$business)->where('t.type','hms_booking')->whereIn('l.hms_room_id',$roomIds)->whereNotNull('t.check_in')->where('t.check_in','<=',$asOf)->where(fn($q)=>$q->whereNull('t.check_out')->orWhere('t.check_out','>',$asOf))->pluck('l.hms_room_id')->unique()->all();
            $headers=['Room','Room type','Floor','Housekeeping at report end','DND','Occupied at report end'];
            foreach($roomRecords as $room) {
                $h=$history[$room->id]??null;$status=$h->to_status??'unverified';
                if(!empty($f['status']) && $f['status']!==$status)continue;
                if(!empty($f['staff_id']) && (int)($h->actor_id??0)!==(int)$f['staff_id'])continue;
                $rows[]=[$room->room_number,$room->roomType->type,optional($room->roomType->floor)->name,__('hms::lang.hk_'.$status),!empty($h->to_dnd)?'Yes':'No',$current?(in_array($room->id,$occupied)?'Yes':'No'):__('hms::lang.hr_historical_occupancy')];
                $metrics[$status]=($metrics[$status]??0)+1;
            }
        } elseif(in_array($type,['tasks','overdue'])) {
            $q=app(HousekeepingTaskService::class)->visible($actor,$business)->whereIn('hms_room_id',$roomIds);$date($q,$type==='overdue'?'due_at':'created_at');
            $notes=__($type==='overdue'?'hms::lang.hr_overdue_scope':'hms::lang.hr_task_scope');
            if(!empty($f['status']))$q->where('status',$f['status']);if(!empty($f['staff_id']))$q->where('assignee_id',$f['staff_id']);if(!empty($f['task_type']))$q->where('type',$f['task_type']);
            if($type==='overdue')$q->whereIn('status',HousekeepingTaskService::OPEN)->where('due_at','<',$clock->toDateTimeString());
            $headers=['Reference','Room','Type','Assignee ID','Priority','Status','Due','Started','Completed','Cleaning minutes'];
            foreach($limited($q->orderBy('id')) as $task) {
                $minutes=$task->started_at && $task->completed_at?round($task->started_at->diffInSeconds($task->completed_at)/60,2):null;
                $rows[]=[$task->reference,$roomNames[$task->hms_room_id]??'',__('hms::lang.hk_task_type_'.$task->type),$task->assignee_id,$task->priority,$task->status,(string)$task->due_at,(string)$task->started_at,(string)$task->completed_at,$minutes];
            }
            $durations=collect($rows)->pluck(9)->filter(fn($v)=>$v!==null);$metrics=['count'=>count($rows),'average_minutes'=>$durations->isEmpty()?null:round($durations->avg(),2)];
        } elseif($type==='performance') {
            app(HousekeepingTaskService::class)->visible($actor,$business);
            $visible=HmsHousekeepingTask::where('business_id',$business)->whereIn('hms_room_id',$roomIds);
            if(!empty($f['task_type']))$visible->where('type',$f['task_type']);
            $q=DB::table('hms_housekeeping_task_histories')->where('business_id',$business)->whereIn('task_id',$visible->select('id'))->where('action','complete');$date($q,'created_at');
            if(!$actor->can('hms.housekeeping_tasks_all'))$q->where('actor_id',$actor->id);
            if(!empty($f['staff_id']))$q->where('actor_id',$f['staff_id']);
            $groups=[];foreach($limited($q->orderBy('id')) as $entry) {
                $after=json_decode($entry->after,true);$staff=$after['assignee_id']??$entry->actor_id;
                if(!$actor->can('hms.housekeeping_tasks_all') && (int)$staff!==(int)$actor->id)continue;
                if(!isset($groups[$staff]))$groups[$staff]=['count'=>0,'minutes'=>[]];$groups[$staff]['count']++;
                if(!empty($after['started_at'])&&!empty($after['completed_at']))$groups[$staff]['minutes'][]=Carbon::parse($after['started_at'])->diffInSeconds(Carbon::parse($after['completed_at']))/60;
            }
            $headers=['Staff ID','Completed cleaning cycles','Average cleaning minutes'];foreach($groups as $id=>$g)$rows[]=[$id,$g['count'],count($g['minutes'])?round(array_sum($g['minutes'])/count($g['minutes']),2):null];
        } elseif($type==='inspections') {
            app(HousekeepingService::class)->authorize($actor,$business,'hms.housekeeping_inspect');
            $q=DB::table('hms_housekeeping_inspections')->where('business_id',$business)->whereIn('hms_room_id',$roomIds);$date($q,'created_at');
            if(!empty($f['status']))$q->where('decision',$f['status']);if(!empty($f['staff_id']))$q->where('inspector_id',$f['staff_id']);
            if(!empty($f['task_type']))$q->whereIn('task_id',HmsHousekeepingTask::where('business_id',$business)->where('type',$f['task_type'])->select('id'));
            $headers=['Inspection ID','Room','Task ID','Inspector ID','Decision','Time','Checklist revision'];
            $metrics=['approved'=>0,'rejected'=>0];foreach($limited($q->orderBy('id')) as $e){$snapshot=json_decode($e->checklist,true);$rows[]=[$e->id,$roomNames[$e->hms_room_id]??'',$e->task_id,$e->inspector_id,$e->decision,$e->created_at,$snapshot['revision']??null];$metrics[$e->decision]=($metrics[$e->decision]??0)+1;}
            $total=array_sum($metrics);$metrics['pass_percent']=$total?round(100*$metrics['approved']/$total,2):null;
        } elseif(in_array($type,['requests','maintenance'])) {
            $kind=$type==='requests'?'request':'maintenance';$q=app(HmsServiceTicketService::class)->visible($actor,$business,$kind)->whereIn('hms_room_id',$roomIds);$date($q,'received_at');
            if(!empty($f['status']))$q->where('status',$f['status']);if(!empty($f['staff_id']))$q->where('assignee_id',$f['staff_id']);
            $headers=['Reference','Room','Category','Department','Assignee ID','Priority','Status','Received','Due','Resolved / completed'];
            foreach($limited($q->orderBy('id')) as $t)$rows[]=[$t->reference,$roomNames[$t->hms_room_id]??'',$t->category,$t->source_department,$t->assignee_id,$t->priority,$t->status,(string)$t->received_at,(string)$t->due_at,(string)($t->resolved_at??$t->completed_at)];
        } elseif($type==='supplies') {
            app(HmsSupplyService::class)->authorize($actor,$business);
            $q=DB::table('hms_supply_movements as m')->join('hms_supply_items as i','i.id','=','m.item_id')->where('m.business_id',$business)->where('i.business_id',$business)->select('m.*','i.location_id','i.variation_id','i.unit_id');$date($q,'m.created_at');
            if(!empty($f['location_id']))$q->where('i.location_id',$f['location_id']);if(!empty($f['staff_id']))$q->where('m.actor_id',$f['staff_id']);if(!empty($f['status']))$q->where('m.action',$f['status']);
            if(!empty($f['room_id'])||!empty($f['building_id'])||!empty($f['floor_id']))$q->whereIn('m.room_id',$roomIds);
            $headers=['Movement ID','Item ID','Location ID','Variation ID','Base unit ID','Action','Quantity','Custodian ID','Room','Native adjustment ID','Time'];
            foreach($limited($q->orderBy('m.id')) as $m)$rows[]=[$m->id,$m->item_id,$m->location_id,$m->variation_id,$m->unit_id,$m->action,$m->quantity,$m->custodian_id,$roomNames[$m->room_id]??'',$m->native_transaction_id,$m->created_at];
            // Do not sum unrelated units or count custody movements as consumption.
        } else {
            $q=app(HmsLostFoundService::class)->visible($actor,$business);$date($q,$type==='handovers'?'released_at':'found_at');
            if($type==='handovers')$q->whereIn('status',['returned','disposed']);
            if(!empty($f['room_id'])||!empty($f['building_id'])||!empty($f['floor_id']))$q->whereIn('room_id',$roomIds);
            if(!empty($f['status']))$q->where('status',$f['status']);if(!empty($f['staff_id']))$q->where('finder_id',$f['staff_id']);
            $headers=['Reference','Found place','Room','Found at','Storage','Status','Released at','Releasing staff ID'];
            $private=$actor->can('hms.lost_found_guest');if($private)$headers=array_merge($headers,['Recipient','Handover evidence']);
            foreach($limited($q->orderBy('id')) as $i){$row=[$i->reference,$i->found_place,$roomNames[$i->room_id]??'',(string)$i->found_at,$i->storage_location,$i->status,(string)$i->released_at,$i->released_by];if($private)$row=array_merge($row,[$i->recipient,$i->handover_evidence]);$rows[]=$row;}
        }
        abort_if(count($rows)>10000,422,__('hms::lang.hr_narrow'));
        $staffColumn=match($type){'tasks','overdue'=>3,'performance'=>0,'inspections'=>2,'requests','maintenance'=>4,default=>null};
        if($staffColumn!==null){
            $people=\App\User::withTrashed()->where('business_id',$business)->get(['id','first_name','last_name','username'])->keyBy('id');
            $headers[$staffColumn]=match($type){'performance'=>'Staff','inspections'=>'Inspector',default=>'Assigned staff'};
            foreach($rows as &$row){$id=$row[$staffColumn];$person=$people[$id]??null;$row[$staffColumn]=$id?($person?(trim($person->first_name.' '.$person->last_name)?:$person->username).' (#'.$id.')':'#'.$id):'Unassigned';}unset($row);
        }
        return ['filters'=>$f,'headers'=>$headers,'rows'=>$rows,'metrics'=>$metrics+['rows'=>count($rows)],'generated_at'=>$clock->toDateTimeString(),'timezone'=>$zone,'notes'=>$notes];
    }
}
