<?php
namespace Modules\Hms\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Services\{PhotographyAccess,PhotographyAmendments,PhotographyIncidents,PhotographyReports};

class PhotographyCompletionController extends Controller
{
    private function context(Request $r): array {return [$r->user(),(int)$r->session()->get('user.business_id')];}
    private function page($view,array $data){return response()->view('hms::photography.'.$view,$data)->header('Cache-Control','no-store, private');}
    public function sessions(Request $r,PhotographyAccess $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_sessions');
        $sessions=DB::table('hms_photography_sessions as s')->join('hms_photography_bookings as b','b.id','=','s.booking_id')
            ->where('s.business_id',$b)->whereIn('s.booking_id',$s->bookings($a,$b)->select('id'))->whereNull('s.ended_at')
            ->orderBy('b.ends_at')->select(['s.*','b.ends_at','b.snapshot','b.operational_snapshot','b.people as reserved_people','b.crew as reserved_crew'])->paginate(30);
        foreach($sessions as $row){$contract=json_decode($row->operational_snapshot ?: $row->snapshot,true);$row->venues=implode(', ',array_column(array_column($contract['lines'],'venue'),'name'));}
        return $this->page('sessions',compact('sessions')+['zone'=>$s->timezone($b)]);
    }
    public function amend(Request $r,PhotographyAmendments $s,$booking)
    {
        [$a,$b]=$this->context($r);$r->validate(['kind'=>'required|in:extend,reschedule']);$s->authorize($a,$b,$r->kind==='extend' ? 'hms.photography_extend' : 'hms.photography_reschedule');
        $booking=$s->bookings($a,$b)->findOrFail($booking);$quote=null;
        if($r->isMethod('post'))$quote=DB::transaction(fn()=>$s->quote($a,$b,$booking,$r->all()));
        $methods=app(\App\Utils\TransactionUtil::class)->payment_types($booking->snapshot['lines'][0]['venue']['location_id'],false,$b);unset($methods['advance']);
        $accounts=$a->can('hms.photography_collect') ? app(\Modules\Hms\Services\PhotographyBilling::class)->accounts($a,$b)->get(['id','name']) : collect();
        return $this->page('amend',compact('booking','quote','methods','accounts')+['kind'=>$r->kind]);
    }
    public function incidents(Request $r,PhotographyIncidents $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_incidents');$r->validate(['booking_id'=>'nullable|integer|min:1','state'=>'nullable|in:open,resolved']);
        $query=$s->records($a,$b);if($r->filled('state'))$query->where('state',$r->state);if($r->filled('booking_id')){$s->bookings($a,$b)->findOrFail($r->booking_id);$query->where('booking_id',$r->booking_id);}
        $incidents=$query->orderByDesc('id')->paginate(20)->withQueryString();$venues=$s->venues($a,$b)->orderBy('name')->get();
        $bookings=($a->can('customer.view') || $a->can('customer.view_own')) ? $s->bookings($a,$b)->orderByDesc('id')->limit(100)->get() : collect();
        if($r->filled('booking_id') && !$bookings->contains('id',(int)$r->booking_id))$bookings->push($s->bookings($a,$b)->findOrFail($r->booking_id));
        return $this->page('incidents',compact('incidents','venues','bookings')+['zone'=>$s->timezone($b)]);
    }
    public function incidentSave(Request $r,PhotographyIncidents $s)
    {
        [$a,$b]=$this->context($r);$s->save($a,$b,$r->all());return redirect()->route('hms.photography.incidents')->with('status',['success'=>1,'msg'=>'Incident recorded.']);
    }
    public function resolve(Request $r,PhotographyIncidents $s,$incident)
    {
        [$a,$b]=$this->context($r);$s->resolve($a,$b,$incident,$r->all());return redirect()->route('hms.photography.incidents');
    }
    public function reports(Request $r,PhotographyReports $s)
    {
        [$a,$b]=$this->context($r);$data=$s->data($a,$b,$r->all());$venues=app(PhotographyIncidents::class)->venues($a,$b)->orderBy('name')->get();
        $r->validate(['page'=>'nullable|integer|min:1']);$page=(int)$r->input('page',1);
        $rows=new \Illuminate\Pagination\LengthAwarePaginator(array_slice($data['rows'],($page-1)*50,50),count($data['rows']),50,$page,['path'=>$r->url(),'query'=>$r->query()]);
        $locations=\App\BusinessLocation::where('business_id',$b)->whereIn('id',$venues->pluck('location_id'))->orderBy('name')->get();
        $categories=$s->settings($a,$b,'category')->orderBy('name')->get();return $this->page('reports',compact('data','venues','categories','locations','rows'));
    }
    public function export(Request $r,PhotographyReports $s,$format)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_export');$data=$s->data($a,$b,$r->all());
        if($format==='xlsx')$response=\Maatwebsite\Excel\Facades\Excel::download(new \Modules\Hms\Exports\HousekeepingReportExport($data),'photography-'.$data['filters']['report'].'.xlsx');
        else $response=app('dompdf.wrapper')->loadView('hms::photography.report_pdf',compact('data'))->setPaper('a4','landscape')->download('photography-'.$data['filters']['report'].'.pdf');
        $response->headers->set('Cache-Control','no-store, private');return $response;
    }
}
