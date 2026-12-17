<?php
namespace Modules\Hms\Services;

use App\{Business, Contact, User};
use Illuminate\Support\Facades\{DB, Storage, Validator};
use Illuminate\Support\Str;
use Modules\Hms\Entities\HmsLostItem;

class HmsLostFoundService
{
    public function __construct(private HousekeepingService $rooms) {}
    public function authorize($actor, $business, $action = 'view') { $this->rooms->authorize($actor, $business, 'hms.lost_found_'.$action); }
    public function visible($actor, $business) { $this->authorize($actor, $business); return HmsLostItem::where('business_id', $business); }
    public function guests($actor, $business) {
        $query = Contact::where('business_id', $business)->onlyCustomers();
        if ($actor->selected_contacts) $query->whereHas('userHavingAccess', fn ($q) => $q->where('users.id', $actor->id));
        return $query;
    }
    public function create($actor, $business, array $input)
    {
        $this->authorize($actor, $business, 'create');
        $data = Validator::make($input, ['creation_key' => 'required|uuid', 'description' => ['required','string','max:5000','regex:/\S/u'], 'found_place' => 'required|string|max:191', 'found_at' => 'required|date_format:Y-m-d\TH:i|before_or_equal:now', 'room_id' => 'nullable|integer', 'task_id' => 'nullable|integer', 'finder_id' => 'required|integer', 'storage_location' => 'required|string|max:191', 'guest_id' => 'nullable|integer', 'notes' => 'nullable|string|max:3000', 'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120'])->validate();
        if (!empty($data['guest_id'])) { $this->authorize($actor, $business, 'guest'); $this->guests($actor, $business)->findOrFail($data['guest_id']); }
        if (!empty($data['room_id'])) $this->rooms->rooms($business)->findOrFail($data['room_id']);
        if (!empty($data['task_id'])) {
            if ($actor->can('hms.housekeeping_inspect')) {
                $this->rooms->authorize($actor, $business, 'hms.housekeeping_inspect');
                $task = \Modules\Hms\Entities\HmsHousekeepingTask::where('business_id', $business)->findOrFail($data['task_id']);
            } else $task = app(HousekeepingTaskService::class)->visible($actor, $business)->findOrFail($data['task_id']);
            abort_unless(!empty($data['room_id']) && (int)$task->hms_room_id === (int)$data['room_id'], 422);
        }
        User::where('business_id', $business)->where('user_type','user')->findOrFail($data['finder_id']);
        $photo = $data['photo'] ?? null; unset($data['photo']);
        $hash = hash('sha256', json_encode([$actor->id, $data, $photo ? hash_file('sha256', $photo->getRealPath()) : null])); $path = null;
        try {
            return DB::transaction(function () use ($actor, $business, $data, $photo, $hash, &$path) {
                Business::whereKey($business)->lockForUpdate()->firstOrFail();
                $old = HmsLostItem::where('business_id', $business)->where('creation_key', $data['creation_key'])->first();
                if ($old) { abort_unless(hash_equals($old->fingerprint, $hash), 409, __('hms::lang.hk_conflict')); return $old; }
                $item = HmsLostItem::create($data + ['business_id' => $business, 'fingerprint' => $hash, 'status' => 'found', 'version' => 1]);
                if ($photo) {
                    $path = 'hms-lost-found/'.$business.'/'.$item->id.'/'.Str::uuid().'.'.$photo->extension();
                    abort_unless(Storage::disk('local')->putFileAs(dirname($path), $photo, basename($path)), 500);
                    $item->photo_path = $path; $item->photo_mime = $photo->getMimeType(); $item->save();
                }
                $this->audit($item, $actor, 'found', null, $data['notes'] ?? $data['description']); return $item;
            });
        } catch (\Throwable $e) { if ($path) Storage::disk('local')->delete($path); throw $e; }
    }
    public function update($actor, $business, int $id, array $input): void
    {
        $data = Validator::make($input, ['action' => 'required|in:store,return,dispose', 'version' => 'required|integer|min:1', 'reason' => ['required','string','max:3000','regex:/\S/u'], 'storage_location' => 'nullable|string|max:191', 'recipient' => 'nullable|string|max:191', 'handover_evidence' => 'nullable|string|max:3000', 'confirm_disposal' => 'nullable|boolean'])->validate();
        $this->authorize($actor, $business, $data['action']);
        DB::transaction(function () use ($actor, $business, $id, $data) {
            Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $item = $this->visible($actor, $business)->lockForUpdate()->findOrFail($id);
            abort_if($item->version !== (int)$data['version'], 409, __('hms::lang.hk_conflict')); $before = $item->toArray();
            if ($data['action'] === 'store') {
                abort_unless(in_array($item->status, ['found','stored']) && !empty(trim($data['storage_location'] ?? '')), 422);
                $item->status = 'stored'; $item->storage_location = trim($data['storage_location']);
            } elseif ($data['action'] === 'return') {
                abort_unless($item->status === 'stored' && !empty(trim($data['recipient'] ?? '')) && !empty(trim($data['handover_evidence'] ?? '')), 422, __('hms::lang.hl_handover_required'));
                $item->status = 'returned'; $item->recipient = trim($data['recipient']); $item->handover_evidence = trim($data['handover_evidence']);
                $item->released_by = $actor->id; $item->released_at = now();
            } else {
                abort_unless($item->status === 'stored' && !empty($data['confirm_disposal']), 422, __('hms::lang.hl_confirm_disposal'));
                $item->status = 'disposed'; $item->released_by = $actor->id; $item->released_at = now();
            }
            $item->version++; $item->save(); $this->audit($item, $actor, $data['action'], $before, $data['reason']);
        });
    }
    private function audit($item, $actor, $action, $before, $reason): void
    {
        DB::table('hms_lost_item_histories')->insert(['business_id' => $item->business_id, 'item_id' => $item->id, 'actor_id' => $actor->id, 'action' => $action, 'before' => $before ? json_encode($before) : null, 'after' => json_encode($item->toArray()), 'reason' => $reason, 'created_at' => now()]);
    }
}
