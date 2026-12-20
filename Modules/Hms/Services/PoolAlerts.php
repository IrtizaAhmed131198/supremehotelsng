<?php
namespace Modules\Hms\Services;
use App\User;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Schema};
use Modules\Hms\Entities\{HmsPoolFacility as Facility,HmsPoolBooking as Booking};
use Modules\Hms\Notifications\PoolNotification;

class PoolAlerts
{
    public function record($business,$facility,$kind,$id,$version,$event,$reference,bool $dispatch=true): void
    {
        if(!Schema::hasTable('hms_pool_outbox') || !Facility::where('business_id',$business)->whereKey($facility)->where('notifications_enabled',true)->exists())return;
        DB::table('hms_pool_outbox')->insertOrIgnore(['business_id'=>$business,'facility_id'=>$facility,'source_kind'=>$kind,'source_id'=>$id,'source_version'=>$version,'event'=>$event,'reference'=>$reference,'created_at'=>Clock::now('UTC')->format('Y-m-d H:i:s')]);
        if($dispatch)DB::afterCommit(function()use($business){try{$this->deliver($business);}catch(\Throwable $e){\Log::warning('Pool in-app alerts awaiting retry.',['business_id'=>$business]);}});
    }
    public function target($actor,$event): ?string
    {
        try{
            if((int)$actor->business_id!==(int)$event->business_id || $actor->status!=='active' || !$actor->allow_login)return null;
            app(PoolService::class)->facilities($actor,$event->business_id)->findOrFail($event->facility_id);
            if($event->source_kind==='booking'){
                if(!$actor->can('hms.pool_reception') && !$actor->can('hms.pool_book') && !$actor->can('hms.pool_collect') && !$actor->can('hms.pool_refund'))return null;
                $b=app(PoolReception::class)->booking($actor,$event->business_id,$event->source_id);
                if(in_array($event->event,['session_ending','overdue_exit'])){
                    $inside=DB::table('hms_pool_attendances')->where('booking_id',$b->id)->whereRaw('adults + children > exited_adults + exited_children')->exists();
                    $now=Clock::now('UTC')->format('Y-m-d H:i:s');if(!$inside || ($event->event==='overdue_exit' && $now<$b->ends_at))return null;
                }
                return route('hms.pool.show',$b->id);
            }
            if($actor->can('hms.pool_safety') || $actor->can('hms.pool_release') || $actor->can('hms.pool_closures') || $actor->can('hms.pool_incidents'))return route('hms.pool.safety',['facility_id'=>$event->facility_id]);
            if($actor->can('hms.pool_reception'))return route('hms.pool.reception',['facility_id'=>$event->facility_id]);
        }catch(\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Database\Eloquent\ModelNotFoundException $e){return null;}
        return null;
    }
    public function deliver($business=null): int
    {
        if(!Schema::hasTable('hms_pool_outbox') || !Schema::hasTable('notifications'))return 0;
        $q=DB::table('hms_pool_outbox')->whereNull('delivered_at')->whereIn('facility_id',Facility::where('notifications_enabled',true)->select('id'))->orderBy('id');if($business)$q->where('business_id',$business);$count=0;
        foreach($q->limit(100)->pluck('id') as $id)DB::transaction(function()use($id,&$count){
            $event=DB::table('hms_pool_outbox')->where('id',$id)->lockForUpdate()->first();if(!$event || $event->delivered_at || !Facility::whereKey($event->facility_id)->where('notifications_enabled',true)->exists())return;
            DB::table('hms_pool_outbox')->where('id',$id)->increment('attempts');
            foreach(User::where('business_id',$event->business_id)->where('user_type','user')->where('status','active')->where('allow_login',1)->get() as $user){
                if(!$this->target($user,$event))continue;$hash=hash('sha256','pool:'.$id.':'.$user->id);$uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-'.substr($hash,12,4).'-'.substr($hash,16,4).'-'.substr($hash,20,12);
                $time=Clock::now(app(PoolService::class)->timezone($event->business_id))->format('Y-m-d H:i:s');
                DB::table('notifications')->insertOrIgnore(['id'=>$uuid,'type'=>PoolNotification::class,'notifiable_type'=>$user->getMorphClass(),'notifiable_id'=>$user->id,'data'=>json_encode(['outbox_id'=>$id]),'read_at'=>null,'created_at'=>$time,'updated_at'=>$time]);
            }
            DB::table('hms_pool_outbox')->where('id',$id)->update(['delivered_at'=>Clock::now('UTC')->format('Y-m-d H:i:s')]);$count++;
        });
        return $count;
    }
    public function capture(): void
    {
        if(!Schema::hasTable('hms_pool_outbox'))return;
        $now=Clock::now('UTC');
        foreach(Facility::where('notifications_enabled',true)->get() as $f){
            Booking::where('facility_id',$f->id)->whereIn('id',DB::table('hms_pool_attendances')->where('facility_id',$f->id)->whereRaw('adults + children > exited_adults + exited_children')->select('booking_id'))->orderBy('id')->chunkById(100,function($rows)use($f,$now){
                foreach($rows as $b){$end=Clock::parse($b->ends_at,'UTC');$event=$end<=$now?'overdue_exit':($f->session_warning_minutes && $end<=$now->addMinutes($f->session_warning_minutes)?'session_ending':null);
                    if($event)$this->record($b->business_id,$f->id,'booking',$b->id,$b->version,$event,$b->reference,false);
                }
            });
        }
    }
    public function parsed($actor,$data): ?array
    {
        if(!Schema::hasTable('hms_pool_outbox'))return null;
        $event=DB::table('hms_pool_outbox')->where('business_id',$actor->business_id)->where('id',$data['outbox_id']??0)->first();if(!$event || !$this->target($actor,$event))return null;
        return ['msg'=>e($event->reference.' · '.ucfirst(str_replace('_',' ',$event->event))),'icon_class'=>'fas fa-swimming-pool bg-blue','link'=>route('hms.pool.alert',$event->id)];
    }
}
