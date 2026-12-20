<?php
namespace Modules\Hms\Services;
use App\User;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Hms\Entities\{HmsHousekeepingTask,HmsServiceTicket};
use Modules\Hms\Notifications\HousekeepingNotification;
class HousekeepingAlerts
{
    public function record($business,$kind,$id,$version,$event,$reference,bool $dispatch = true): void
    {
        if (!Schema::hasTable('hms_housekeeping_outbox')) return;
        DB::table('hms_housekeeping_outbox')->insertOrIgnore(['business_id'=>$business,'source_kind'=>$kind,'source_id'=>$id,'source_version'=>$version,'event'=>$event,'reference'=>$reference,'created_at'=>now()]);
        if($dispatch)DB::afterCommit(function()use($business){ try{$this->deliver($business);}catch(\Throwable $e){\Log::warning('Housekeeping alert delivery pending retry.', ['business_id'=>$business]);} });
    }
    public function captureOverdue(): void
    {
        if(!Schema::hasTable('hms_housekeeping_outbox'))return;
        foreach(\App\Business::whereIn('id',HmsHousekeepingTask::whereIn('status',HousekeepingTaskService::OPEN)->select('business_id'))->get() as $business) {
            $clock=now($business->time_zone ?: config('app.timezone'))->format('Y-m-d H:i:s');
            HmsHousekeepingTask::where('business_id',$business->id)->whereIn('status',HousekeepingTaskService::OPEN)->where('due_at','<',$clock)->orderBy('id')->chunkById(100,function($tasks){foreach($tasks as $task)$this->record($task->business_id,'task',$task->id,$task->version,'overdue',$task->reference,false);});
        }
    }
    public function target($actor,$event): ?string
    {
        try {
            if ((int)$actor->business_id !== (int)$event->business_id || $actor->status !== 'active' || !$actor->allow_login) return null;
            if ($event->source_kind === 'task') {
                $task=HmsHousekeepingTask::where('business_id',$event->business_id)->findOrFail($event->source_id);
                if($event->event==='overdue' && (!in_array($task->status,HousekeepingTaskService::OPEN) || $task->getRawOriginal('due_at')>=now($actor->business->time_zone ?: config('app.timezone'))->format('Y-m-d H:i:s')))return null;
                if ($actor->can('hms.housekeeping_tasks_all') || ((int)$task->assignee_id===(int)$actor->id && $actor->can('hms.housekeeping_tasks_own'))) {
                    app(HousekeepingTaskService::class)->visible($actor,$event->business_id)->findOrFail($task->id);
                    return route('hms.housekeeping.tasks.show',$task->id);
                }
                if ($actor->can('hms.housekeeping_inspect') && in_array($event->event,['complete','inspection_approved','inspection_rejected'])) {
                    app(HousekeepingService::class)->authorize($actor,$event->business_id,'hms.housekeeping_inspect');
                    return route('hms.housekeeping.inspections.show',$task->id);
                }
                if ($event->event==='inspection_approved' && $actor->can('hms.housekeeping_view')) {
                    app(HousekeepingService::class)->authorize($actor,$event->business_id);
                    return route('hms.housekeeping.board',['room'=>$task->room->room_number]);
                }
            } elseif (in_array($event->source_kind,['request','maintenance'])) {
                app(HmsServiceTicketService::class)->visible($actor,$event->business_id,$event->source_kind)->findOrFail($event->source_id);
                return route('hms.housekeeping.tickets.show',['kind'=>$event->source_kind==='request'?'requests':'maintenance','ticket'=>$event->source_id]);
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {return null;}
        return null;
    }
    public function deliver($business = null): int
    {
        if (!Schema::hasTable('hms_housekeeping_outbox') || !Schema::hasTable('notifications')) return 0;
        $query=DB::table('hms_housekeeping_outbox')->whereNull('delivered_at')->whereNotIn('business_id',DB::table('hms_housekeeping_options')->where('notifications_enabled',false)->select('business_id'))->orderBy('id'); if($business) $query->where('business_id',$business);
        $delivered=0;
        foreach($query->limit(100)->pluck('id') as $id) {
            DB::transaction(function()use($id,&$delivered){
                $event=DB::table('hms_housekeeping_outbox')->where('id',$id)->lockForUpdate()->first();if(!$event || $event->delivered_at)return;
                if(!app(HousekeepingOptions::class)->get($event->business_id)['notifications_enabled']) return;
                DB::table('hms_housekeeping_outbox')->where('id',$id)->increment('attempts');
                foreach(User::where('business_id',$event->business_id)->where('user_type','user')->where('status','active')->where('allow_login',1)->get() as $user) {
                    if(!$this->target($user,$event))continue;
                    $deliveryAt=now($user->business->time_zone ?: config('app.timezone'))->format('Y-m-d H:i:s');
                    $hash=hash('sha256','housekeeping:'.$id.':'.$user->id);
                    $uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-'.substr($hash,12,4).'-'.substr($hash,16,4).'-'.substr($hash,20,12);
                    DB::table('notifications')->insertOrIgnore(['id'=>$uuid,'type'=>HousekeepingNotification::class,'notifiable_type'=>$user->getMorphClass(),'notifiable_id'=>$user->id,'data'=>json_encode(['outbox_id'=>$event->id]),'read_at'=>null,'created_at'=>$deliveryAt,'updated_at'=>$deliveryAt]);
                }
                DB::table('hms_housekeeping_outbox')->where('id',$id)->update(['delivered_at'=>now()]);$delivered++;
            });
        }
        return $delivered;
    }
    public function parsed($actor,$data): ?array
    {
        if(!Schema::hasTable('hms_housekeeping_outbox'))return null;
        $event=DB::table('hms_housekeeping_outbox')->where('business_id',$actor->business_id)->where('id',$data['outbox_id']??0)->first();
        if(!$event || !$this->target($actor,$event))return null;
        return ['msg'=>e(__('hms::lang.ho_alert_message',['reference'=>$event->reference,'event'=>__('hms::lang.ho_event_'.$event->event)])),'icon_class'=>'fas fa-broom bg-blue','link'=>route('hms.housekeeping.alert',$event->id)];
    }
}
