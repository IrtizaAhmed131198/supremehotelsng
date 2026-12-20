<?php

namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\HmsFloor;
use Modules\Hms\Services\HousekeepingService;
use Modules\Hms\Services\HousekeepingTaskService;

class HousekeepingTaskController extends Controller
{
    public function index(Request $request, HousekeepingTaskService $service)
    {
        return $this->listing($request, $service, false);
    }

    public function mine(Request $request, HousekeepingTaskService $service)
    {
        return $this->listing($request, $service, true);
    }

    private function listing(Request $request, HousekeepingTaskService $service, bool $mine)
    {
        $businessId = $request->session()->get('user.business_id');
        $request->validate(['status' => ['nullable', Rule::in($service::STATUSES)], 'type' => ['nullable', Rule::in($service::TYPES)], 'priority' => ['nullable', Rule::in($service::PRIORITIES)], 'staff' => 'nullable|integer', 'floor' => 'nullable|integer', 'room' => 'nullable|string|max:100', 'date' => 'nullable|date_format:Y-m-d', 'overdue' => 'nullable|in:1']);
        $query = $service->visible($request->user(), $businessId)->with(['room.roomType.floor', 'assignee']);
        if ($mine) {
            $service->authorize($request->user(), $businessId, 'hms.housekeeping_tasks_own');
            $query->where('assignee_id', $request->user()->id);
        }
        foreach (['status', 'type', 'priority'] as $field) if ($request->filled($field)) $query->where($field, $request->input($field));
        if ($request->filled('date')) $query->whereDate('due_at', $request->date);
        if ($request->filled('staff')) $query->where('assignee_id', $request->staff);
        if ($request->filled('room')) $query->whereHas('room', fn ($q) => $q->where('room_number', 'like', '%'.$request->room.'%'));
        if ($request->filled('floor')) $query->whereHas('room.roomType.floor', fn ($q) => $q->where('business_id', $businessId)->where('id', $request->floor));
        if ($request->filled('overdue')) $query->whereIn('status', $service::OPEN)->where('due_at', '<', now());
        $tasks = $query->orderBy('due_at')->orderBy('id')->paginate(20)->withQueryString();
        $staff = $request->user()->can('hms.housekeeping_tasks_all') ? $this->eligibleStaff($service, $businessId) : collect();
        $floors = HmsFloor::where('business_id', $businessId)->orderBy('name')->get();
        return response()->view('hms::housekeeping.tasks.index', compact('tasks', 'staff', 'floors', 'mine'))->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $request, HousekeepingTaskService $service, HousekeepingService $rooms)
    {
        $businessId = $request->session()->get('user.business_id');
        $service->authorize($request->user(), $businessId, 'hms.housekeeping_tasks_all');
        $service->authorize($request->user(), $businessId, 'hms.housekeeping_tasks_create');
        $rooms = $rooms->rooms($businessId)->with('roomType.floor')->orderBy('room_number')->get();
        $staff = $request->user()->can('hms.housekeeping_tasks_assign') ? $this->eligibleStaff($service, $businessId) : collect();
        $creationKey = (string) Str::uuid();
        $options = app(\Modules\Hms\Services\HousekeepingOptions::class)->get($businessId);
        return response()->view('hms::housekeeping.tasks.create', compact('rooms', 'staff', 'creationKey','options'))->header('Cache-Control', 'no-store, private');
    }

    private function eligibleStaff($service, $businessId)
    {
        return $service->staff($businessId)->orderBy('first_name')->get()->filter(fn ($staff) => $staff->can('hms.housekeeping_tasks_own') && $staff->can('hms.housekeeping_tasks_update_own') && $staff->permitted_locations($businessId) === 'all');
    }

    public function store(Request $request, HousekeepingTaskService $service)
    {
        $service->create($request->user(), $request->session()->get('user.business_id'), $request->all());
        return redirect()->route('hms.housekeeping.tasks.index')->with('status', ['success' => true, 'msg' => __('hms::lang.hk_task_saved')]);
    }

    public function show(Request $request, HousekeepingTaskService $service, int $task)
    {
        $businessId = $request->session()->get('user.business_id');
        $task = $service->visible($request->user(), $businessId)->with(['room.roomType.floor', 'assignee'])->findOrFail($task);
        $history = DB::table('hms_housekeeping_task_histories')->where('business_id', $businessId)->where('task_id', $task->id)->orderByDesc('id')->paginate(30);
        $staff = $request->user()->can('hms.housekeeping_tasks_all') && $request->user()->can('hms.housekeeping_tasks_assign') ? $this->eligibleStaff($service, $businessId) : collect();
        return response()->view('hms::housekeeping.tasks.show', compact('task', 'history', 'staff'))->header('Cache-Control', 'no-store, private');
    }

    public function assign(Request $request, HousekeepingTaskService $service)
    {
        $input = $request->validate(['selected' => 'required|array|min:1|max:100', 'selected.*' => 'required|integer|distinct', 'versions' => 'required|array', 'versions.*' => 'required|integer|min:1', 'assignee_id' => 'required|integer|min:1', 'notes' => 'required|string|max:2000']);
        $tasks = [];
        foreach ($input['selected'] as $id) {
            abort_unless(isset($input['versions'][$id]), 422);
            $tasks[] = ['id' => $id, 'version' => $input['versions'][$id]];
        }
        $service->assign($request->user(), $request->session()->get('user.business_id'), ['tasks' => $tasks, 'assignee_id' => $input['assignee_id'], 'notes' => $input['notes']]);
        return redirect()->route('hms.housekeeping.tasks.index')->with('status', ['success' => true, 'msg' => __('hms::lang.hk_task_saved')]);
    }

    public function update(Request $request, HousekeepingTaskService $service, int $task)
    {
        $service->transition($request->user(), $request->session()->get('user.business_id'), $task, $request->all());
        return redirect()->route('hms.housekeeping.tasks.show', $task)->with('status', ['success' => true, 'msg' => __('hms::lang.hk_task_saved')]);
    }

    public function edit(Request $request, HousekeepingTaskService $service, int $task)
    {
        $service->edit($request->user(), $request->session()->get('user.business_id'), $task, $request->all());
        return redirect()->route('hms.housekeeping.tasks.show', $task)->with('status', ['success' => true, 'msg' => __('hms::lang.hk_task_saved')]);
    }
}
