<?php

namespace Modules\Hms\Services;

use App\Utils\ModuleUtil;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Entities\HmsRoom;

class HousekeepingService
{
    public const STATUSES = ['unverified', 'dirty', 'cleaning', 'awaiting_inspection', 'ready'];

    public function authorize($actor, $businessId, string $permission = 'hms.housekeeping_view'): void
    {
        abort_unless((int) $actor->business_id === (int) $businessId, 403);
        abort_unless($actor->can('superadmin') || app(ModuleUtil::class)->hasThePermissionInSubscription($businessId, 'hms_module'), 403);
        abort_unless($actor->can($permission), 403);
        // HMS rooms have no verified BusinessLocation mapping. Never infer one from building.location.
        abort_unless($actor->permitted_locations($businessId) === 'all', 403, __('hms::lang.hk_location_scope'));
    }

    public function rooms($businessId)
    {
        return HmsRoom::whereHas('roomType', fn ($q) => $q->where('business_id', $businessId));
    }

    public function occupied($businessId, $roomId): bool
    {
        return $this->bookings($businessId, $roomId)->whereNotNull('transactions.check_in')->exists();
    }

    public function bookings($businessId, $roomId)
    {
        return DB::table('hms_booking_lines as lines')->join('transactions', 'transactions.id', '=', 'lines.transaction_id')
            ->where('lines.hms_room_id', $roomId)->where('transactions.business_id', $businessId)
            ->where('transactions.type', 'hms_booking')->where('transactions.status', 'confirmed')
            ->whereNull('transactions.check_out');
    }

    public function blocked($roomId): bool
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('hms_service_tickets') &&
            DB::table('hms_service_tickets as tickets')->join('hms_room_unavailables as blocks', 'blocks.id', '=', 'tickets.unavailable_id')
                ->where('tickets.kind', 'maintenance')->where('tickets.hms_room_id', $roomId)->whereNull('tickets.block_released_at')->whereDate('blocks.date_from', '<=', now()->toDateString())->exists()) return true;
        return DB::table('hms_room_unavailables')->where('hms_rooms_id', $roomId)
            ->whereDate('date_from', '<=', now()->toDateString())->whereDate('date_to', '>=', now()->toDateString())->exists();
    }

    public function transition($actor, $businessId, int $roomId, array $input): void
    {
        abort_unless(in_array($input['action'], ['dirty', 'release', 'dnd_on', 'dnd_off'], true), 422);
        $this->authorize($actor, $businessId);
        $this->authorize($actor, $businessId, $input['action'] === 'release' ? 'hms.housekeeping_release' : 'hms.housekeeping_update');
        DB::transaction(function () use ($actor, $businessId, $roomId, $input) {
            // Lock the parent even for the first state write; this serializes lazy initialization.
            $this->rooms($businessId)->where('hms_rooms.id', $roomId)->lockForUpdate()->firstOrFail();
            $state = HmsHousekeepingState::where('business_id', $businessId)->where('hms_room_id', $roomId)->first();
            $state = $state ?: new HmsHousekeepingState(['business_id' => $businessId, 'hms_room_id' => $roomId, 'status' => 'unverified', 'dnd' => false, 'version' => 0]);
            abort_if($state->version !== (int) $input['version'], 409, __('hms::lang.hk_conflict'));
            $before = [$state->status, $state->dnd];
            if (in_array($input['action'], ['dirty', 'release'], true)) {
                $hasTask = \Illuminate\Support\Facades\Schema::hasTable('hms_housekeeping_tasks') &&
                    \Modules\Hms\Entities\HmsHousekeepingTask::where('business_id', $businessId)->where('hms_room_id', $roomId)
                        ->whereIn('status', HousekeepingTaskService::OPEN)->exists();
                abort_if($hasTask || in_array($state->status, ['cleaning', 'awaiting_inspection']), 422, __('hms::lang.hk_task_room_busy'));
            }
            if ($input['action'] === 'release') {
                abort_unless(in_array($state->status, ['unverified', 'dirty'], true), 422);
                abort_if($state->dnd || $this->occupied($businessId, $roomId) || $this->blocked($roomId), 422, __('hms::lang.hk_release_blocked'));
                $state->status = 'ready';
            } elseif ($input['action'] === 'dirty') {
                $state->status = 'dirty';
            } else {
                $state->dnd = $input['action'] === 'dnd_on';
            }
            abort_if($before === [$state->status, $state->dnd], 422, __('hms::lang.hk_no_change'));
            $state->version++;
            $state->save();
            DB::table('hms_housekeeping_histories')->insert([
                'business_id' => $businessId, 'hms_room_id' => $roomId, 'actor_id' => $actor->id,
                'action' => $input['action'], 'from_status' => $before[0], 'to_status' => $state->status,
                'from_dnd' => $before[1], 'to_dnd' => $state->dnd, 'version' => $state->version,
                'reason' => trim($input['reason']), 'created_at' => now(),
            ]);
        });
    }
}
