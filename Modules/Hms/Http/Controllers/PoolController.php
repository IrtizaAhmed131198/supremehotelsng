<?php
namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable as Clock;
use Modules\Hms\Services\PoolService;
use Modules\Hms\Services\{PoolReception,PoolNativeBilling};
use Modules\Hms\Entities\{HmsPoolBooking as Booking, HmsPoolRate as Rate};

class PoolController extends Controller
{
    private function context(Request $r): array { return [$r->user(), (int)$r->session()->get('user.business_id')]; }
    private function page($view, array $data) { return response()->view('hms::pool.'.$view, $data)->header('Cache-Control', 'no-store, private'); }

    public function index(Request $r, PoolService $s)
    {
        [$actor,$business] = $this->context($r);
        $r->validate(['date'=>'nullable|date_format:Y-m-d','facility_id'=>'nullable|integer','visitor_type'=>'nullable|in:in_house,external','source'=>'nullable|string|max:80']);
        $facilities = $s->facilities($actor,$business)->orderBy('name')->get();
        $date = $r->input('date',Clock::now($s->timezone($business))->toDateString());
        $facility = $r->filled('facility_id') ? $s->facilities($actor,$business)->findOrFail($r->facility_id) : $facilities->first();
        $sessions = []; if ($facility) foreach ($s->slots($facility,$date) as $slot) $sessions[] = $slot + $s->availability($facility,$slot);
        $query = Booking::where('business_id',$business)->whereIn('facility_id',$facilities->pluck('id'))->where('operating_date',$date);
        if ($facility) $query->where('facility_id',$facility->id);
        if ($r->filled('visitor_type')) $query->where('visitor_type',$r->visitor_type);
        if ($r->filled('source')) $query->where('source',$r->source);
        $pending=0;foreach((clone $query)->cursor() as $row)if(app(PoolNativeBilling::class)->balance($row)['due']>0)$pending++;
        $totals = ['bookings'=>(clone $query)->count(),'people'=>(clone $query)->where('status','reserved')->sum('people'),'pending'=>$pending];
        $inside=$facility && \Illuminate\Support\Facades\Schema::hasTable('hms_pool_attendances') ? app(PoolReception::class)->present(app(PoolReception::class)->attendance($facility->id)) : 0;
        $opening=$facility && \Illuminate\Support\Facades\Schema::hasTable('hms_pool_safety_logs') ? app(\Modules\Hms\Services\PoolSafety::class)->opening($facility,$date) : null;
        // Contact names/details are served only by the separate scoped booking detail endpoint.
        $bookings = $query->orderBy('starts_at')->paginate(30)->withQueryString();
        foreach($bookings as $row)$row->payment_status=app(PoolNativeBilling::class)->status($row,app(PoolNativeBilling::class)->balance($row));
        return $this->page('index',compact('facilities','facility','date','sessions','bookings','totals','inside','opening') + ['zone'=>$s->timezone($business)]);
    }

    public function settings(Request $r, PoolService $s)
    {
        [$a,$b] = $this->context($r); $s->authorize($a,$b,'hms.pool_settings');
        $facilities = $s->facilities($a,$b)->orderBy('name')->get();
        $facility = $r->filled('facility_id') ? $s->facilities($a,$b)->findOrFail($r->facility_id) : null;
        $rates = $facility ? Rate::where('facility_id',$facility->id)->orderByDesc('id')->get() : collect();
        $closures = $facility ? DB::table('hms_pool_closures')->where('facility_id',$facility->id)->orderByDesc('starts_at')->limit(100)->get() : collect();
        $services=$facility ? \App\Variation::whereHas('product',fn($q)=>$q->where('business_id',$b)->where('enable_stock',0)->where('is_inactive',0)->whereIn('type',['single','variable'])->whereHas('product_locations',fn($q)=>$q->where('business_locations.id',$facility->location_id)))->with('product')->get() : collect();
        return $this->page('settings',compact('facilities','facility','rates','closures','services') + ['locations'=>$s->locations($a,$b)->get(), 'taxes'=>\App\TaxRate::where('business_id',$b)->get(), 'zone'=>$s->timezone($b)]);
    }

    public function save(Request $r, PoolService $s)
    {
        [$a,$b] = $this->context($r); $f=$s->saveFacility($a,$b,$r->all());
        return redirect()->route('hms.pool.settings',['facility_id'=>$f->id])->with('status',['success'=>1,'msg'=>__('hms::lang.pool_saved')]);
    }

    public function rate(Request $r, PoolService $s, $facility)
    {
        [$a,$b]=$this->context($r); $s->addRate($a,$b,$facility,$r->all()); return redirect()->route('hms.pool.settings',['facility_id'=>$facility])->with('status',['success'=>1,'msg'=>__('hms::lang.pool_saved')]);
    }

    public function disable(Request $r, PoolService $s, $facility)
    {
        [$a,$b]=$this->context($r); $s->disableRate($a,$b,$facility,$r->all()); return redirect()->route('hms.pool.settings',['facility_id'=>$facility]);
    }

    public function closure(Request $r, PoolService $s, $facility)
    {
        [$a,$b]=$this->context($r); app(\Modules\Hms\Services\PoolSafety::class)->mutate($a,$b,$facility,'closure',$r->except('_token')); return redirect()->route('hms.pool.safety',['facility_id'=>$facility]);
    }

    public function create(Request $r, PoolService $s)
    {
        [$a,$b]=$this->context($r); $s->authorize($a,$b,'hms.pool_book');
        $r->validate(['facility_id'=>'nullable|integer','date'=>'nullable|date_format:Y-m-d']);
        $facilities=$s->facilities($a,$b)->where('active',true)->get();
        $facility=$r->filled('facility_id') ? $s->facilities($a,$b)->where('active',true)->findOrFail($r->facility_id) : $facilities->first();
        $date=$r->input('date',Clock::now($s->timezone($b))->toDateString());
        $rates=$facility ? Rate::where('facility_id',$facility->id)->where('active',true)->where('effective_from','<=',$date)->where('effective_to','>=',$date)->get() : collect();
        $slots=$facility ? $s->slots($facility,$date) : [];
        $s->contacts($a,$b); // Fail before offering a booking form without native guest access.
        return $this->page('create',compact('facilities','facility','date','rates','slots') + ['creationKey'=>(string)Str::uuid(),'zone'=>$s->timezone($b)]);
    }

    public function guests(Request $r, PoolService $s)
    {
        [$a,$b]=$this->context($r); $s->authorize($a,$b,'hms.pool_book');
        $r->validate(['q'=>'nullable|string|max:100','contact_id'=>'nullable|integer']);
        if ($r->filled('contact_id')) {
            $contact=$s->contacts($a,$b)->where('contacts.id',$r->contact_id)->firstOrFail();
            $data=['stays'=>$s->stays($b,$contact->id)->orderByDesc('id')->limit(50)->get(['id','ref_no'])];
        } else {
            $q=$s->contacts($a,$b); $term=$r->input('q','');
            if ($term !== '') $q->where(function($q)use($term){$q->where('contacts.name','like','%'.$term.'%')->orWhere('contacts.contact_id','like','%'.$term.'%');});
            $data=['contacts'=>$q->orderBy('contacts.name')->limit(30)->get(['contacts.id','contacts.name','contacts.contact_id'])];
        }
        return response()->json($data)->header('Cache-Control','no-store, private');
    }

    public function quote(Request $r, PoolService $s)
    {
        [$a,$b]=$this->context($r);return response()->json($s->quote($a,$b,$r->all()))->header('Cache-Control','no-store, private');
    }

    public function store(Request $r, PoolService $s)
    {
        [$a,$b]=$this->context($r);$booking=$s->reserve($a,$b,$r->all());return redirect()->route('hms.pool.show',$booking->id);
    }

    public function show(Request $r, PoolService $s, $booking)
    {
        [$a,$b]=$this->context($r);$facilities=$s->facilities($a,$b);
        $booking=Booking::where('business_id',$b)->whereIn('facility_id',$facilities->select('id'))->findOrFail($booking);
        $contact=$s->contacts($a,$b)->where('contacts.id',$booking->contact_id)->firstOrFail();
        $installed=\Illuminate\Support\Facades\Schema::hasTable('hms_pool_attendances');
        $money=app(PoolNativeBilling::class)->balance($booking);$attendances=$installed?DB::table('hms_pool_attendances')->where('booking_id',$booking->id)->orderBy('id')->get():collect();
        $operations=$installed?DB::table('hms_pool_operations')->where('business_id',$b)->where('booking_id',$booking->id)->orderByDesc('id')->get():collect();
        $methods=app(\App\Utils\TransactionUtil::class)->payment_types($booking->snapshot['facility']['location_id'],false,$b);unset($methods['advance']);
        $accounts=($a->can('hms.pool_collect') || $a->can('hms.pool_refund')) ? app(PoolNativeBilling::class)->accounts($a,$b)->get(['id','name']) : collect();
        $booking->payment_status=app(PoolNativeBilling::class)->status($booking,$money);
        $roomCharged=$booking->sale_id && \App\Transaction::whereKey($booking->sale_id)->whereNotNull('hms_booking_id')->exists();
        $rooms=$booking->stay_id ? DB::table('hms_booking_lines')->join('hms_rooms','hms_rooms.id','=','hms_booking_lines.hms_room_id')->where('transaction_id',$booking->stay_id)->get(['hms_rooms.id','hms_rooms.room_number']) : collect();
        $r->validate(['reschedule_date'=>'nullable|date_format:Y-m-d']);$rescheduleDate=$r->input('reschedule_date',$booking->operating_date);
        $newSlots=$s->slots($s->facilities($a,$b)->findOrFail($booking->facility_id),$rescheduleDate);
        return $this->page('show',compact('booking','contact','money','attendances','operations','methods','accounts','rooms','newSlots','rescheduleDate','installed','roomCharged'));
    }

    public function operate(Request $r,PoolReception $reception,$booking)
    {
        [$a,$b]=$this->context($r);$result=$reception->run($a,$b,$booking,$r->all());
        if(isset($result['payment_id'])){
            $operation=DB::table('hms_pool_operations')->where('business_id',$b)->where('operation_id',$r->operation_id)->value('id');
            return redirect()->route('hms.pool.receipt',['booking'=>$booking,'operation'=>$operation]);
        }
        return redirect()->route('hms.pool.show',$booking)->with('status',['success'=>1,'msg'=>'Pool operation saved.']);
    }

    public function receipt(Request $r,PoolReception $reception,$booking,$operation)
    {
        [$a,$b]=$this->context($r);$booking=$reception->booking($a,$b,$booking);
        $operation=DB::table('hms_pool_operations')->where('business_id',$b)->where('booking_id',$booking->id)->whereIn('action',['collect','refund'])->find($operation);abort_unless($operation,404);
        $result=json_decode($operation->result,true);$payment=\App\TransactionPayment::where('business_id',$b)->whereIn('transaction_id',array_filter([$booking->sale_id,$booking->credit_id]))->findOrFail($result['payment_id']);
        $contact=app(PoolService::class)->contacts($a,$b)->whereKey($booking->contact_id)->firstOrFail();
        return $this->page('receipt',compact('booking','operation','result','payment','contact'));
    }

    public function reception(Request $r,PoolService $s,PoolReception $reception)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.pool_reception');
        $r->validate(['q'=>'nullable|string|max:100','date'=>'nullable|date_format:Y-m-d','facility_id'=>'nullable|integer','status'=>'nullable|in:reserved,completed,cancelled,no_show']);
        $facilities=$s->facilities($a,$b)->get();$contacts=$s->contacts($a,$b)->select('contacts.id');
        $q=Booking::where('business_id',$b)->whereIn('facility_id',$facilities->pluck('id'))->whereIn('contact_id',$contacts);
        if($r->filled('date'))$q->where('operating_date',$r->date);
        if($r->filled('facility_id'))$q->where('facility_id',$r->facility_id);
        if($r->filled('status'))$q->where('status',$r->status);
        if($r->filled('q')){$term=$r->q;$q->where(function($q)use($term,$b){
            $q->where('id',preg_replace('/^POOL-/i','',$term))->orWhereIn('contact_id',DB::table('contacts')->where('business_id',$b)->where('name','like','%'.$term.'%')->select('id'))
                ->orWhereIn('stay_id',DB::table('hms_booking_lines')->join('hms_rooms','hms_rooms.id','=','hms_booking_lines.hms_room_id')->where('hms_rooms.room_number','like','%'.$term.'%')->select('transaction_id'));
        });}
        $bookings=$q->orderByDesc('starts_at')->paginate(30)->withQueryString();$guests=$s->contacts($a,$b)->whereIn('contacts.id',$bookings->pluck('contact_id'))->get(['contacts.id','contacts.name'])->keyBy('id');
        $balances=[];foreach($bookings as $row)$balances[$row->id]=app(PoolNativeBilling::class)->balance($row);
        $occupancy=[];$safetyHolds=[];foreach($facilities as $f){$occupancy[$f->id]=$reception->present($reception->attendance($f->id));$safetyHolds[$f->id]=\Illuminate\Support\Facades\Schema::hasTable('hms_pool_holds')?app(\Modules\Hms\Services\PoolSafety::class)->holds($f->id)->count():0;}
        return $this->page('reception',compact('bookings','facilities','guests','balances','occupancy','safetyHolds')+['zone'=>$s->timezone($b)]);
    }
}
