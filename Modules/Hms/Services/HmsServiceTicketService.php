<?php

namespace Modules\Hms\Services;

use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Entities\HmsServiceTicket;
use Modules\Hms\Entities\HmsRoomUnavailable;

class HmsServiceTicketService
{
    public const STATUSES = ['request' => ['new', 'assigned', 'in_progress', 'completed', 'cancelled'], 'maintenance' => ['open', 'assigned', 'in_progress', 'resolved', 'closed']];
    public function __construct(private HousekeepingService $rooms) {}

    public function permission(string $kind, string $action): string
    {
        abort_unless(isset(self::STATUSES[$kind]), 404);
        return 'hms.'.($kind === 'request' ? 'requests_' : 'maintenance_').$action;
    }

    public function authorize($actor, $business, $kind, $action): void
    {
        $this->rooms->authorize($actor, $business, $this->permission($kind, $action));
    }

    public function visible($actor, $business, $kind)
    {
        $all = $actor->can($this->permission($kind, 'all'));
        $this->authorize($actor, $business, $kind, $all ? 'all' : 'view');
        $query = HmsServiceTicket::where('business_id', $business)->where('kind', $kind)
            ->whereHas('room.roomType', fn ($q) => $q->where('business_id', $business));
        if (!$all) $query->where(fn ($q) => $q->where('reporter_id', $actor->id)->orWhere('assignee_id', $actor->id));
        return $query;
    }

    public function staff($business, $kind)
    {
        return User::where('business_id', $business)->where('user_type', 'user')->where('status', 'active')->where('allow_login', true)
            ->orderBy('first_name')->get()->filter(fn ($u) => $u->can($this->permission($kind, 'update')) && ($u->can($this->permission($kind, 'view')) || $u->can($this->permission($kind, 'all'))) && $u->permitted_locations($business) === 'all');
    }

    public function create($actor, $business, $kind, array $input)
    {
        $this->authorize($actor, $business, $kind, 'create');
        $data = Validator::make($input, [
            'creation_key' => 'required|uuid', 'hms_room_id' => 'required|integer', 'booking_id' => 'nullable|integer',
            'task_id' => 'nullable|integer', 'inspection_id' => 'nullable|integer', 'request_id' => 'nullable|integer',
            'category' => ['required', 'string', 'max:191', 'regex:/\S/u'], 'description' => ['required', 'string', 'max:5000', 'regex:/\S/u'],
            'priority' => ['required', Rule::in(HousekeepingTaskService::PRIORITIES)], 'source_department' => ['required', 'string', 'max:191', 'regex:/\S/u'],
            'availability_impact' => ['nullable', Rule::in(['none', 'block_requested'])],
            'due_at' => ($kind === 'request' ? 'required' : 'nullable').'|date_format:Y-m-d\TH:i',
            'assignee_id' => 'nullable|integer', 'photos' => 'nullable|array|max:5', 'photos.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
        ])->validate();
        abort_if($kind === 'request' && (!empty($data['photos']) || !empty($data['availability_impact'])), 422);
        if (!empty($data['assignee_id'])) {
            $this->authorize($actor, $business, $kind, 'all'); $this->authorize($actor, $business, $kind, 'assign');
            abort_unless($this->staff($business, $kind)->contains('id', $data['assignee_id']), 422, __('hms::lang.hk_ticket_staff_invalid'));
        }
        $files = $data['photos'] ?? []; unset($data['photos']);
        $fingerprint = hash('sha256', json_encode([$actor->id, $data, array_map(fn ($file) => hash_file('sha256', $file->getRealPath()), $files)]));
        $paths = [];
        try {
            return DB::transaction(function () use ($actor, $business, $kind, $data, $fingerprint, $files, &$paths) {
                // Same order as booking/settlement operations before room locks.
                \App\Business::whereKey($business)->lockForUpdate()->firstOrFail();
                $room = $this->rooms->rooms($business)->whereKey($data['hms_room_id'])->lockForUpdate()->firstOrFail();
                $existing = HmsServiceTicket::where('business_id', $business)->where('kind', $kind)->where('creation_key', $data['creation_key'])->first();
                if ($existing) { abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409, __('hms::lang.hk_conflict')); return $existing; }
                if (!empty($data['booking_id'])) {
                    abort_unless($this->rooms->bookings($business, $room->id)->where('transactions.id', $data['booking_id'])->whereNotNull('transactions.check_in')->exists(), 422, __('hms::lang.hk_ticket_stay_invalid'));
                }
                if (!empty($data['task_id'])) {
                    if ($actor->can('hms.housekeeping_inspect')) {
                        $this->rooms->authorize($actor, $business, 'hms.housekeeping_inspect');
                        $task = \Modules\Hms\Entities\HmsHousekeepingTask::where('business_id', $business)->findOrFail($data['task_id']);
                    } else $task = app(HousekeepingTaskService::class)->visible($actor, $business)->findOrFail($data['task_id']);
                    abort_unless((int)$task->hms_room_id === (int)$room->id, 422);
                }
                if (!empty($data['inspection_id'])) {
                    $this->rooms->authorize($actor, $business, 'hms.housekeeping_inspect');
                    abort_unless(DB::table('hms_housekeeping_inspections')->where('business_id', $business)->where('id', $data['inspection_id'])->where('hms_room_id', $room->id)->exists(), 404);
                }
                if (!empty($data['request_id'])) {
                    $request = $this->visible($actor, $business, 'request')->findOrFail($data['request_id']);
                    abort_unless((int)$request->hms_room_id === (int)$room->id, 422);
                }
                $ticket = HmsServiceTicket::create($data + ['business_id' => $business, 'kind' => $kind, 'fingerprint' => $fingerprint, 'reporter_id' => $actor->id, 'received_at' => now(), 'status' => empty($data['assignee_id']) ? ($kind === 'request' ? 'new' : 'open') : 'assigned', 'version' => 1]);
                foreach ($files as $file) {
                    $path = 'hms-ticket-photos/'.$business.'/'.$ticket->id.'/'.Str::uuid().'.'.$file->extension();
                    abort_unless(Storage::disk('local')->putFileAs(dirname($path), $file, basename($path)), 500);
                    $paths[] = $path;
                    DB::table('hms_service_ticket_photos')->insert(['business_id' => $business, 'ticket_id' => $ticket->id, 'path' => $path, 'mime' => $file->getMimeType(), 'uploaded_by' => $actor->id, 'created_at' => now()]);
                }
                $this->audit($ticket, $actor, 'created', null, $ticket->description);
                return $ticket;
            });
        } catch (\Throwable $error) { foreach ($paths as $path) Storage::disk('local')->delete($path); throw $error; }
    }

    public function update($actor, $business, $kind, int $id, array $input): void
    {
        $data = Validator::make($input, ['version' => 'required|integer|min:1', 'action' => ['required', Rule::in(['assign', 'start', 'complete', 'cancel', 'resolve', 'close', 'block', 'unblock'])], 'notes' => ['required', 'string', 'max:3000', 'regex:/\S/u'], 'assignee_id' => 'nullable|integer', 'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from'])->validate();
        $action = $data['action'];
        $supervisor = in_array($action, ['assign', 'cancel', 'close', 'block', 'unblock']);
        $this->authorize($actor, $business, $kind, $supervisor ? ($action === 'cancel' ? 'assign' : (in_array($action, ['block', 'unblock']) ? 'block' : $action)) : 'update');
        if ($supervisor) $this->authorize($actor, $business, $kind, 'all');
        DB::transaction(function () use ($actor, $business, $kind, $id, $data, $action, $supervisor) {
            \App\Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $ticket = $this->visible($actor, $business, $kind)->findOrFail($id);
            $room = $this->rooms->rooms($business)->whereKey($ticket->hms_room_id)->lockForUpdate()->firstOrFail();
            $ticket = $this->visible($actor, $business, $kind)->lockForUpdate()->findOrFail($id);
            abort_if($ticket->version !== (int)$data['version'], 409, __('hms::lang.hk_conflict'));
            if (!$supervisor) abort_unless((int)$ticket->assignee_id === (int)$actor->id, 403);
            $before = $ticket->toArray();
            if ($action === 'assign') {
                abort_unless(in_array($ticket->status, ['new', 'open', 'assigned', 'in_progress']), 422);
                abort_unless(!empty($data['assignee_id']) && $this->staff($business, $kind)->contains('id', $data['assignee_id']), 422, __('hms::lang.hk_ticket_staff_invalid'));
                abort_if((int)$ticket->assignee_id === (int)$data['assignee_id'], 422, __('hms::lang.hk_no_change'));
                $ticket->assignee_id = $data['assignee_id']; $ticket->status = 'assigned'; $ticket->started_at = null;
            } elseif ($action === 'start') {
                abort_unless($ticket->status === 'assigned', 422);
                abort_if(optional($room->housekeepingState)->dnd, 422, __('hms::lang.hk_task_start_blocked'));
                $ticket->status = 'in_progress'; $ticket->started_at = now();
            } elseif ($action === 'complete' && $kind === 'request') {
                abort_unless($ticket->status === 'in_progress', 422); $ticket->status = 'completed'; $ticket->completed_at = now(); $ticket->resolution_notes = $data['notes'];
            } elseif ($action === 'cancel' && $kind === 'request') {
                abort_unless(in_array($ticket->status, ['new', 'assigned', 'in_progress']), 422); $ticket->status = 'cancelled';
            } elseif ($action === 'resolve' && $kind === 'maintenance') {
                abort_unless($ticket->status === 'in_progress', 422); $ticket->status = 'resolved'; $ticket->resolved_at = now(); $ticket->resolution_notes = $data['notes'];
            } elseif ($action === 'close' && $kind === 'maintenance') {
                abort_unless($ticket->status === 'resolved' && (!$ticket->unavailable_id || $ticket->block_released_at), 422, __('hms::lang.hk_ticket_unblock_first'));
                $ticket->status = 'closed'; $ticket->closed_at = now();
            } elseif ($action === 'block' && $kind === 'maintenance') {
                abort_unless(in_array($ticket->status, ['open', 'assigned', 'in_progress']) && !$ticket->unavailable_id, 422);
                abort_unless(!empty($data['date_from']) && !empty($data['date_to']), 422);
                $clash = $this->rooms->bookings($business, $room->id)->where(function ($q) use ($data) {
                    $q->where(fn ($dates) => $dates->whereDate('transactions.hms_booking_arrival_date_time', '<=', $data['date_to'])->whereDate('transactions.hms_booking_departure_date_time', '>=', $data['date_from']));
                    if ($data['date_from'] <= now()->toDateString()) $q->orWhereNotNull('transactions.check_in');
                })->exists();
                abort_if($clash, 422, __('hms::lang.hk_ticket_booking_clash'));
                // Pending reservations must also remain visible and cannot be overwritten by a fault block.
                abort_if(DB::table('hms_booking_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('l.hms_room_id', $room->id)->where('t.business_id', $business)->where('t.type', 'hms_booking')->where('t.status', 'pending')->whereNull('t.check_out')->whereDate('t.hms_booking_arrival_date_time', '<=', $data['date_to'])->whereDate('t.hms_booking_departure_date_time', '>=', $data['date_from'])->exists(), 422, __('hms::lang.hk_ticket_booking_clash'));
                $block = HmsRoomUnavailable::create(['hms_rooms_id' => $room->id, 'date_from' => $data['date_from'], 'date_to' => $data['date_to'], 'unavailable_type' => 'maintenance', 'hms_maintenance_ticket_id' => $ticket->id]);
                $ticket->unavailable_id = $block->id; $ticket->block_released_at = null;
                $this->invalidateReady($ticket, $actor, 'maintenance_block');
            } elseif ($action === 'unblock' && $kind === 'maintenance') {
                abort_unless($ticket->status === 'resolved' && $ticket->unavailable_id && !$ticket->block_released_at, 422, __('hms::lang.hk_ticket_resolve_first'));
                HmsRoomUnavailable::where('id', $ticket->unavailable_id)->where('hms_maintenance_ticket_id', $ticket->id)->where('hms_rooms_id', $room->id)->delete();
                $ticket->block_released_at = now();
                $this->invalidateReady($ticket, $actor, 'maintenance_unblock');
            } else abort(422);
            $ticket->version++; $ticket->save();
            $this->audit($ticket, $actor, $action, $before, $data['notes']);
        });
    }

    private function invalidateReady($ticket, $actor, $action): void
    {
        $state = HmsHousekeepingState::firstOrNew(['business_id' => $ticket->business_id, 'hms_room_id' => $ticket->hms_room_id]);
        if (!$state->exists) $state->fill(['status' => 'unverified', 'dnd' => false, 'version' => 0]);
        $from = $state->status;
        if (in_array($state->status, ['ready', 'unverified'])) $state->status = 'dirty';
        $state->version++; $state->save();
        DB::table('hms_housekeeping_histories')->insert(['business_id' => $ticket->business_id, 'hms_room_id' => $ticket->hms_room_id, 'actor_id' => $actor->id, 'action' => $action, 'from_status' => $from, 'to_status' => $state->status, 'from_dnd' => $state->dnd, 'to_dnd' => $state->dnd, 'version' => $state->version, 'reason' => $ticket->reference, 'created_at' => now()]);
    }

    private function audit($ticket, $actor, $action, $before, $notes): void
    {
        DB::table('hms_service_ticket_histories')->insert(['business_id' => $ticket->business_id, 'ticket_id' => $ticket->id, 'actor_id' => $actor->id, 'action' => $action, 'before' => $before ? json_encode($before) : null, 'after' => json_encode($ticket->toArray()), 'notes' => $notes, 'created_at' => now()]);
        app(HousekeepingAlerts::class)->record($ticket->business_id,$ticket->kind,$ticket->id,$ticket->version,$action,$ticket->reference);
    }
}
