<?php

namespace Modules\Hms\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Hms\Entities\HmsHousekeepingTask;
use Modules\Hms\Entities\HmsHousekeepingState;

class HousekeepingInspectionService
{
    public function __construct(private HousekeepingService $rooms) {}

    public function policy($businessId)
    {
        $policy = DB::table('hms_housekeeping_policies')->where('business_id', $businessId)->first();
        if (!$policy) throw ValidationException::withMessages(['housekeeping' => __('hms::lang.hk_policy_required')]);
        return $policy;
    }

    public function checklist($businessId, $roomTypeId): array
    {
        $template = DB::table('hms_housekeeping_checklists')->where('business_id', $businessId)->where('active', true)
            ->where(fn ($q) => $q->where('room_type_id', $roomTypeId)->orWhereNull('room_type_id'))
            ->orderByRaw('room_type_id IS NULL ASC')->orderByDesc('id')->first();
        if (!$template) throw ValidationException::withMessages(['checklist' => __('hms::lang.hk_checklist_required')]);
        return ['id' => $template->id, 'name' => $template->name, 'revision' => $template->revision, 'items' => json_decode($template->items, true)];
    }

    public function savePolicy($actor, $businessId, array $input): void
    {
        $this->rooms->authorize($actor, $businessId, 'hms.housekeeping_settings');
        $data = Validator::make($input, ['version' => 'required|integer|min:0', 'allow_self_inspection' => 'required|boolean', 'require_ready_checkin' => 'required|boolean', 'checkout_due_minutes' => 'required|integer|min:0|max:10080','reason'=>'sometimes|required|string|max:2000'])->validate();
        DB::transaction(function () use ($actor, $businessId, $data) {
            \App\Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            $old = DB::table('hms_housekeeping_policies')->where('business_id', $businessId)->first();
            abort_if((int)($old->version ?? 0) !== (int)$data['version'], 409, __('hms::lang.hk_conflict'));
            DB::table('hms_housekeeping_policies')->updateOrInsert(['business_id' => $businessId], ['allow_self_inspection' => $data['allow_self_inspection'], 'require_ready_checkin' => $data['require_ready_checkin'], 'checkout_due_minutes' => $data['checkout_due_minutes'], 'version' => $data['version'] + 1, 'updated_by' => $actor->id, 'created_at' => $old->created_at ?? now(), 'updated_at' => now()]);
            $after=DB::table('hms_housekeeping_policies')->where('business_id',$businessId)->first();
            DB::table('hms_housekeeping_policy_histories')->insert(['business_id' => $businessId, 'actor_id' => $actor->id, 'before' => $old ? json_encode($old) : null, 'after' => json_encode($after), 'created_at' => now()]);
            if(\Illuminate\Support\Facades\Schema::hasTable('hms_housekeeping_operations_audit'))app(HousekeepingOptions::class)->audit($actor,$businessId,'inspection_policy',$old,$after,$data['reason']??'Policy configuration');
        });
    }

    public function saveChecklist($actor, $businessId, array $input): void
    {
        $this->rooms->authorize($actor, $businessId, 'hms.housekeeping_settings');
        $data = Validator::make($input, ['name' => 'required|string|max:191', 'items' => 'required|string|max:10000', 'room_type_id' => 'nullable|integer', 'previous_id' => 'nullable|integer', 'active' => 'required|boolean','reason'=>'sometimes|required|string|max:2000'])->validate();
        $items = array_values(array_filter(array_map('trim', preg_split('/\R/u', $data['items']))));
        if (!$items || count($items) > 100 || count($items) !== count(array_unique($items))) throw ValidationException::withMessages(['items' => __('hms::lang.hk_checklist_items_invalid')]);
        if (!empty($data['room_type_id'])) \Modules\Hms\Entities\HmsRoomType::where('business_id', $businessId)->findOrFail($data['room_type_id']);
        DB::transaction(function () use ($actor, $businessId, $data, $items) {
            \App\Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            $old = empty($data['previous_id']) ? null : DB::table('hms_housekeeping_checklists')->where('business_id', $businessId)->where('id', $data['previous_id'])->first();
            abort_if(!empty($data['previous_id']) && !$old, 404);
            if ($old) {
                abort_if(DB::table('hms_housekeeping_checklists')->where('business_id', $businessId)->where('template_key', $old->template_key)->where('revision', '>', $old->revision)->exists(), 409, __('hms::lang.hk_conflict'));
                DB::table('hms_housekeeping_checklists')->where('id', $old->id)->update(['active' => false, 'updated_at' => now()]);
            }
            $id=DB::table('hms_housekeeping_checklists')->insertGetId(['business_id' => $businessId, 'template_key' => $old->template_key ?? (string)Str::uuid(), 'revision' => ($old->revision ?? 0) + 1, 'name' => $data['name'], 'room_type_id' => $data['room_type_id'] ?? null, 'items' => json_encode($items), 'active' => $data['active'], 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            if(\Illuminate\Support\Facades\Schema::hasTable('hms_housekeeping_operations_audit'))app(HousekeepingOptions::class)->audit($actor,$businessId,'checklist_revision',$old,DB::table('hms_housekeeping_checklists')->where('id',$id)->first(),$data['reason']??'Checklist revision');
        });
    }

    public function inspect($actor, $businessId, int $taskId, array $input): void
    {
        $this->rooms->authorize($actor, $businessId, 'hms.housekeeping_inspect');
        $input = Validator::make($input, ['version' => 'required|integer|min:1', 'room_version' => 'required|integer|min:0', 'decision' => ['required', Rule::in(['approved', 'rejected'])], 'results' => 'required|array|min:1|max:100', 'results.*' => ['required', Rule::in(['pass', 'fail', 'na'])], 'comments' => ['required', 'string', 'max:5000', 'regex:/\S/u'], 'checklist_id' => 'required|integer'])->validate();
        DB::transaction(function () use ($actor, $businessId, $taskId, $input) {
            $task = HmsHousekeepingTask::where('business_id', $businessId)->findOrFail($taskId);
            $room = $this->rooms->rooms($businessId)->whereKey($task->hms_room_id)->lockForUpdate()->firstOrFail();
            $task = HmsHousekeepingTask::where('business_id', $businessId)->lockForUpdate()->findOrFail($taskId);
            $state = $room->housekeepingState;
            abort_if($task->version !== (int)$input['version'] || (int)optional($state)->version !== (int)$input['room_version'], 409, __('hms::lang.hk_conflict'));
            abort_unless($task->status === 'completed' && !$task->inspection_decision && optional($state)->status === 'awaiting_inspection', 422);
            abort_if(HmsHousekeepingTask::where('business_id', $businessId)->where('hms_room_id', $room->id)->where('id', '>', $task->id)->exists(), 422, __('hms::lang.hk_conflict'));
            $policy = $this->policy($businessId);
            abort_if(!$policy->allow_self_inspection && (int)$task->assignee_id === (int)$actor->id, 403, __('hms::lang.hk_self_inspection_denied'));
            $snapshot = $task->inspection_snapshot ? json_decode($task->inspection_snapshot, true) : $this->checklist($businessId, $room->hms_room_type_id);
            abort_if((int)$snapshot['id'] !== (int)$input['checklist_id'] || array_keys($input['results']) !== range(0, count($snapshot['items']) - 1), 422, __('hms::lang.hk_checklist_results_invalid'));
            $failed = in_array('fail', $input['results'], true);
            abort_if(($input['decision'] === 'approved' && $failed) || ($input['decision'] === 'rejected' && !$failed), 422, __('hms::lang.hk_checklist_results_invalid'));
            if ($input['decision'] === 'approved') abort_if($state->dnd || $this->rooms->blocked($room->id), 422, __('hms::lang.hk_release_blocked'));
            $before = $task->toArray();
            DB::table('hms_housekeeping_inspections')->insert(['business_id' => $businessId, 'task_id' => $taskId, 'hms_room_id' => $room->id, 'task_version' => $task->version, 'inspector_id' => $actor->id, 'checklist' => json_encode($snapshot), 'results' => json_encode($input['results']), 'policy_snapshot' => json_encode($policy), 'decision' => $input['decision'], 'comments' => $input['comments'], 'created_at' => now()]);
            $task->inspection_snapshot = json_encode($snapshot); $task->inspection_decision = $input['decision']; $task->inspector_id = $actor->id;
            if ($input['decision'] === 'rejected') {
                $task->status = $task->assignee_id ? 'assigned' : 'new';
                $task->accepted_at = null; $task->started_at = null; $task->completed_at = null;
                $task->instructions = $task->instructions."\n".__('hms::lang.hk_corrective_notes').': '.$input['comments'];
            }
            $task->version++; $task->save();
            app(HousekeepingAlerts::class)->record($businessId,'task',$task->id,$task->version,'inspection_'.$input['decision'],$task->reference);
            DB::table('hms_housekeeping_task_histories')->insert(['business_id' => $businessId, 'task_id' => $taskId, 'actor_id' => $actor->id, 'action' => 'inspection_'.$input['decision'], 'before' => json_encode($before), 'after' => json_encode($task->toArray()), 'notes' => $input['comments'], 'created_at' => now()]);
            $from = $state->status; $state->status = $input['decision'] === 'approved' ? 'ready' : 'dirty'; $state->version++; $state->save();
            DB::table('hms_housekeeping_histories')->insert(['business_id' => $businessId, 'hms_room_id' => $room->id, 'actor_id' => $actor->id, 'action' => 'inspection_'.$input['decision'], 'from_status' => $from, 'to_status' => $state->status, 'from_dnd' => $state->dnd, 'to_dnd' => $state->dnd, 'version' => $state->version, 'reason' => $task->reference.' '.$input['comments'], 'created_at' => now()]);
        });
    }
}
