<?php
namespace Modules\Hms\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Services\{PoolService,PoolSafety,PoolReports,PoolAlerts};

class PoolOperationsController extends Controller
{
    public function safety(Request $r,PoolService $pool,PoolSafety $safety)
    {
        $actor=$r->user();$business=(int)$r->session()->get('user.business_id');$pool->authorize($actor,$business);
        abort_unless(collect(['hms.pool_safety','hms.pool_incidents','hms.pool_closures','hms.pool_release','hms.pool_settings'])->contains(fn($p)=>$actor->can($p)),403);
        $r->validate(['facility_id'=>'nullable|integer','kind'=>'nullable|in:'.implode(',',PoolSafety::KINDS),'date'=>'nullable|date_format:Y-m-d']);
        $facilities=$pool->facilities($actor,$business)->get();$facility=$r->filled('facility_id')?$pool->facilities($actor,$business)->findOrFail($r->facility_id):$facilities->first();
        $zone=$pool->timezone($business);$date=$r->input('date',now($zone)->toDateString());$kind=$r->input('kind','opening');$templates=[];$template=null;$logs=collect();$incidents=collect();$holds=collect();$closures=collect();$inspections=collect();$opening=null;
        if($facility){
            foreach(PoolSafety::KINDS as $key)$templates[$key]=$safety->latest($facility->id,$key);$template=$templates[$kind];
            if($actor->can('hms.pool_safety') || $actor->can('hms.pool_release') || $actor->can('hms.pool_settings'))$logs=DB::table('hms_pool_safety_logs')->where('facility_id',$facility->id)->orderByDesc('id')->limit(100)->get();
            if($actor->can('hms.pool_incidents'))$incidents=$safety->incidents($actor,$business)->where('facility_id',$facility->id)->orderByDesc('id')->limit(100)->get();
            $holds=DB::table('hms_pool_holds')->where('facility_id',$facility->id)->orderByRaw('released_at IS NOT NULL')->orderByDesc('id')->limit(500)->get();
            $closures=DB::table('hms_pool_closures')->where('facility_id',$facility->id)->orderByRaw('released_at IS NOT NULL')->orderByDesc('id')->limit(500)->get();
            $latest=DB::table('hms_pool_safety_logs')->where('facility_id',$facility->id)->where('kind','inspection')->orderByDesc('id')->first();$inspectionTemplate=$templates['inspection'];
            if($latest && $latest->passed && $latest->supervisor && $inspectionTemplate && $latest->checklist_id===$inspectionTemplate->id && $latest->valid_until>\Carbon\CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))$inspections=collect([$latest]);
            $opening=$safety->opening($facility,$date);
        }
        return response()->view('hms::pool.safety',compact('facilities','facility','zone','date','kind','templates','template','logs','incidents','holds','closures','inspections','opening'))->header('Cache-Control','no-store, private');
    }
    public function mutate(Request $r,PoolSafety $safety,$facility,$action)
    {
        $safety->mutate($r->user(),$r->session()->get('user.business_id'),$facility,$action,$r->except('_token'));
        return redirect()->route('hms.pool.safety',['facility_id'=>$facility,'kind'=>$r->input('kind','opening')])->with('status',['success'=>1,'msg'=>'Pool operational record saved.']);
    }
    public function reports(Request $r,PoolService $pool,PoolReports $reports)
    {
        $business=$r->session()->get('user.business_id');$data=$reports->data($r->user(),$business,$r->all());$facilities=$pool->facilities($r->user(),$business)->get();$locations=$pool->locations($r->user(),$business)->get();
        return response()->view('hms::pool.reports',compact('data','facilities','locations'))->header('Cache-Control','no-store, private');
    }
    public function export(Request $r,PoolService $pool,PoolReports $reports,$format)
    {
        $pool->authorize($r->user(),$r->session()->get('user.business_id'),'hms.pool_export');$data=$reports->data($r->user(),$r->session()->get('user.business_id'),$r->all());
        if($format==='xlsx')$response=\Maatwebsite\Excel\Facades\Excel::download(new \Modules\Hms\Exports\HousekeepingReportExport($data),'pool-'.$data['filters']['report'].'.xlsx');
        else $response=app('dompdf.wrapper')->loadView('hms::pool.report_pdf',compact('data'))->setPaper('a4','landscape')->download('pool-'.$data['filters']['report'].'.pdf');
        $response->headers->set('Cache-Control','no-store, private');return $response;
    }
    public function alert(Request $r,PoolAlerts $alerts,$event)
    {
        $event=DB::table('hms_pool_outbox')->where('business_id',$r->user()->business_id)->where('id',$event)->first();abort_unless($event,404);$target=$alerts->target($r->user(),$event);abort_unless($target,403);
        return redirect($target)->header('Cache-Control','no-store, private');
    }
}
