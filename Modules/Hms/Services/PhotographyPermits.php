<?php
namespace Modules\Hms\Services;

use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;
use Modules\Hms\Entities\{HmsPhotographyBooking as Booking, HmsPhotographyPermit as Permit, HmsPhotographySetting as Setting};

class PhotographyPermits extends PhotographyAccess
{
    public function clearance(Booking $b): ?string
    {
        if(!in_array($b->status,['reserved','in_progress']))return 'Booking is not approved and reserved.';
        if($b->snapshot['approval_required'] && !$b->approved_at)return 'Booking approval is required.';
        foreach(PhotographyContract::snapshot($b)['lines'] as $line)if($line['exemption'] && $line['exemption']['config']['approval_required'] && !$b->exemption_approved_at)return 'Guest exemption approval is required.';
        $money=app(PhotographyBilling::class)->balance($b,true);
        if($money['gross']>0)return $money['due']===0 ? null : 'Full payment is required. A deposit or partial payment does not clear a permit.';
        if(!$b->exemption_approved_at || !$b->exemption_approved_by)return 'Authorised approval of the full guest exemption is required.';
        foreach(PhotographyContract::snapshot($b)['lines'] as $line)if(empty($line['exemption']) || PhotographyBilling::units($line['exemption']['config']['waiver_percent'])!==1000000)return 'A configured full guest exemption is required for every venue.';
        return null;
    }

    public function mutate($actor,Booking $b,$venues,array $v): array
    {
        $p=Permit::where('business_id',$b->business_id)->where('booking_id',$b->id)->lockForUpdate()->first();
        $before=$p ? $p->toArray() : null;
        if(in_array($v['action'],['issue','resume'])){
            abort_if($b->ends_at<=Clock::now('UTC')->format('Y-m-d H:i:s'),422,'The permit window has ended.');
            $workflow=app(PhotographyWorkflow::class);
            $problem=$workflow->venueEligibility($b,$venues) ?: $workflow->guestEligibility($b) ?: $this->clearance($b);
            abort_if($problem!==null,422,$problem ?? 'Permit cannot be issued.');
        }
        switch($v['action']){
            case 'issue':
                abort_if($p,422,'A permit already exists. Use the existing permit and its status controls.');
                $contract=PhotographyContract::snapshot($b);
                $snapshot=['booking_reference'=>$b->reference,'category'=>$contract['category']['name'],'activity'=>$b->activity,
                    'starts_at'=>$b->starts_at,'ends_at'=>$b->ends_at,'timezone'=>$b->snapshot['timezone'],'people'=>(int)$b->people,'crew'=>(int)$b->crew,
                    'equipment'=>$b->equipment,'venues'=>collect($contract['lines'])->map(fn($line)=>['id'=>$line['venue']['id'],'name'=>$line['venue']['name'],
                        'rules'=>$line['venue']['config']['rules']])->all(),'payment_clearance'=>PhotographyBilling::units($b->total)>0 ? 'fully_paid' : 'approved_full_exemption',
                    'approved_by'=>$b->approved_by,'exemption_approved_by'=>$b->exemption_approved_by,'policy'=>'full_payment_or_approved_full_exemption'];
                $p=Permit::create(['business_id'=>$b->business_id,'booking_id'=>$b->id,'reference'=>'PHOTO-P-'.strtoupper((string)Str::uuid()),
                    'state'=>'active','issued_by'=>$actor->id,'issued_at'=>now(),'snapshot'=>$snapshot,'version'=>1]);break;
            case 'suspend':
                abort_unless($p && $p->state==='active',422,'Only an active permit may be suspended.');$p->state='suspended';$p->version++;$p->save();break;
            case 'resume':
                abort_unless($p && $p->state==='suspended',422,'Only a suspended permit may be resumed.');$p->state='active';$p->version++;$p->save();break;
            case 'revoke':
                abort_unless($p && in_array($p->state,['active','suspended']),422,'Permit is already revoked or has not been issued.');$p->state='revoked';$p->version++;$p->save();break;
            default: abort(422);
        }
        $this->audit($actor,$b->business_id,'permit_'.$v['action'],['before'=>$before,'after'=>$p->toArray(),'reason'=>$v['reason']],null,$b->id);
        return ['permit_id'=>$p->id,'permit_reference'=>$p->reference,'permit_state'=>$p->state];
    }

    private function verificationContext($actor,$business,string $reference): array
    {
        $this->authorize($actor,$business,'hms.photography_verify');
        Validator::make(['reference'=>$reference],['reference'=>'required|string|max:60'])->validate();
        $p=Permit::where('business_id',$business)->where('reference',strtoupper(trim($reference)))->firstOrFail();
        $b=Booking::where('business_id',$business)->findOrFail($p->booking_id);
        $ids=array_column($p->snapshot['venues'],'id');
        $q=Setting::where('business_id',$business)->where('kind','venue')->whereIn('id',$ids);
        $allowed=$actor->permitted_locations($business);if($allowed!=='all')$q->whereIn('location_id',$allowed);
        $venues=$q->get();abort_unless($venues->count()===count($ids),404);
        return [$p,$b,$venues];
    }

    public function verify($actor,$business,string $reference): array
    {
        return DB::transaction(function()use($actor,$business,$reference){
            [$p,$b,$venues]=$this->verificationContext($actor,$business,$reference);
            $status='Valid';$reason=null;$now=Clock::now('UTC')->format('Y-m-d H:i:s');
            if(in_array($b->status,['cancelled','rejected']))$status='Cancelled';
            elseif(in_array($b->status,['completed','no_show']))$status=$b->status==='completed' ? 'Completed' : 'No Show';
            elseif($p->state==='revoked')$status='Revoked';
            elseif($p->state==='suspended')$status='Suspended';
            elseif($now>=$b->ends_at)$status='Expired';
            else {
                $workflow=app(PhotographyWorkflow::class);
                $reason=$workflow->venueEligibility($b,$venues) ?: $workflow->guestEligibility($b);
                if(!$reason){
                    $activeLocations=\App\BusinessLocation::where('business_id',$business)->active()->whereIn('id',$venues->pluck('location_id'))->count();
                    if($activeLocations!==$venues->pluck('location_id')->unique()->count())$reason='Venue location is inactive.';
                }
                try{$reason=$reason ?: $this->clearance($b);}catch(\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Database\Eloquent\ModelNotFoundException $e){$reason='Booking clearance requires review.';}
                if($reason)$status='Suspended';elseif($now<$b->starts_at)$status='Not Yet Valid';
            }
            // A security user gets operational limits, never customer IDs, contact
            // details, payment amounts, accounts or the private approval/audit data.
            return ['reference'=>$p->reference,'status'=>$status,'checked_at'=>Clock::now('UTC')->toIso8601String(),
                'category'=>$p->snapshot['category'],'activity'=>$p->snapshot['activity'],'venues'=>$p->snapshot['venues'],
                'starts_at'=>$p->snapshot['starts_at'],'ends_at'=>$p->snapshot['ends_at'],'timezone'=>$p->snapshot['timezone'],
                'people'=>$p->snapshot['people'],'crew'=>$p->snapshot['crew'],'equipment'=>$p->snapshot['equipment'],
                'message'=>$status==='Valid' ? 'Within the permitted time and operational limits.' : 'Entry is not authorised. Contact the Photography desk.'];
        });
    }
}
