<?php

namespace Modules\Hms\Services;

use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Entities\HmsHousekeepingTask;

class HousekeepingTaskService
{
    public const TYPES = ['checkout', 'stayover', 'deep_clean', 'corrective', 'guest_request'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const STATUSES = ['new', 'assigned', 'accepted', 'in_progress', 'completed', 'cancelled'];
    public const OPEN = ['new', 'assigned', 'accepted', 'in_progress'];

    public function __construct(private HousekeepingService $rooms) {}

    public function authorize($actor, $businessId, $permission): void
    {
        $this->rooms->authorize($actor, $businessId, $permission);
    }

    public function visible($actor, $businessId)
    {
        $permission = $actor->can('hms.housekeeping_tasks_all') ? 'hms.housekeeping_tasks_all' : 'hms.housekeeping_tasks_own';
        $this->authorize($actor, $businessId, $permission);
        $query = HmsHousekeepingTask::where('business_id', $businessId)
            ->whereHas('room.roomType', fn ($q) => $q->where('business_id', $businessId));
        if (!$actor->can('hms.housekeeping_tasks_all')) $query->where('assignee_id', $actor->id);
        return $query;
    }

    public function staff($businessId)
    {
        return User::where('business_id', $businessId)->where('user_type', 'user')->where('status', 'active')->where('allow_login', 1);
    }

    private function assignee($businessId, $id): void
    {
        if (!$id) return;
        $staff = $this->staff($businessId)->findOrFail($id);
        abort_unless($staff->can('hms.housekeeping_tasks_own') && $staff->can('hms.housekeeping_tasks_update_own') && $staff->permitted_locations($businessId) === 'all', 422, __('hms::lang.hk_task_staff_invalid'));
    }

    public function create($actor, $businessId, array $input)
    {
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_all');
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_create');
        $input = Validator::make($input, [
            'rooms' => 'required|array|min:1|max:100', 'rooms.*' => 'required|integer|distinct',
            'creation_key' => 'required|uuid', 'type' => ['required', Rule::in(self::TYPES)],
            'priority' => ['required', Rule::in(self::PRIORITIES)], 'due_at' => 'required|date_format:Y-m-d\TH:i',
            'expected_minutes' => 'nullable|integer|min:1|max:1440', 'instructions' => 'nullable|string|max:5000', 'assignee_id' => 'nullable|integer|min:1',
        ])->validate();
        if (!empty($input['assignee_id'])) {
            $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_assign');
            $this->assignee($businessId, $input['assignee_id']);
        }
        return DB::transaction(function () use ($actor, $businessId, $input) {
            $ids = array_map('intval', $input['rooms']); sort($ids);
            $rooms = $this->rooms->rooms($businessId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($rooms->count() === count($ids), 404);
            // The same browser submission can be retried without creating more tasks.
            $existing = HmsHousekeepingTask::where('business_id', $businessId)->where('creation_key', $input['creation_key'])->get();
            if ($existing->isNotEmpty()) {
                $existingIds = $existing->pluck('hms_room_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                abort_unless($existingIds === $ids && $existing->every(fn ($task) => $task->created_by == $actor->id && $task->type === $input['type'] && $task->priority === $input['priority'] && $task->due_at->format('Y-m-d\TH:i') === $input['due_at'] && (int)$task->expected_minutes === (int)($input['expected_minutes'] ?? 0) && (string)$task->instructions === (string)($input['instructions'] ?? '') && (int)$task->assignee_id === (int)($input['assignee_id'] ?? 0)), 409, __('hms::lang.hk_conflict'));
                return $existing;
            }
            $options = app(HousekeepingOptions::class)->get($businessId);
            abort_unless(in_array($input['type'], $options['task_types']) && in_array($input['priority'], $options['priorities']), 422, __('hms::lang.ho_disabled_choice'));
            $tasks = collect();
            foreach ($rooms as $room) {
                abort_if(HmsHousekeepingTask::where('business_id', $businessId)->where('hms_room_id', $room->id)->whereIn('status', self::OPEN)->exists(), 422, __('hms::lang.hk_task_room_busy'));
                $state = $room->housekeepingState;
                abort_if($state && in_array($state->status, ['cleaning', 'awaiting_inspection']), 422, __('hms::lang.hk_task_room_busy'));
                $task = HmsHousekeepingTask::create([
                    'business_id' => $businessId, 'hms_room_id' => $room->id, 'creation_key' => $input['creation_key'],
                    'type' => $input['type'], 'priority' => $input['priority'], 'due_at' => $input['due_at'],
                    'expected_minutes' => $input['expected_minutes'] ?? null, 'instructions' => $input['instructions'] ?? null,
                    'assignee_id' => $input['assignee_id'] ?? null, 'created_by' => $actor->id,
                    'status' => empty($input['assignee_id']) ? 'new' : 'assigned', 'version' => 1,
                ]);
                $this->audit($task, $actor, 'created', null, $task->instructions);
                $this->roomState($task, $actor, 'dirty');
                $tasks->push($task);
            }
            return $tasks;
        });
    }

    public function assign($actor, $businessId, array $input): void
    {
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_all');
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_assign');
        $input = Validator::make($input, ['tasks' => 'required|array|min:1|max:100', 'tasks.*.id' => 'required|integer|distinct', 'tasks.*.version' => 'required|integer|min:1', 'assignee_id' => 'required|integer|min:1', 'notes' => ['required', 'string', 'max:2000', 'regex:/\S/u']])->validate();
        $this->assignee($businessId, $input['assignee_id']);
        DB::transaction(function () use ($actor, $businessId, $input) {
            $items = collect($input['tasks'])->sortBy('id');
            // Use room-before-task locking consistently with staff transitions.
            $roomIds = HmsHousekeepingTask::where('business_id', $businessId)->whereIn('id', $items->pluck('id'))->pluck('hms_room_id');
            $this->rooms->rooms($businessId)->whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($items as $item) {
                $task = $this->visible($actor, $businessId)->lockForUpdate()->findOrFail($item['id']);
                abort_if($task->version !== (int)$item['version'], 409, __('hms::lang.hk_conflict'));
                abort_unless(in_array($task->status, self::OPEN), 422);
                abort_if((int)$task->assignee_id === (int)$input['assignee_id'], 422, __('hms::lang.hk_no_change'));
                $before = $task->toArray();
                $wasStarted = $task->status === 'in_progress';
                $task->fill(['assignee_id' => $input['assignee_id'], 'status' => 'assigned', 'accepted_at' => null, 'started_at' => null]);
                $task->version++; $task->save();
                $this->audit($task, $actor, 'assigned', $before, $input['notes']);
                if ($wasStarted) $this->roomState($task, $actor, 'dirty');
            }
        });
    }

    public function transition($actor, $businessId, int $id, array $input): void
    {
        $input = Validator::make($input, ['action' => ['required', Rule::in(['accept', 'start', 'complete', 'cancel'])], 'version' => 'required|integer|min:1', 'notes' => ['required', 'string', 'max:2000', 'regex:/\S/u']])->validate();
        if ($input['action'] === 'cancel') {
            $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_all');
            $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_assign');
        } else {
            $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_own');
            $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_update_own');
        }
        DB::transaction(function () use ($actor, $businessId, $id, $input) {
            $task = $this->visible($actor, $businessId)->findOrFail($id);
            $this->rooms->rooms($businessId)->where('id', $task->hms_room_id)->lockForUpdate()->firstOrFail();
            $task = $this->visible($actor, $businessId)->lockForUpdate()->findOrFail($id);
            abort_if($task->version !== (int)$input['version'], 409, __('hms::lang.hk_conflict'));
            $before = $task->toArray();
            if ($input['action'] === 'cancel') {
                abort_unless(in_array($task->status, self::OPEN), 422);
                $task->status = 'cancelled';
                $this->roomState($task, $actor, 'dirty');
            } else {
                abort_unless((int)$task->assignee_id === (int)$actor->id, 403);
                $expected = ['accept' => 'assigned', 'start' => 'accepted', 'complete' => 'in_progress'];
                abort_unless($task->status === $expected[$input['action']], 422, __('hms::lang.hk_task_transition_invalid'));
                if ($input['action'] === 'accept') { $task->status = 'accepted'; $task->accepted_at = now(); }
                if ($input['action'] === 'start') {
                    $state = HmsHousekeepingState::where('business_id', $businessId)->where('hms_room_id', $task->hms_room_id)->first();
                    abort_if(optional($state)->dnd || $this->rooms->blocked($task->hms_room_id), 422, __('hms::lang.hk_task_start_blocked'));
                    abort_if($task->type === 'checkout' && $this->rooms->occupied($businessId, $task->hms_room_id), 422, __('hms::lang.hk_task_checkout_occupied'));
                    $task->status = 'in_progress'; $task->started_at = now();
                    $this->roomState($task, $actor, 'cleaning');
                }
                if ($input['action'] === 'complete') {
                    if (\Illuminate\Support\Facades\Schema::hasTable('hms_housekeeping_checklists')) {
                        $task->inspection_snapshot = json_encode(app(HousekeepingInspectionService::class)->checklist($businessId, $task->room->hms_room_type_id));
                        $task->inspection_decision = null;
                        $task->inspector_id = null;
                    }
                    $task->status = 'completed'; $task->completed_at = now(); $task->completion_notes = $input['notes'];
                    $this->roomState($task, $actor, 'awaiting_inspection');
                }
            }
            $task->version++; $task->save();
            $this->audit($task, $actor, $input['action'], $before, $input['notes']);
        });
    }

    public function edit($actor, $businessId, int $id, array $input): void
    {
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_all');
        $this->authorize($actor, $businessId, 'hms.housekeeping_tasks_create');
        $input = Validator::make($input, ['version' => 'required|integer|min:1', 'priority' => ['required', Rule::in(self::PRIORITIES)], 'due_at' => 'required|date_format:Y-m-d\TH:i', 'expected_minutes' => 'nullable|integer|min:1|max:1440', 'instructions' => 'nullable|string|max:5000', 'notes' => ['required', 'string', 'max:2000', 'regex:/\S/u']])->validate();
        DB::transaction(function () use ($actor, $businessId, $id, $input) {
            $task = $this->visible($actor, $businessId)->lockForUpdate()->findOrFail($id);
            abort_if($task->version !== (int)$input['version'], 409, __('hms::lang.hk_conflict'));
            abort_unless(in_array($task->status, ['new', 'assigned', 'accepted']), 422, __('hms::lang.hk_task_transition_invalid'));
            $before = $task->toArray();
            $task->fill(collect($input)->only(['priority', 'due_at', 'expected_minutes', 'instructions'])->all());
            $task->version++; $task->save();
            $this->audit($task, $actor, 'edited', $before, $input['notes']);
        });
    }

    public function audit($task, $actor, $action, $before, $notes): void
    {
        DB::table('hms_housekeeping_task_histories')->insert(['business_id' => $task->business_id, 'task_id' => $task->id, 'actor_id' => $actor->id, 'action' => $action, 'before' => $before ? json_encode($before) : null, 'after' => json_encode($task->toArray()), 'notes' => $notes, 'created_at' => now()]);
        app(HousekeepingAlerts::class)->record($task->business_id,'task',$task->id,$task->version,$action,$task->reference);
    }

    public function roomState($task, $actor, $status): void
    {
        $state = HmsHousekeepingState::firstOrNew(['business_id' => $task->business_id, 'hms_room_id' => $task->hms_room_id]);
        if (!$state->exists) $state->fill(['status' => 'unverified', 'dnd' => false, 'version' => 0]);
        $from = $state->status;
        $state->status = $status; $state->version++; $state->save();
        DB::table('hms_housekeeping_histories')->insert(['business_id' => $task->business_id, 'hms_room_id' => $task->hms_room_id, 'actor_id' => $actor->id, 'action' => 'task_'.$status, 'from_status' => $from, 'to_status' => $status, 'from_dnd' => $state->dnd, 'to_dnd' => $state->dnd, 'version' => $state->version, 'reason' => $task->reference, 'created_at' => now()]);
    }
}
