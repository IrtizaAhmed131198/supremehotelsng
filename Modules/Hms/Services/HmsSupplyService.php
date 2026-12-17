<?php
namespace Modules\Hms\Services;

use App\{Business, BusinessLocation, User, Variation, VariationLocationDetails};
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\{HmsSupplyItem, HmsSupplyBalance};

class HmsSupplyService
{
    public const ACTIONS = ['register', 'issue', 'return', 'laundry', 'clean', 'damage', 'missing', 'dispose', 'consume', 'release'];
    public function __construct(private HousekeepingService $rooms) {}
    public function authorize($actor, $business, $action = 'view') { $this->rooms->authorize($actor, $business, 'hms.supplies_'.$action); }
    public function items($business) { return HmsSupplyItem::where('business_id', $business); }
    public function nativeQuantity($item): float { return (float)VariationLocationDetails::where('variation_id', $item->variation_id)->where('location_id', $item->location_id)->value('qty_available'); }

    public function setup($actor, $business, array $input)
    {
        $this->authorize($actor, $business, 'manage');
        $data = Validator::make($input, ['location_id' => 'required|integer', 'variation_id' => 'required|integer', 'mode' => ['required', Rule::in(['reusable', 'consumable'])], 'minimum_qty' => 'required|numeric|min:0|max:999999999'])->validate();
        return DB::transaction(function () use ($actor, $business, $data) {
            Business::whereKey($business)->lockForUpdate()->firstOrFail();
            BusinessLocation::where('business_id', $business)->active()->findOrFail($data['location_id']);
            $variation = Variation::whereHas('product', fn ($q) => $q->where('business_id', $business)->where('enable_stock', 1)->where('is_inactive', 0)->ForLocation($data['location_id']))->with('product.unit')->findOrFail($data['variation_id']);
            abort_if($this->items($business)->where('location_id', $data['location_id'])->where('variation_id', $data['variation_id'])->exists(), 422, __('hms::lang.hs_duplicate'));
            return HmsSupplyItem::create($data + ['business_id' => $business, 'unit_id' => $variation->product->unit_id, 'created_by' => $actor->id, 'version' => 1]);
        });
    }

    public function move($actor, $business, int $id, array $input)
    {
        $data = Validator::make($input, ['operation_key' => 'required|uuid', 'version' => 'required|integer|min:1', 'action' => ['required', Rule::in(self::ACTIONS)],
            'quantity' => 'required|numeric|gt:0|max:999999999', 'custodian_id' => 'nullable|integer', 'from_state' => ['nullable', Rule::in(['clean','in_use','laundry','damaged','custody','store'])],
            'lot_id' => 'nullable|integer', 'room_id' => 'nullable|integer', 'task_id' => 'nullable|integer', 'reason' => ['required','string','max:3000','regex:/\S/u']])->validate();
        $action = $data['action'];
        $permission = in_array($action, ['dispose','missing']) ? 'dispose' : (in_array($action, ['register','release']) ? 'manage' : 'move');
        $this->authorize($actor, $business, $permission);
        $fingerprint = hash('sha256', json_encode([$actor->id, $id, $data]));
        return DB::transaction(function () use ($actor, $business, $id, $data, $action, $fingerprint) {
            Business::whereKey($business)->lockForUpdate()->firstOrFail();
            $old = DB::table('hms_supply_movements')->where('business_id', $business)->where('operation_key', $data['operation_key'])->first();
            if ($old) { abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, __('hms::lang.hk_conflict')); return $old->id; }
            $item = $this->items($business)->with('variation.product.unit')->lockForUpdate()->findOrFail($id);
            abort_if($item->version !== (int)$data['version'], 409, __('hms::lang.hk_conflict'));
            $variation = Variation::whereHas('product', fn ($q) => $q->where('business_id', $business)->where('enable_stock', 1)->where('is_inactive', 0)->ForLocation($item->location_id))->with('product.unit')->findOrFail($item->variation_id);
            BusinessLocation::where('business_id', $business)->active()->findOrFail($item->location_id);
            $qty = (float)$data['quantity'];
            abort_if(round($qty, 4) != $qty || (!$variation->product->unit->allow_decimal && floor($qty) != $qty) || (int)$item->unit_id !== (int)$variation->product->unit_id, 422, __('hms::lang.hs_base_unit'));
            if (!empty($data['room_id'])) $this->rooms->rooms($business)->findOrFail($data['room_id']);
            if (!empty($data['task_id'])) {
                $task = app(HousekeepingTaskService::class)->visible($actor, $business)->findOrFail($data['task_id']);
                abort_unless(!empty($data['room_id']) && (int)$task->hms_room_id === (int)$data['room_id'], 422);
            }
            VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $item->location_id)->lockForUpdate()->firstOrFail();
            $native = $this->nativeQuantity($item);
            $total = (float)HmsSupplyBalance::where('item_id', $id)->sum('quantity');
            $custodian = (int)($data['custodian_id'] ?? 0); $from = null; $to = null; $nativeId = null;
            if ($custodian) User::where('business_id', $business)->where('status', 'active')->where('user_type', 'user')->findOrFail($custodian);
            if ($item->mode === 'reusable') {
                $pairs = ['register' => [null,'clean'], 'release' => ['clean',null], 'issue' => ['clean','in_use'], 'return' => ['in_use','laundry'], 'laundry' => ['in_use','laundry'], 'clean' => ['laundry','clean'], 'damage' => [$data['from_state'] ?? null,'damaged'], 'missing' => [$data['from_state'] ?? null,null], 'dispose' => ['damaged',null]];
                abort_unless(isset($pairs[$action]), 422);
                [$from, $to] = $pairs[$action];
                if (in_array($action, ['damage','missing'])) abort_unless(in_array($from, ['clean','in_use','laundry','damaged']) && !($action === 'damage' && $from === 'damaged'), 422);
                if ($action === 'register') abort_if($total + $qty > $native + 0.00001, 409, __('hms::lang.hs_insufficient'));
                if ($action === 'issue') abort_if($total > $native + 0.00001, 409, __('hms::lang.hs_reconcile'));
            } else {
                abort_unless(in_array($action, ['issue','return','consume','dispose','missing']), 422);
                if ($action === 'issue') { $from = 'store'; $to = 'custody'; }
                if ($action === 'return') { $from = 'custody'; $to = 'store'; }
                if (in_array($action, ['consume','dispose','missing'])) { $from = $data['from_state'] ?? 'store'; abort_unless(in_array($from, ['store','custody']), 422); }
                if ($from === 'store') abort_if($qty > $native - $total + 0.00001, 409, __('hms::lang.hs_insufficient'));
            }
            if (in_array($from, ['in_use','custody']) || in_array($to, ['in_use','custody'])) abort_unless($custodian > 0, 422, __('hms::lang.hs_custodian_required'));
            foreach ([[$from, -$qty], [$to, $qty]] as [$state, $delta]) {
                if (!$state || $state === 'store') continue;
                $holder = in_array($state, ['in_use','custody']) ? $custodian : 0;
                $balance = HmsSupplyBalance::firstOrNew(['item_id' => $id, 'state' => $state, 'custodian_id' => $holder]);
                $next = round((float)$balance->quantity + $delta, 4);
                abort_if($next < 0, 409, __('hms::lang.hs_insufficient'));
                $balance->quantity = $next; $balance->save();
            }
            if (in_array($action, ['consume','dispose','missing'])) {
                $nativeId = app(HmsSupplyPosting::class)->post($actor, $item, $qty, $data['lot_id'] ?? null, 'HMS-'.(string)\Illuminate\Support\Str::uuid(), $data['reason']);
            }
            $item->version++; $item->save();
            return DB::table('hms_supply_movements')->insertGetId(['business_id' => $business, 'item_id' => $id, 'operation_key' => $data['operation_key'], 'fingerprint' => $fingerprint, 'action' => $action, 'quantity' => $qty, 'from_state' => $from, 'to_state' => $to, 'custodian_id' => $custodian, 'room_id' => $data['room_id'] ?? null, 'task_id' => $data['task_id'] ?? null, 'native_transaction_id' => $nativeId, 'actor_id' => $actor->id, 'reason' => $data['reason'], 'snapshot' => json_encode(['version' => $item->version, 'unit_id' => $item->unit_id, 'native_before' => $native, 'balances' => HmsSupplyBalance::where('item_id', $id)->get()->toArray()]), 'created_at' => now()]);
        });
    }
}
