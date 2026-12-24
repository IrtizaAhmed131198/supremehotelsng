<?php
namespace Modules\Hms\Services;

use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB, Validator};
use Modules\Hms\Entities\{HmsPhotographySetting as Setting, HmsPhotographyBooking as Booking};

class PhotographyBooking extends PhotographyAccess
{
    public function units($decimal): int
    {
        $parts=explode('.',(string)$decimal,2);
        return (int)$parts[0]*10000+(int)str_pad($parts[1] ?? '',4,'0');
    }
    private function decimal(int $units): string { return sprintf('%d.%04d',intdiv($units,10000),$units%10000); }
    private function percent(int $amount,$percent): int
    {
        $rate=$this->units($percent);
        return intdiv($amount,1000000)*$rate+intdiv(($amount%1000000)*$rate+500000,1000000);
    }

    private function input(array $input): array
    {
        $v=Validator::make($input,[
            'category_id'=>'required|integer|min:1','venue_ids'=>'required|array|min:1|max:10','venue_ids.*'=>'integer|min:1|distinct',
            'contact_id'=>'required|integer|min:1','stay_id'=>'nullable|integer|min:1','visitor_type'=>'required|in:external,in_house',
            'starts_at'=>'required|date_format:Y-m-d\TH:i','ends_at'=>'required|date_format:Y-m-d\TH:i|after:starts_at',
            'people'=>'required|integer|between:1,10000','crew'=>'required|integer|between:0,10000',
            'equipment'=>'present|array|max:30','equipment.*.name'=>'required|string|max:60|distinct',
            'equipment.*.quantity'=>'required|integer|between:1,10000',
        ])->validate();
        foreach (['category_id','contact_id','people','crew'] as $key) $v[$key]=(int)$v[$key];
        $v['stay_id']=empty($v['stay_id']) ? null : (int)$v['stay_id'];
        $v['venue_ids']=array_map('intval',$v['venue_ids']);sort($v['venue_ids']);
        $v['equipment']=array_map(fn($e)=>['name'=>trim($e['name']),'quantity'=>(int)$e['quantity']],$v['equipment']);
        usort($v['equipment'],fn($a,$b)=>strcmp($a['name'],$b['name']));
        abort_if(count(array_unique(array_column($v['equipment'],'name'))) !== count($v['equipment']),422,'Equipment names must be unique.');
        return $v;
    }

    public function availability(Setting $venue, string $start, string $end, bool $locked=false,?int $exclude=null): array
    {
        $q=DB::table('hms_photography_booking_venues as pv')->join('hms_photography_bookings as b','b.id','=','pv.booking_id')
            ->where('pv.venue_id',$venue->id)->where('b.business_id',$venue->business_id)
            ->whereIn('b.status',['reserved','pending_approval','in_progress','completed'])->where('pv.starts_at','<',$end)->where('pv.buffered_end','>',$start);
        if($exclude)$q->where('b.id','!=',$exclude);
        if($locked)$q->lockForUpdate();
        $rows=$q->get(['b.id','pv.starts_at','pv.buffered_end','pv.people']);
        // An overdue group is physically present until its real exit. Extend its
        // occupancy interval rather than silently releasing at the permit expiry.
        $overdue=DB::table('hms_photography_sessions as s')->join('hms_photography_bookings as b','b.id','=','s.booking_id')
            ->join('hms_photography_booking_venues as pv','pv.booking_id','=','b.id')->where('pv.venue_id',$venue->id)
            ->where('b.business_id',$venue->business_id)->whereNull('s.ended_at')->where('b.ends_at','<=',Clock::now('UTC')->format('Y-m-d H:i:s'));
        if($exclude)$overdue->where('b.id','!=',$exclude);if($locked)$overdue->lockForUpdate();
        foreach($overdue->get(['b.id','pv.starts_at','pv.people']) as $present){$rows=$rows->reject(fn($row)=>$row->id===$present->id);$rows->push((object)['id'=>$present->id,'starts_at'=>$present->starts_at,'buffered_end'=>$end,'people'=>$present->people]);}
        $events=[];
        foreach($rows as $b){$events[]=[max($start,$b->starts_at),(int)$b->people];$events[]=[min($end,$b->buffered_end),-(int)$b->people];}
        usort($events,fn($a,$b)=>strcmp($a[0],$b[0]) ?: $a[1]<=>$b[1]);
        $peak=$count=0;foreach($events as $event){$count+=$event[1];$peak=max($peak,$count);}
        return ['reserved'=>$peak,'remaining'=>$venue->config['exclusive'] && $rows->count() ? 0 : max(0,$venue->config['capacity']-$peak)];
    }

    private function operatingWindow(Setting $venue, Clock $start, Clock $end): array
    {
        $c=$venue->config;
        // An overnight venue belongs to the opening day's weekday and blocked date.
        $date=$start->toDateString();
        if($c['closes']<$c['opens'] && $start->format('H:i')<$c['closes'])$date=$start->subDay()->toDateString();
        $open=Clock::createFromFormat('!Y-m-d H:i',$date.' '.$c['opens'],$start->timezone);
        $close=Clock::createFromFormat('!Y-m-d H:i',$date.' '.$c['closes'],$start->timezone);
        if($close<=$open)$close=$close->addDay();
        $buffered=$end->addMinutes($c['buffer_minutes']);
        abort_unless($start>=$open && $buffered<=$close && in_array($open->isoWeekday(),$c['weekdays'],true),422,'Selected time is outside venue operating hours (including buffer).');
        for($d=$start->startOfDay();$d<$buffered;$d=$d->addDay())abort_if(in_array($d->toDateString(),$c['blocked_dates'],true),422,'Venue is blocked on this date.');
        abort_if(in_array($date,$c['blocked_dates'],true),422,'Venue is blocked on its opening date.');
        return ['operating_date'=>$date,'buffered_end'=>$buffered->utc()->format('Y-m-d H:i:s')];
    }

    private function applicable($actor,$business,$kind,$venue,$category,$date,$minutes,$visitor,bool $locked)
    {
        $q=$this->settings($actor,$business,$kind)->where('active',true)->orderBy('id');
        if($locked)$q->lockForUpdate();
        $matches=$q->get()->filter(function($r)use($venue,$category,$date,$minutes,$visitor,$kind){
            $c=$r->config;
            if((int)$c['venue_id']!==$venue->id || (int)$c['category_id']!==$category->id || $date<$c['effective_from'] || $date>$c['effective_to'] || $minutes<$c['min_minutes'] || $minutes>$c['max_minutes'])return false;
            if($kind==='rate')return $c['visitor_type']===$visitor && in_array(Clock::parse($date)->isoWeekday(),$c['weekdays'],true)
                && (!$c['special_dates'] || in_array($date,$c['special_dates'],true));
            return $visitor==='in_house';
        })->sortByDesc(fn($r)=>(int)$r->config['priority']);
        $rule=$matches->first();
        if($rule)abort_if($matches->filter(fn($r)=>(int)$r->config['priority']===(int)$rule->config['priority'])->count()>1,422,'Multiple '.$kind.' rules have equal priority. Ask an administrator to resolve them.');
        return $rule;
    }

    public function quote($actor,$business,array $input,bool $locked=false,?Booking $amendment=null): array
    {
        $this->authorize($actor,$business,$amendment ? 'hms.photography_view' : 'hms.photography_book');
        $v=$this->input($input);$zone=$this->timezone($business);
        $start=Clock::createFromFormat('!Y-m-d\TH:i',$v['starts_at'],$zone);
        $end=Clock::createFromFormat('!Y-m-d\TH:i',$v['ends_at'],$zone);
        abort_unless($start->format('Y-m-d\TH:i')===$v['starts_at'] && $end->format('Y-m-d\TH:i')===$v['ends_at'],422,'The selected local time does not exist.');
        $minutes=$start->diffInMinutes($end);
        abort_if((!$amendment && $start<Clock::now($zone)) || $start>Clock::now($zone)->addYear() || $minutes<1 || $minutes>1440,422,'Choose a booking within one year, lasting at most 24 hours.');
        abort_if($v['people']+$v['crew']>10000,422,'Participants and crew together must not exceed 10,000.');
        $categoryQuery=$this->settings($actor,$business,'category');if($locked)$categoryQuery->lockForUpdate();
        $category=$categoryQuery->findOrFail($v['category_id']);abort_unless($category->active,422,'Category is inactive.');
        $venuesQuery=$this->settings($actor,$business,'venue')->whereIn('id',$v['venue_ids'])->orderBy('id');if($locked)$venuesQuery->lockForUpdate();
        $venues=$venuesQuery->get();abort_unless($venues->count()===count($v['venue_ids']),404);
        abort_unless($venues->pluck('location_id')->unique()->count()===1,422,'All venues must use the same accounting location. Make separate bookings for different locations.');
        $guestQuery=$this->contacts($actor,$business)->where('contacts.id',$v['contact_id']);if($locked)$guestQuery->lockForUpdate();$guestQuery->firstOrFail();
        if($v['visitor_type']==='in_house') {
            $stayQuery=$this->stays($business,$v['contact_id'])->where('id',$v['stay_id'] ?? 0);if($locked)$stayQuery->lockForUpdate();$stay=$stayQuery->first();
            abort_unless($stay,422,'Select this guest’s active checked-in stay.');
            // Native HMS scheduled stay dates are stored as business-local times.
            abort_unless(!empty($stay->hms_booking_arrival_date_time) && !empty($stay->hms_booking_departure_date_time)
                && $start>=Clock::parse($stay->hms_booking_arrival_date_time,$zone) && $end<=Clock::parse($stay->hms_booking_departure_date_time,$zone),422,'Photography must fit within the linked active stay.');
        } else abort_if($v['stay_id'],422,'External visitors cannot use an in-house stay.');
        $currency=DB::table('business')->join('currencies','currencies.id','=','business.currency_id')->where('business.id',$business)->first(['currencies.id','currencies.code']);
        abort_unless($currency,422,'Configure the business currency.');
        $lines=[];$total=$deposit=0;$approval=false;$capacity=[];
        foreach($venues as $venue) {
            $c=$venue->config;
            abort_unless($venue->active && $c['state']!=='prohibited' && in_array($category->id,$c['category_ids'],true),422,'Venue is inactive, prohibited, or does not allow this activity.');
            foreach($v['equipment'] as $e)abort_unless(in_array($e['name'],$c['equipment'],true),422,'Equipment is not permitted at '.$venue->name.'.');
            $window=$this->operatingWindow($venue,$start,$end);
            $available=$this->availability($venue,$start->utc()->format('Y-m-d H:i:s'),$window['buffered_end'],$locked,$amendment?->id);
            abort_if($available['remaining']<$v['people']+$v['crew'],422,'Venue capacity/conflict: '.$venue->name.'.');
            $capacity[$venue->id]=$available;
            $rate=$this->applicable($actor,$business,'rate',$venue,$category,$window['operating_date'],$minutes,$v['visitor_type'],$locked);
            abort_unless($rate,422,'No configured rate matches '.$venue->name.'. Missing rates never imply free use.');
            $r=$rate->config;$price=$this->units($r['price']);
            $base=$price;
            if($r['mode']==='hourly')$base=$price*(int)ceil($minutes/60);
            if($r['mode']==='person')$base=$price*($v['people']+$v['crew']);
            $extras=max(0,$v['people']+$v['crew']-(int)$r['included_people'])*$this->units($r['extra_person_price'])
                +max(0,array_sum(array_column($v['equipment'],'quantity'))-(int)$r['included_equipment'])*$this->units($r['equipment_price']);
            $exemption=$this->applicable($actor,$business,'exemption',$venue,$category,$window['operating_date'],$minutes,$v['visitor_type'],$locked);
            $waiver=$exemption ? $this->percent($base+$extras,$exemption->config['waiver_percent']) : 0;
            $net=$base+$extras-$waiver;$service=$this->percent($net,$r['service_percent']);$taxPercent='0';$taxName=null;
            if(!empty($r['tax_id'])) {
                $taxQuery=\App\TaxRate::where('business_id',$business);if($locked)$taxQuery->lockForUpdate();$tax=$taxQuery->findOrFail($r['tax_id']);
                $taxPercent=$tax->amount;$taxName=$tax->name;
                abort_unless(Validator::make(['amount'=>(string)$taxPercent],['amount'=>'required|numeric|between:0,100|regex:/^\d+(\.\d{1,4})?$/'])->passes(),422,'Tax percentage is outside the supported range. Ask an administrator to review it.');
            }
            $tax=$this->percent($net+$service,$taxPercent);$lineTotal=$net+$service+$tax;
            $lineDeposit=min($this->units($r['deposit']),$lineTotal);
            $approval=$approval || $c['state']==='restricted' || $c['approval_required'] || ($exemption && $exemption->config['approval_required']);
            $lines[]=['venue'=>$venue->toArray(),'rate'=>$rate->toArray(),'exemption'=>$exemption ? $exemption->toArray() : null,
                'operating_date'=>$window['operating_date'],'buffered_end'=>$window['buffered_end'],
                'base'=>$this->decimal($base),'extras'=>$this->decimal($extras),'waiver'=>$this->decimal($waiver),
                'service'=>$this->decimal($service),'tax'=>$this->decimal($tax),'tax_percent'=>(string)$taxPercent,'tax_name'=>$taxName,
                'total'=>$this->decimal($lineTotal),'deposit'=>$this->decimal($lineDeposit)];
            $total+=$lineTotal;$deposit+=$lineDeposit;
        }
        abort_if($total>999999999999999999,422,'Quoted total exceeds the supported amount. Split this booking.');
        $snapshot=['input'=>$v,'timezone'=>$zone,'currency'=>['id'=>$currency->id,'code'=>$currency->code],
            'category'=>$category->toArray(),'lines'=>$lines,'minutes'=>$minutes,'approval_required'=>(bool)$approval,
            'total'=>$this->decimal($total),'deposit'=>$this->decimal($deposit),'payment_requirement'=>$total>0 ? 'payment_pending' : 'configured_guest_exemption',
            'hourly_rounding'=>'each_started_hour','waiver_basis'=>'base_and_extras_before_service_and_tax',
            'capacity_policy'=>'pending_approval_and_reserved_hold_capacity_including_buffer'];
        return ['snapshot'=>$snapshot,'token'=>hash('sha256',json_encode($snapshot)),'availability'=>$capacity];
    }

    public function reserve($actor,$business,array $input): Booking
    {
        $this->authorize($actor,$business,'hms.photography_book');
        $v=$this->input($input);
        $extra=Validator::make($input,['creation_key'=>'required|uuid','quote_token'=>'required|string|size:64',
            'activity'=>'required|string|max:1000','notes'=>'nullable|string|max:3000','policy_ack'=>'required|accepted'])->validate();
        $fingerprint=hash('sha256',json_encode($v+['activity'=>$extra['activity'],'notes'=>$extra['notes'] ?? null]));
        $retry=function()use($actor,$business,$extra,$fingerprint){
            $existing=$this->bookings($actor,$business)->where('creation_key',$extra['creation_key'])->first();
            if($existing)abort_unless(hash_equals($existing->fingerprint,$fingerprint),409,'This submission reference was already used with different booking details.');
            return $existing;
        };
        if($existing=$retry())return $existing;
        try {
            return DB::transaction(function()use($actor,$business,$v,$extra,$fingerprint,$retry){
                $this->settings($actor,$business,'category')->lockForUpdate()->findOrFail($v['category_id']);
                $this->settings($actor,$business,'venue')->whereIn('id',$v['venue_ids'])->orderBy('id')->lockForUpdate()->get();
                // A second request may have waited for the same venue/category locks.
                $existing=Booking::where('business_id',$business)->where('creation_key',$extra['creation_key'])->lockForUpdate()->first();
                if($existing){abort_unless(hash_equals($existing->fingerprint,$fingerprint),409);return $existing;}
                $quote=$this->quote($actor,$business,$v,true);
                abort_unless(hash_equals($quote['token'],$extra['quote_token']),409,'Quote changed. Review the latest quote before saving.');
                $snapshot=$quote['snapshot'];$zone=$snapshot['timezone'];
                $b=Booking::create(['business_id'=>$business,'category_id'=>$v['category_id'],'contact_id'=>$v['contact_id'],
                    'stay_id'=>$v['stay_id'],'visitor_type'=>$v['visitor_type'],'operating_date'=>substr($v['starts_at'],0,10),
                    'starts_at'=>Clock::parse($v['starts_at'],$zone)->utc()->format('Y-m-d H:i:s'),
                    'ends_at'=>Clock::parse($v['ends_at'],$zone)->utc()->format('Y-m-d H:i:s'),
                    'people'=>$v['people'],'crew'=>$v['crew'],'equipment'=>$v['equipment'],'total'=>$snapshot['total'],
                    'status'=>$snapshot['approval_required'] ? 'pending_approval' : 'reserved','payment_status'=>'pending',
                    'snapshot'=>$snapshot,'activity'=>$extra['activity'],'notes'=>$extra['notes'] ?? null,'creation_key'=>$extra['creation_key'],
                    'fingerprint'=>$fingerprint,'created_by'=>$actor->id,'policy_ack_at'=>now(),'version'=>1]);
                foreach($snapshot['lines'] as $line)DB::table('hms_photography_booking_venues')->insert([
                    'booking_id'=>$b->id,'venue_id'=>$line['venue']['id'],'starts_at'=>$b->starts_at,
                    'buffered_end'=>$line['buffered_end'],'people'=>$b->people+$b->crew]);
                $this->audit($actor,$business,'reserved',['status'=>$b->status,'total'=>$b->total,'snapshot'=>$snapshot],null,$b->id);
                return $b;
            },3);
        } catch(\Illuminate\Database\QueryException $e) {
            if(in_array((string)$e->getCode(),['23000','23505'])) {
                if($existing=$retry())return $existing;
                abort(409,'Submission reference already used. Reload and try again.');
            }
            throw $e;
        }
    }
}
