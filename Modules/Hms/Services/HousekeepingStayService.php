<?php

namespace Modules\Hms\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Hms\Entities\HmsHousekeepingTask;

class HousekeepingStayService
{
    public function __construct(private HousekeepingService $rooms, private HousekeepingInspectionService $inspections) {}

    public function guardCheckin($actor, $booking, array $roomIds = null): void
    {
        abort_unless((int)$actor->business_id === (int)$booking->business_id, 403);
        abort_unless($actor->permitted_locations($booking->business_id) === 'all', 403, __('hms::lang.hk_location_scope'));
        $policy = $this->inspections->policy($booking->business_id);
        $ids = $roomIds ?? DB::table('hms_booking_lines')->where('transaction_id', $booking->id)->pluck('hms_room_id')->all();
        $ids = array_unique(array_map('intval', $ids)); sort($ids);
        $rooms = $this->rooms->rooms($booking->business_id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        if (!$ids || $rooms->count() !== count($ids)) throw ValidationException::withMessages(['rooms' => __('hms::lang.hk_checkin_rooms_invalid')]);
        foreach ($rooms as $room) {
            $state = $room->housekeepingState;
            $occupied = $this->rooms->bookings($booking->business_id, $room->id)->whereNotNull('transactions.check_in')->where('transactions.id', '!=', $booking->id)->exists();
            $open = HmsHousekeepingTask::where('business_id', $booking->business_id)->where('hms_room_id', $room->id)->whereIn('status', HousekeepingTaskService::OPEN)->exists();
            if ($occupied || $this->rooms->blocked($room->id) || optional($state)->dnd || ($policy->require_ready_checkin && (optional($state)->status !== 'ready' || $open))) {
                throw ValidationException::withMessages(['rooms' => __('hms::lang.hk_checkin_not_ready', ['room' => $room->room_number])]);
            }
        }
    }

    public function checkout($actor, $booking): void
    {
        abort_unless($booking->check_out && (int)$booking->business_id === (int)$actor->business_id, 422);
        $ids = DB::table('hms_booking_lines')->where('transaction_id', $booking->id)->pluck('hms_room_id')->all();
        $this->release($actor, $booking, $ids, 'checkout:'.$booking->id);
    }

    // Called inside the successful booking/settlement transaction; a failure rolls everything back.
    public function release($actor, $booking, array $roomIds, string $source): void
    {
        abort_unless((int)$actor->business_id === (int)$booking->business_id, 403);
        if (!$roomIds) return;
        abort_unless($actor->permitted_locations($booking->business_id) === 'all', 403, __('hms::lang.hk_location_scope'));
        $policy = $this->inspections->policy($booking->business_id);
        $ids = array_unique(array_map('intval', $roomIds)); sort($ids);
        $rooms = $this->rooms->rooms($booking->business_id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        abort_unless(count($ids) === $rooms->count(), 422, __('hms::lang.hk_checkin_rooms_invalid'));
        foreach ($rooms as $room) {
            if (DB::table('hms_housekeeping_release_receipts')->where('business_id', $booking->business_id)->where('source_key', $source)->where('hms_room_id', $room->id)->exists()) continue;
            // Keep a still-occupied shared room unchanged until its last booking line/stay releases it.
            if ($this->rooms->occupied($booking->business_id, $room->id)) continue;
            foreach (HmsHousekeepingTask::where('business_id', $booking->business_id)->where('hms_room_id', $room->id)->where('status', 'completed')->whereNull('inspection_decision')->lockForUpdate()->get() as $previous) {
                $before = $previous->toArray();
                $previous->inspection_decision = 'superseded'; $previous->version++; $previous->save();
                app(HousekeepingTaskService::class)->audit($previous, $actor, 'checkout_superseded', $before, $source);
            }
            $task = HmsHousekeepingTask::where('business_id', $booking->business_id)->where('hms_room_id', $room->id)->whereIn('status', HousekeepingTaskService::OPEN)->lockForUpdate()->first();
            if ($task) {
                $before = $task->toArray();
                $task->status = $task->assignee_id ? 'assigned' : 'new';
                $task->accepted_at = null; $task->started_at = null; $task->type = 'checkout';
                $task->due_at = now()->addMinutes($policy->checkout_due_minutes);
                $task->instructions = $task->instructions."\n".__('hms::lang.hk_checkout_cleaning').': '.$booking->id;
                $task->version++; $task->save();
            } else {
                $before = null;
                $task = HmsHousekeepingTask::create(['business_id' => $booking->business_id, 'hms_room_id' => $room->id, 'creation_key' => (string)Str::uuid(), 'type' => 'checkout', 'priority' => 'normal', 'status' => 'new', 'created_by' => $actor->id, 'due_at' => now()->addMinutes($policy->checkout_due_minutes), 'instructions' => __('hms::lang.hk_checkout_cleaning').': '.$booking->id, 'version' => 1]);
            }
            app(HousekeepingTaskService::class)->roomState($task, $actor, 'dirty');
            app(HousekeepingTaskService::class)->audit($task, $actor, 'checkout', $before, $source);
            DB::table('hms_housekeeping_release_receipts')->insert(['business_id' => $booking->business_id, 'source_key' => $source, 'hms_room_id' => $room->id, 'task_id' => $task->id, 'created_at' => now()]);
        }
    }
}
