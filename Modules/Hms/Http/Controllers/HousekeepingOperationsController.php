<?php
namespace Modules\Hms\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hms\Services\{HousekeepingService,HousekeepingReports,HousekeepingOptions,HousekeepingAlerts,HousekeepingTaskService};
class HousekeepingOperationsController extends Controller
{
    public function dashboard(Request $r,HousekeepingService $service)
    {
        $business=$r->session()->get('user.business_id');$service->authorize($r->user(),$business);
        $r->validate(['building'=>'nullable|integer','floor'=>'nullable|integer']);
        $query=$service->rooms($business)->with('housekeepingState');
        if($r->filled('building'))$query->whereHas('roomType.floor',fn($q)=>$q->where('business_id',$business)->where('hms_building_id',$r->building));
        if($r->filled('floor'))$query->whereHas('roomType.floor',fn($q)=>$q->where('business_id',$business)->where('id',$r->floor));
        $rooms=$query->get();$counts=array_fill_keys($service::STATUSES,0);$blocked=0;
        foreach($rooms as $room){$status=optional($room->housekeepingState)->status??'unverified';$counts[$status]=($counts[$status]??0)+1;if($service->blocked($room->id))$blocked++;}
        $priorityTasks=collect();$workload=collect();$overdue=null;$faults=null;
        if($r->user()->can('hms.housekeeping_tasks_all') || $r->user()->can('hms.housekeeping_tasks_own')) {
            $tasks=app(HousekeepingTaskService::class)->visible($r->user(),$business)->whereIn('hms_room_id',$rooms->pluck('id'))->whereIn('status',HousekeepingTaskService::OPEN);
            $overdue=(clone $tasks)->where('due_at','<',now())->count();
            $priorityTasks=(clone $tasks)->with('room')->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")->orderBy('due_at')->limit(10)->get();
            $workload=(clone $tasks)->select('assignee_id',DB::raw('COUNT(*) as pending_count'))->groupBy('assignee_id')->get();
        }
        if($r->user()->can('hms.maintenance_all') || $r->user()->can('hms.maintenance_view'))$faults=app(\Modules\Hms\Services\HmsServiceTicketService::class)->visible($r->user(),$business,'maintenance')->whereIn('hms_room_id',$rooms->pluck('id'))->whereNotIn('status',['closed'])->count();
        $floors=\Modules\Hms\Entities\HmsFloor::where('business_id',$business)->get();$buildings=\Modules\Hms\Entities\HmsBuilding::where('business_id',$business)->get();
        return response()->view('hms::housekeeping.operations.dashboard',compact('rooms','counts','blocked','overdue','faults','priorityTasks','workload','floors','buildings'))->header('Cache-Control','no-store, private');
    }
    public function reports(Request $r,HousekeepingReports $reports)
    {
        $business=$r->session()->get('user.business_id');$data=$reports->data($r->user(),$business,$r->all());
        $page=max(1,(int)$r->input('page',1));
        $rows=new \Illuminate\Pagination\LengthAwarePaginator(array_slice($data['rows'],($page-1)*25,25),count($data['rows']),25,$page,['path'=>$r->url(),'query'=>$r->query()]);
        $rooms=app(HousekeepingService::class)->rooms($business)->orderBy('room_number')->get();
        $floors=\Modules\Hms\Entities\HmsFloor::where('business_id',$business)->get();$buildings=\Modules\Hms\Entities\HmsBuilding::where('business_id',$business)->get();
        $staff=\App\User::withTrashed()->where('business_id',$business)->orderBy('first_name')->get(['id','first_name','last_name','username']);
        if(in_array($data['filters']['report'],['tasks','overdue','performance']) && !$r->user()->can('hms.housekeeping_tasks_all'))$staff=$staff->where('id',$r->user()->id);
        $locations=\Illuminate\Support\Facades\Schema::hasTable('business_locations')?\App\BusinessLocation::where('business_id',$business)->orderBy('name')->get(['id','name']):collect();
        $available=$reports->available($r->user());$statuses=$reports->statuses($data['filters']['report']);
        return response()->view('hms::housekeeping.operations.reports',compact('data','rows','rooms','floors','buildings','staff','locations','available','statuses'))->header('Cache-Control','no-store, private');
    }
    public function export(Request $r,HousekeepingReports $reports,string $format)
    {
        $business=$r->session()->get('user.business_id');app(HousekeepingService::class)->authorize($r->user(),$business,'hms.housekeeping_export');
        $data=$reports->data($r->user(),$business,$r->all());
        if($format==='xlsx')$response=\Maatwebsite\Excel\Facades\Excel::download(new \Modules\Hms\Exports\HousekeepingReportExport($data),'housekeeping-'.$data['filters']['report'].'.xlsx');
        else {$response=app('dompdf.wrapper')->loadView('hms::housekeeping.operations.report_pdf',compact('data'))->setPaper('a4','landscape')->download('housekeeping-'.$data['filters']['report'].'.pdf');}
        $response->headers->set('Cache-Control','no-store, private');return $response;
    }
    public function options(Request $r,HousekeepingOptions $options)
    {
        $options->save($r->user(),$r->session()->get('user.business_id'),$r->all());
        return redirect()->route('hms.housekeeping.settings')->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function alert(Request $r,HousekeepingAlerts $alerts,int $event)
    {
        $event=DB::table('hms_housekeeping_outbox')->where('business_id',$r->user()->business_id)->where('id',$event)->first();
        abort_unless($event,404);$target=$alerts->target($r->user(),$event);abort_unless($target,403);
        return redirect($target)->header('Cache-Control','no-store, private');
    }
    public function minimum(Request $r,\Modules\Hms\Services\HmsSupplyService $supplies,HousekeepingOptions $options,int $item)
    {
        $business=$r->session()->get('user.business_id');$supplies->authorize($r->user(),$business,'manage');
        $data=$r->validate(['version'=>'required|integer|min:1','minimum_qty'=>'required|numeric|min:0|max:999999999','reason'=>['required','string','max:2000','regex:/\S/u']]);
        DB::transaction(function()use($r,$supplies,$options,$business,$data,$item){
            \App\Business::whereKey($business)->lockForUpdate()->firstOrFail();$record=$supplies->items($business)->lockForUpdate()->findOrFail($item);
            abort_if($record->version!==(int)$data['version'],409,__('hms::lang.hk_conflict'));$before=$record->toArray();
            $record->minimum_qty=$data['minimum_qty'];$record->version++;$record->save();$options->audit($r->user(),$business,'supply_minimum',$before,$record->toArray(),$data['reason']);
        });
        return redirect()->route('hms.housekeeping.stock.show',$item)->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function labels(Request $r,HousekeepingService $rooms,HousekeepingOptions $options)
    {
        $business=$r->session()->get('user.business_id');$rooms->authorize($r->user(),$business,'hms.housekeeping_qr_manage');
        $items=DB::table('hms_housekeeping_room_qr')->where('business_id',$business)->whereIn('room_id',$rooms->rooms($business)->select('id'))->get()->keyBy('room_id');
        $roomRecords=$rooms->rooms($business)->whereIn('id',$items->keys())->orderBy('room_number')->get();
        $enabled=$options->get($business)['qr_enabled'];
        return response()->view('hms::housekeeping.operations.labels',compact('items','roomRecords','enabled'))->header('Cache-Control','no-store, private');
    }
    public function generate(Request $r,HousekeepingService $rooms,HousekeepingOptions $options)
    {
        $business=$r->session()->get('user.business_id');$rooms->authorize($r->user(),$business,'hms.housekeeping_qr_manage');
        $data=$r->validate(['room_id'=>'nullable|integer','version'=>'nullable|integer|min:1','reason'=>['required','string','max:2000','regex:/\S/u']]);
        DB::transaction(function()use($r,$rooms,$options,$business,$data){
            \App\Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $query=$rooms->rooms($business);if(!empty($data['room_id']))$query->whereKey($data['room_id']);
            $records=$query->orderBy('id')->lockForUpdate()->get();abort_if($records->isEmpty(),404);
            foreach($records as $room){
                $old=DB::table('hms_housekeeping_room_qr')->where('business_id',$business)->where('room_id',$room->id)->first();
                if($old && empty($data['room_id']))continue;
                if($old)abort_if(empty($data['version'])||(int)$old->version!==(int)$data['version'],409,__('hms::lang.hk_conflict'));
                $new=['business_id'=>$business,'room_id'=>$room->id,'token'=>(string)Str::uuid(),'version'=>($old->version??0)+1,'created_at'=>$old->created_at??now(),'updated_at'=>now()];
                DB::table('hms_housekeeping_room_qr')->updateOrInsert(['room_id'=>$room->id],$new);
                $options->audit($r->user(),$business,'qr_label',$old,$new,$data['reason']);
            }
        });
        return redirect()->route('hms.housekeeping.qr.labels')->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function room(Request $r,HousekeepingService $rooms,HousekeepingOptions $options,HousekeepingTaskService $tasks,string $token)
    {
        $business=$r->session()->get('user.business_id');$rooms->authorize($r->user(),$business,'hms.housekeeping_qr');
        abort_unless($options->get($business)['qr_enabled'],403,__('hms::lang.ho_qr_disabled'));
        $label=DB::table('hms_housekeeping_room_qr')->where('business_id',$business)->where('token',$token)->first();abort_unless($label,404);
        $room=$rooms->rooms($business)->with(['roomType','housekeepingState'])->findOrFail($label->room_id);
        $ownTasks=$tasks->visible($r->user(),$business)->where('hms_room_id',$room->id)->where('assignee_id',$r->user()->id)->whereIn('status',$tasks::OPEN)->orderBy('due_at')->get();
        $blocked=$rooms->blocked($room->id);
        return response()->view('hms::housekeeping.operations.room',compact('room','ownTasks','blocked'))->header('Cache-Control','no-store, private');
    }
}
