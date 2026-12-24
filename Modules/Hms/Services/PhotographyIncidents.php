<?php
namespace Modules\Hms\Services;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB,Validator};
use Modules\Hms\Entities\HmsPhotographySetting as Setting;

class PhotographyIncidents extends PhotographyAccess
{
    public function venues($actor,$business)
    {
        $this->authorize($actor,$business);$q=Setting::where('business_id',$business)->where('kind','venue');
        $allowed=$actor->permitted_locations($business);return $allowed==='all' ? $q : $q->whereIn('location_id',$allowed);
    }
    public function records($actor,$business)
    {
        $this->authorize($actor,$business,'hms.photography_incidents');
        $known=($actor->can('customer.view') || $actor->can('customer.view_own')) ? $this->bookings($actor,$business)->select('id') : [];
        return DB::table('hms_photography_incidents')->where('business_id',$business)->whereIn('venue_id',$this->venues($actor,$business)->select('id'))
            ->where(fn($q)=>$q->whereNull('booking_id')->orWhereIn('booking_id',$known));
    }
    public function save($actor,$business,array $input): int
    {
        $this->authorize($actor,$business,'hms.photography_incidents');
        $v=Validator::make($input,['venue_id'=>'required|integer|min:1','booking_id'=>'nullable|integer|min:1','occurred_at'=>'required|date_format:Y-m-d\TH:i',
            'category'=>'required|string|max:80','description'=>'required|string|max:4000','evidence_note'=>'nullable|string|max:2000','operation_id'=>'required|uuid'])->validate();
        $at=Clock::createFromFormat('!Y-m-d\TH:i',$v['occurred_at'],$this->timezone($business))->utc();abort_if($at>Clock::now('UTC'),422,'Incident time cannot be in the future.');
        $this->venues($actor,$business)->findOrFail($v['venue_id']);
        if(!empty($v['booking_id'])){$b=$this->bookings($actor,$business)->findOrFail($v['booking_id']);abort_unless(in_array((int)$v['venue_id'],array_column(array_column($b->snapshot['lines'],'venue'),'id'),true),422,'Venue does not belong to the selected booking.');}
        $fingerprint=hash('sha256',json_encode([$actor->id,collect($v)->except('operation_id')->sortKeys()->all()]));
        return DB::transaction(function()use($actor,$business,$v,$at,$fingerprint){
            \App\Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $old=DB::table('hms_photography_incidents')->where('business_id',$business)->where('operation_id',$v['operation_id'])->lockForUpdate()->first();
            if($old){abort_unless(hash_equals($old->fingerprint,$fingerprint),409,'Incident reference already used.');abort_unless($this->records($actor,$business)->where('id',$old->id)->first(),404);return $old->id;}
            $id=DB::table('hms_photography_incidents')->insertGetId(['business_id'=>$business,'venue_id'=>$v['venue_id'],'booking_id'=>$v['booking_id'] ?? null,
                'occurred_at'=>$at->format('Y-m-d H:i:s'),'category'=>$v['category'],'description'=>$v['description'],'evidence_note'=>$v['evidence_note'] ?? null,
                'state'=>'open','reported_by'=>$actor->id,'operation_id'=>$v['operation_id'],'fingerprint'=>$fingerprint,'version'=>1,'created_at'=>now(),'updated_at'=>now()]);
            $this->audit($actor,$business,'incident_reported',['incident_id'=>$id,'venue_id'=>$v['venue_id'],'reason'=>$v['category']],null,$v['booking_id'] ?? null);return $id;
        });
    }
    public function resolve($actor,$business,$id,array $input): void
    {
        $this->authorize($actor,$business,'hms.photography_incident_resolve');
        $v=Validator::make($input,['version'=>'required|integer|min:1','resolution'=>'required|string|max:4000'])->validate();
        DB::transaction(function()use($actor,$business,$id,$v){
            $row=$this->records($actor,$business)->where('id',$id)->lockForUpdate()->first();abort_unless($row,404);
            abort_unless($row->state==='open' && (int)$row->version===(int)$v['version'],409,'Incident changed. Reload it.');
            DB::table('hms_photography_incidents')->where('id',$id)->update(['state'=>'resolved','resolution'=>$v['resolution'],'resolved_by'=>$actor->id,'resolved_at'=>now(),'version'=>$row->version+1,'updated_at'=>now()]);
            $this->audit($actor,$business,'incident_resolved',['incident_id'=>$id,'before'=>$row,'resolution'=>$v['resolution']],null,$row->booking_id);
        });
    }
}
