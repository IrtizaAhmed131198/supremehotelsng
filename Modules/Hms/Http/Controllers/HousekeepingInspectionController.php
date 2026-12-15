<?php

namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Entities\HmsHousekeepingTask;
use Modules\Hms\Entities\HmsRoomType;
use Modules\Hms\Services\HousekeepingService;
use Modules\Hms\Services\HousekeepingInspectionService;

class HousekeepingInspectionController extends Controller
{
    public function index(Request $request, HousekeepingService $rooms)
    {
        $business = $request->session()->get('user.business_id');
        $rooms->authorize($request->user(), $business, 'hms.housekeeping_inspect');
        $tasks = HmsHousekeepingTask::where('business_id', $business)->where('status', 'completed')->whereNull('inspection_decision')
            ->whereHas('room.roomType', fn ($q) => $q->where('business_id', $business))
            ->whereHas('room.housekeepingState', fn ($q) => $q->where('business_id', $business)->where('status', 'awaiting_inspection'))
            ->with(['room.roomType', 'assignee'])->orderBy('completed_at')->paginate(25);
        return response()->view('hms::housekeeping.inspections.index', compact('tasks'))->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, HousekeepingService $rooms, HousekeepingInspectionService $inspections, int $task)
    {
        $business = $request->session()->get('user.business_id');
        $rooms->authorize($request->user(), $business, 'hms.housekeeping_inspect');
        $task = HmsHousekeepingTask::where('business_id', $business)->whereHas('room.roomType', fn ($q) => $q->where('business_id', $business))->with(['room.housekeepingState', 'assignee'])->findOrFail($task);
        $snapshot = $task->inspection_snapshot ? json_decode($task->inspection_snapshot, true) : $inspections->checklist($business, $task->room->hms_room_type_id);
        $history = DB::table('hms_housekeeping_inspections')->where('business_id', $business)->where('task_id', $task->id)->orderByDesc('id')->get();
        $selfRestricted = (int)$task->assignee_id === (int)$request->user()->id && !optional(DB::table('hms_housekeeping_policies')->where('business_id', $business)->first())->allow_self_inspection;
        return response()->view('hms::housekeeping.inspections.show', compact('task', 'snapshot', 'history', 'selfRestricted'))->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, HousekeepingInspectionService $inspections, int $task)
    {
        $inspections->inspect($request->user(), $request->session()->get('user.business_id'), $task, $request->all());
        return redirect()->route('hms.housekeeping.inspections.show', $task)->with('status', ['success' => true, 'msg' => __('hms::lang.hk_inspection_saved')]);
    }

    public function settings(Request $request, HousekeepingService $rooms)
    {
        $business = $request->session()->get('user.business_id');
        $rooms->authorize($request->user(), $business, 'hms.housekeeping_settings');
        $policy = DB::table('hms_housekeeping_policies')->where('business_id', $business)->first();
        $templates = DB::table('hms_housekeeping_checklists')->where('business_id', $business)->orderByDesc('id')->get();
        $types = HmsRoomType::where('business_id', $business)->get();
        return response()->view('hms::housekeeping.inspections.settings', compact('policy', 'templates', 'types'))->header('Cache-Control', 'no-store, private');
    }

    public function saveSettings(Request $request, HousekeepingInspectionService $inspections)
    {
        $inspections->savePolicy($request->user(), $request->session()->get('user.business_id'), $request->all());
        return redirect()->route('hms.housekeeping.settings')->with('status', ['success' => true, 'msg' => __('hms::lang.hk_saved')]);
    }

    public function saveChecklist(Request $request, HousekeepingInspectionService $inspections)
    {
        $inspections->saveChecklist($request->user(), $request->session()->get('user.business_id'), $request->all());
        return redirect()->route('hms.housekeeping.settings')->with('status', ['success' => true, 'msg' => __('hms::lang.hk_saved')]);
    }
}
