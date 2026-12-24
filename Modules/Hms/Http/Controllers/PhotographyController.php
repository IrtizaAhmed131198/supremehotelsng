<?php
namespace Modules\Hms\Http\Controllers;

use Carbon\CarbonImmutable as Clock;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hms\Services\{PhotographyAccess, PhotographySettings, PhotographyBooking};

class PhotographyController extends Controller
{
    private function context(Request $r): array { return [$r->user(),(int)$r->session()->get('user.business_id')]; }
    private function page($view,array $data) { return response()->view('hms::photography.'.$view,$data)->header('Cache-Control','no-store, private'); }

    public function index(Request $r,PhotographyBooking $s)
    {
        [$a,$b]=$this->context($r);
        $r->validate(['date'=>'nullable|date_format:Y-m-d','venue_id'=>'nullable|integer|min:1','category_id'=>'nullable|integer|min:1',
            'visitor_type'=>'nullable|in:in_house,external','status'=>'nullable|in:reserved,pending_approval,rejected,in_progress,completed,no_show,cancelled']);
        $zone=$s->timezone($b);$date=$r->input('date',Clock::now($zone)->toDateString());
        $venues=$s->settings($a,$b,'venue')->orderBy('sort_order')->orderBy('name')->get();
        $categories=$s->settings($a,$b,'category')->orderBy('sort_order')->orderBy('name')->get();
        if($r->filled('venue_id'))$s->settings($a,$b,'venue')->findOrFail($r->venue_id);
        $start=Clock::parse($date,$zone)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $end=Clock::parse($date,$zone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s');
        $q=$s->bookings($a,$b)->where('starts_at','<',$end)->where('ends_at','>',$start);
        if($r->filled('venue_id'))$q->whereIn('id',DB::table('hms_photography_booking_venues')->where('venue_id',$r->venue_id)->select('booking_id'));
        foreach(['category_id','visitor_type','status'] as $field)if($r->filled($field))$q->where($field,$r->input($field));
        $totals=['bookings'=>(clone $q)->count(),'pending'=>(clone $q)->where('status','pending_approval')->count(),
            'unpaid'=>(clone $q)->where('status','reserved')->whereIn('payment_status',['pending','partial'])->where('total','>',0)->count(),'exempt'=>(clone $q)->where('status','reserved')->where('total',0)->count()];
        $open=(clone $q)->whereIn('id',DB::table('hms_photography_sessions')->where('business_id',$b)->whereNull('ended_at')->select('booking_id'));
        $totals['active']=(clone $open)->count();
        $totals['overdue']=(clone $open)->where('ends_at','<=',Clock::now('UTC')->format('Y-m-d H:i:s'))->count();
        $billedSummary=null;$summaryLimited=false;
        if($a->can('hms.photography_reports') && $a->can('hms.photography_financial_reports')){
            $summaryLimited=$totals['bookings']>2000;
            if(!$summaryLimited){
                $billedSummary=app(\Modules\Hms\Services\PhotographyDashboard::class)->billed((clone $q)->get(),$b);
            }
        }
        $bookings=$q->orderBy('starts_at')->paginate(30)->withQueryString();
        // Anonymous occupied intervals include other staff's customers, so restricted
        // contact access cannot hide a real venue conflict. No booking identifiers leak.
        $calendar=DB::table('hms_photography_booking_venues as pv')->join('hms_photography_bookings as b','b.id','=','pv.booking_id')
            ->where('b.business_id',$b)->whereIn('pv.venue_id',$venues->pluck('id'))->whereIn('b.status',['reserved','pending_approval','in_progress','completed'])
            ->where('pv.starts_at','<',$end)->where('pv.buffered_end','>',$start)->orderBy('pv.starts_at');
        if($r->filled('venue_id'))$calendar->where('pv.venue_id',$r->venue_id);
        $calendar=$calendar->limit(2001)->get(['b.id','pv.venue_id','pv.starts_at','pv.buffered_end','pv.people']);
        if($date>=Clock::now($zone)->toDateString()){
            $present=DB::table('hms_photography_sessions as s')->join('hms_photography_bookings as b','b.id','=','s.booking_id')->join('hms_photography_booking_venues as pv','pv.booking_id','=','b.id')
                ->where('s.business_id',$b)->whereIn('pv.venue_id',$venues->pluck('id'))->whereNull('s.ended_at')->where('b.ends_at','<=',Clock::now('UTC')->format('Y-m-d H:i:s'));
            if($r->filled('venue_id'))$present->where('pv.venue_id',$r->venue_id);
            foreach($present->limit(2001)->get(['b.id','pv.venue_id','pv.starts_at','pv.people']) as $row){$calendar=$calendar->reject(fn($old)=>$old->id==$row->id && $old->venue_id==$row->venue_id);$row->buffered_end=$end;$row->overdue=true;$calendar->push($row);}
        }
        abort_if($calendar->count()>2000,422,'This calendar is too large. Filter by venue.');
        $calendar=$calendar->groupBy('venue_id');
        // Calendar never needs contact names or financial details beyond scoped bookings.
        return $this->page('index',compact('venues','categories','zone','date','bookings','totals','calendar','billedSummary','summaryLimited'));
    }

    public function settings(Request $r,PhotographySettings $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_settings');
        $r->validate(['kind'=>'nullable|in:category,venue,rate,exemption','edit'=>'nullable|integer|min:1']);
        $kind=$r->input('kind','category');$edit=$r->filled('edit') ? $s->settings($a,$b,$kind)->findOrFail($r->edit) : null;
        abort_if($edit && in_array($kind,['rate','exemption']),422,'Rate and exemption revisions are immutable.');
        $categories=$s->settings($a,$b,'category')->orderBy('sort_order')->orderBy('name')->get();
        $venues=$s->settings($a,$b,'venue')->orderBy('name')->get();
        $records=$s->settings($a,$b,$kind)->orderBy('sort_order')->orderByDesc('id')->paginate(15)->withQueryString();
        $locations=$s->locations($a,$b)->orderBy('name')->get();
        $buildings=\Modules\Hms\Entities\HmsBuilding::where('business_id',$b)->orderBy('name')->get();
        $floors=\Modules\Hms\Entities\HmsFloor::where('business_id',$b)->orderBy('name')->get();
        $taxes=\App\TaxRate::where('business_id',$b)->get();$zone=$s->timezone($b);
        $services=\Illuminate\Support\Facades\Schema::hasTable('variations') ? \App\Variation::whereHas('product',fn($q)=>$q->where('business_id',$b)->where('enable_stock',0)->where('is_inactive',0)->whereIn('type',['single','variable']))->with('product')->get() : collect();
        $allowed=$s->settings($a,$b,$kind)->select('id');
        $history=DB::table('hms_photography_audits')->where('business_id',$b)->whereIn('setting_id',$allowed)->orderByDesc('id')->limit(30)->get();
        return $this->page('settings',compact('kind','edit','categories','venues','records','locations','buildings','floors','taxes','zone','history','services'));
    }

    public function save(Request $r,PhotographySettings $s,$kind)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_settings');
        $input=$r->all();
        foreach(['equipment','blocked_dates','special_dates'] as $field)if(is_string($input[$field] ?? null))
            $input[$field]=array_values(array_filter(array_map('trim',preg_split('/[\r\n,]+/',$input[$field])),fn($v)=>$v!==''));
        foreach($kind==='venue' ? ['equipment','blocked_dates'] : ($kind==='rate' ? ['special_dates'] : []) as $field)
            if(array_key_exists($field,$input) && $input[$field]===null)$input[$field]=[];
        $s->save($a,$b,$kind,$input);
        return redirect()->route('hms.photography.settings',['kind'=>$kind])->with('status',['success'=>1,'msg'=>'Photography settings saved.']);
    }

    public function disable(Request $r,PhotographySettings $s,$kind,$setting)
    {
        [$a,$b]=$this->context($r);$s->disable($a,$b,$kind,$setting,$r->all());
        return redirect()->route('hms.photography.settings',['kind'=>$kind]);
    }

    public function create(Request $r,PhotographyBooking $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_book');$s->contacts($a,$b);
        $categories=$s->settings($a,$b,'category')->where('active',true)->orderBy('sort_order')->get();
        $venues=$s->settings($a,$b,'venue')->where('active',true)->orderBy('name')->get();
        $equipment=$venues->flatMap(fn($v)=>$v->config['equipment'])->unique()->sort()->values();
        return $this->page('create',compact('categories','venues','equipment')+['zone'=>$s->timezone($b),'creationKey'=>(string)Str::uuid()]);
    }

    public function guests(Request $r,PhotographyAccess $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_book');
        $r->validate(['q'=>'nullable|string|max:100','contact_id'=>'nullable|integer|min:1']);
        if($r->filled('contact_id')){
            $contact=$s->contacts($a,$b)->where('contacts.id',$r->contact_id)->firstOrFail();
            $data=['stays'=>$s->stays($b,$contact->id)->orderByDesc('id')->limit(50)->get(['id','ref_no'])];
        }else{
            $q=$s->contacts($a,$b);$term=$r->input('q','');
            if($term!=='')$q->where(fn($q)=>$q->where('contacts.name','like','%'.$term.'%')->orWhere('contacts.contact_id','like','%'.$term.'%'));
            $data=['contacts'=>$q->orderBy('contacts.name')->limit(30)->get(['contacts.id','contacts.name','contacts.contact_id'])];
        }
        return response()->json($data)->header('Cache-Control','no-store, private');
    }

    private function bookingInput(Request $r): array
    {
        $input=$r->all();$input['equipment']=$input['equipment'] ?? [];
        // Zero quantities are unchecked optional equipment rows in the HTML form.
        if(is_array($input['equipment']))$input['equipment']=array_values(array_filter($input['equipment'],fn($row)=>!is_array($row) || (string)($row['quantity'] ?? '')!=='0'));
        return $input;
    }
    public function quote(Request $r,PhotographyBooking $s)
    {
        [$a,$b]=$this->context($r);
        return response()->json(DB::transaction(fn()=>$s->quote($a,$b,$this->bookingInput($r))))->header('Cache-Control','no-store, private');
    }
    public function store(Request $r,PhotographyBooking $s)
    {
        [$a,$b]=$this->context($r);$booking=$s->reserve($a,$b,$this->bookingInput($r));
        return redirect()->route('hms.photography.show',$booking->id);
    }
    public function show(Request $r,PhotographyAccess $s,$booking)
    {
        [$a,$b]=$this->context($r);$booking=$s->bookings($a,$b)->findOrFail($booking);
        $contact=$s->contacts($a,$b)->where('contacts.id',$booking->contact_id)->firstOrFail();
        $history=DB::table('hms_photography_audits')->where('business_id',$b)->where('booking_id',$booking->id)->orderByDesc('id')->get();
        $billing=app(\Modules\Hms\Services\PhotographyBilling::class);$money=$billing->balance($booking);
        $permit=\Modules\Hms\Entities\HmsPhotographyPermit::where('business_id',$b)->where('booking_id',$booking->id)->first();
        $operations=DB::table('hms_photography_operations')->where('business_id',$b)->where('booking_id',$booking->id)->orderByDesc('id')->get();
        $methods=app(\App\Utils\TransactionUtil::class)->payment_types($booking->snapshot['lines'][0]['venue']['location_id'],false,$b);unset($methods['advance']);
        $accounts=$a->can('hms.photography_collect') ? $billing->accounts($a,$b)->get(['id','name']) : collect();
        $fees=DB::table('hms_photography_fees')->where('business_id',$b)->where('booking_id',$booking->id)->orderBy('id')->get();
        $session=DB::table('hms_photography_sessions')->where('business_id',$b)->where('booking_id',$booking->id)->first();
        return $this->page('show',compact('booking','contact','history','money','permit','operations','methods','accounts','fees','session'));
    }
}
