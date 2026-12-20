<?php
namespace Modules\Hms\Services;
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Validation\Rule;
class HousekeepingOptions
{
    public function get($business): array
    {
        $row = Schema::hasTable('hms_housekeeping_options') ? DB::table('hms_housekeeping_options')->where('business_id',$business)->first() : null;
        return $row ? ['task_types'=>json_decode($row->task_types,true),'priorities'=>json_decode($row->priorities,true),'default_due_minutes'=>$row->default_due_minutes,'expected_minutes'=>$row->expected_minutes,'notifications_enabled'=>(bool)$row->notifications_enabled,'qr_enabled'=>(bool)$row->qr_enabled,'version'=>(int)$row->version] : ['task_types'=>HousekeepingTaskService::TYPES,'priorities'=>HousekeepingTaskService::PRIORITIES,'default_due_minutes'=>null,'expected_minutes'=>null,'notifications_enabled'=>true,'qr_enabled'=>false,'version'=>0];
    }
    public function save($actor,$business,array $input): void
    {
        app(HousekeepingService::class)->authorize($actor,$business,'hms.housekeeping_settings');
        $data=Validator::make($input,['version'=>'required|integer|min:0','task_types'=>'required|array|min:1','task_types.*'=>['required',Rule::in(HousekeepingTaskService::TYPES)],'priorities'=>'required|array|min:1','priorities.*'=>['required',Rule::in(HousekeepingTaskService::PRIORITIES)],'default_due_minutes'=>'nullable|integer|min:0|max:10080','expected_minutes'=>'nullable|integer|min:1|max:1440','notifications_enabled'=>'required|boolean','qr_enabled'=>'required|boolean','reason'=>['required','string','max:2000','regex:/\S/u']])->validate();
        // Automated checkout/corrective workflows must remain possible regardless of manual creation choices.
        abort_unless(in_array('checkout',$data['task_types']) && in_array('corrective',$data['task_types']) && in_array('normal',$data['priorities']),422,__('hms::lang.ho_core_types'));
        DB::transaction(function()use($actor,$business,$data){
            \App\Business::whereKey($business)->lockForUpdate()->firstOrFail(); $before=$this->get($business);
            abort_if($before['version']!==(int)$data['version'],409,__('hms::lang.hk_conflict'));
            $createdAt=DB::table('hms_housekeeping_options')->where('business_id',$business)->value('created_at');
            DB::table('hms_housekeeping_options')->updateOrInsert(['business_id'=>$business],['task_types'=>json_encode(array_values(array_unique($data['task_types']))),'priorities'=>json_encode(array_values(array_unique($data['priorities']))),'default_due_minutes'=>$data['default_due_minutes']??null,'expected_minutes'=>$data['expected_minutes']??null,'notifications_enabled'=>$data['notifications_enabled'],'qr_enabled'=>$data['qr_enabled'],'version'=>$data['version']+1,'updated_by'=>$actor->id,'created_at'=>$createdAt??now(),'updated_at'=>now()]);
            $this->audit($actor,$business,'options',$before,$this->get($business),$data['reason']);
        });
    }
    public function audit($actor,$business,$action,$before,$after,$reason): void
    {
        DB::table('hms_housekeeping_operations_audit')->insert(['business_id'=>$business,'actor_id'=>$actor->id,'action'=>$action,'before'=>$before?json_encode($before):null,'after'=>json_encode($after),'reason'=>$reason,'created_at'=>now()]);
    }
}
