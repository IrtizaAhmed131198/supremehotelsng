<?php
namespace App\Services;

use App\{Business, BusinessLocation, InventoryRequest, InventoryRequestLine, OfflineOperation, Product, Variation, VariationLocationDetails};
use App\Utils\ModuleUtil;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\{Rule, ValidationException};

class OfflineInventoryRequests
{
    public function __construct(private ModuleUtil $modules) {}

    public static function productsBatch($actor, int $start): array
    {
        $locations = BusinessLocation::where('business_id', $actor->business_id)->active(); $permitted = $actor->permitted_locations();
        if ($permitted !== 'all') $locations->whereIn('id', $permitted); $locations = $locations->pluck('id')->all();
        $query = Variation::whereHas('product', function ($q) use ($actor, $locations) {
            $q->where('business_id', $actor->business_id)->where('is_inactive', 0)->whereIn('type', ['single', 'variable']);
            $q->whereHas('product_locations', fn ($p) => $p->whereIn('business_locations.id', $locations));
        });
        $total = (clone $query)->count();
        $canReview = $actor->can('inventory_request.approve');
        $rows = $query->with(['product.product_locations', 'variation_location_details'])->orderBy('id')->offset($start)->limit(100)->get()->map(function ($variation) use ($locations, $canReview) {
            $product = $variation->product;
            $record = ['id' => $variation->id, 'variation_id' => $variation->id, 'product_id' => $product->id, 'name' => $product->name.($product->type === 'variable' ? ' - '.$variation->name : ''),
                'sku' => $variation->sub_sku, 'category_id' => $product->category_id, 'locations' => $product->product_locations->whereIn('id', $locations)->pluck('id')->values()->all(),
                'stock' => $canReview ? $variation->variation_location_details->whereIn('location_id', $locations)->pluck('qty_available', 'location_id')->all() : []];
            $record['version'] = hash('sha256', json_encode(Arr::sortRecursive($record), JSON_THROW_ON_ERROR)); return ['offline_meta' => $record];
        })->all();
        return ['recordsFiltered' => $total, 'data' => $rows];
    }

    public static function scope($query, $actor)
    {
        $query->where('inventory_requests.business_id', $actor->business_id);
        $query->whereHas('sourceLocation', fn ($q) => $q->where('business_id', $actor->business_id))->whereHas('destinationLocation', fn ($q) => $q->where('business_id', $actor->business_id));
        $query->whereDoesntHave('lines.product', fn ($q) => $q->where('business_id', '!=', $actor->business_id));
        $locations = $actor->permitted_locations();
        if ($locations !== 'all') $query->where(fn ($q) => $q->whereIn('inventory_requests.source_location_id', $locations)->orWhereIn('inventory_requests.destination_location_id', $locations));
        return $query;
    }
    public static function record(InventoryRequest $request): array
    {
        $request->loadMissing(['lines.product', 'lines.variation', 'sourceLocation', 'destinationLocation', 'requestedBy']);
        $lines = $request->lines->sortBy('id')->values();
        $actor = auth()->user(); $locations = $actor?->permitted_locations();
        $canReview = $actor?->can('inventory_request.approve') && ($locations === 'all' || in_array($request->source_location_id, $locations ?? []));
        $stock = $canReview ? VariationLocationDetails::where('location_id', $request->source_location_id)->whereIn('variation_id', $lines->pluck('variation_id'))->pluck('qty_available', 'variation_id') : collect();
        return $request->getAttributes() + ['source_name' => $request->sourceLocation?->name, 'destination_name' => $request->destinationLocation?->name,
            'requester_name' => $request->requestedBy?->user_full_name,
            'lines' => $lines->map(fn ($line) => $line->getAttributes() + ['name' => ($line->product?->name ?? '').($line->product?->type === 'variable' ? ' - '.$line->variation?->name : ''),
                'category_id' => $line->product?->category_id, 'available_qty' => $canReview ? (float) ($stock[$line->variation_id] ?? 0) : null])->all(),
            'version' => hash('sha256', json_encode(Arr::sortRecursive(['request' => $request->getAttributes(), 'lines' => $lines->map->getAttributes()->all()]), JSON_THROW_ON_ERROR))];
    }
    public function location($actor, int $id, bool $access = true): void
    {
        abort_unless(BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($id)->exists(), 403, 'This location is not available.');
        $allowed = $actor->permitted_locations(); abort_if($access && $allowed !== 'all' && !in_array($id, $allowed), 403, 'This location is not assigned to you.');
    }
    public function authorize($actor, string $action, ?InventoryRequest $record = null): void
    {
        $permission = in_array($action, ['update', 'delete']) ? 'create' : $action;
        abort_unless($actor->can('inventory_request.'.$permission) || (in_array($action, ['update', 'delete']) && $actor->can('inventory_request.'.$action)), 403, 'Your inventory request permission has changed.');
        if (!$record) return;
        abort_unless((int) $record->business_id === (int) $actor->business_id, 403);
        $this->location($actor, $record->source_location_id, $action === 'approve');
        $this->location($actor, $record->destination_location_id, in_array($action, ['accept', 'update', 'delete']));
        if (in_array($action, ['update', 'delete'])) abort_unless((int) $record->requested_by === (int) $actor->id || $actor->can('inventory_request.'.$action), 403);
        if ($action === 'view') abort_unless(self::scope(InventoryRequest::query(), $actor)->whereKey($record->id)->exists(), 403);
    }
    public function validateDraft($actor, array $form): array
    {
        $data = Validator::make($form, ['source_location_id' => 'required|integer|min:1', 'destination_location_id' => 'required|integer|min:1|different:source_location_id',
            'notes' => 'nullable|string|max:5000', 'products' => 'required|array|min:1|max:200', 'products.*' => 'array:product_id,variation_id,quantity',
            'products.*.product_id' => 'required|integer|min:1', 'products.*.variation_id' => 'required|integer|min:1|distinct', 'products.*.quantity' => 'required|numeric|min:0.0001|max:999999999'])->validate();
        $this->location($actor, $data['source_location_id']); $this->location($actor, $data['destination_location_id']);
        foreach ($data['products'] as $line) {
            $product = Product::where('business_id', $actor->business_id)->whereKey($line['product_id'])->whereIn('type', ['single', 'variable'])->where('is_inactive', 0)->first();
            abort_unless($product && $product->product_locations()->where('business_locations.id', $data['source_location_id'])->exists() && Variation::where('product_id', $product->id)->whereKey($line['variation_id'])->exists(), 422, 'Select an available product variation for the source location.');
        }
        return $data;
    }
    public function synchronize($actor, array $input): array
    {
        $action = explode('.', $input['type'])[1]; $this->authorize($actor, $action);
        abort_if($this->modules->notAllowedInDemo(), 403);
        return DB::transaction(function () use ($actor, $input, $action) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409, 'This operation ID already belongs to different data.'); return $previous->result; }
            abort_unless($this->modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $record = null;
            if ($action !== 'create') {
                $record = InventoryRequest::where('business_id', $actor->business_id)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
                $record->setRelation('lines', $record->lines()->orderBy('id')->lockForUpdate()->get()); $this->authorize($actor, $action, $record);
                abort_unless(hash_equals(self::record($record)['version'], $input['version']), 409, 'This inventory request changed on the server. Your local entry remains saved.');
                if (in_array($action, ['update', 'delete'])) abort_if($record->lines->contains(fn ($line) => (float) $line->quantity_received > 0) ||
                    DB::table('transactions')->where('business_id', $actor->business_id)->where('ref_no', 'REQ-TR-'.$record->id)->exists(), 409, 'This request already has a stock transfer and cannot be changed or deleted.');
            }
            $form = $input['form'] ?? [];
            if (in_array($action, ['create', 'update'])) {
                if ($record) abort_unless($record->status === 'Pending Approval', 409, 'Only pending requests can be edited.');
                $data = $this->validateDraft($actor, $form);
                $attributes = Arr::only($data, ['source_location_id', 'destination_location_id', 'notes']);
                if ($record) { $record->update($attributes); $record->lines()->delete(); }
                else $record = InventoryRequest::create($attributes + ['business_id' => $actor->business_id, 'requested_by' => $actor->id, 'status' => 'Pending Approval', 'request_number' => 'REQ-'.strtoupper(str_replace('-', '', $input['operationId']))]);
                foreach ($data['products'] as $line) $record->lines()->create(['product_id' => $line['product_id'], 'variation_id' => $line['variation_id'], 'quantity_requested' => $line['quantity']]);
                if ($action === 'create') app(\App\Http\Controllers\InventoryRequestController::class)->notifyInventoryRequestUsers($record, 'created');
            } elseif ($action === 'delete') {
                abort_unless($record->status === 'Pending Approval', 409, 'Approved or transferred inventory requests cannot be deleted.');
                $result = ['id' => $record->id, 'request_number' => $record->request_number, 'deleted' => true]; $record->lines()->delete(); $record->delete();
            } elseif ($action === 'approve') {
                abort_unless($record->status === 'Pending Approval', 409, 'This request has already been reviewed.');
                $data = Validator::make($form, ['status' => ['required', Rule::in(['Approved', 'Partially Approved', 'Rejected'])], 'rejection_reason' => 'required_if:status,Rejected|nullable|string|max:2000',
                    'approved_lines' => 'required_unless:status,Rejected|array|max:200', 'approved_lines.*' => 'numeric|min:0|max:999999999'])->validate();
                $partial = false; $positive = false;
                if ($data['status'] !== 'Rejected') {
                    $expected = array_map('strval', $record->lines->pluck('variation_id')->all()); sort($expected, SORT_STRING);
                    $submitted = array_map('strval', array_keys($data['approved_lines'])); sort($submitted, SORT_STRING);
                    if ($expected !== $submitted) throw ValidationException::withMessages(['approved_lines' => 'Review every line of this request. Unrelated lines cannot be approved.']);
                    foreach ($record->lines->sortBy('variation_id') as $line) {
                        $quantity = (float) $data['approved_lines'][$line->variation_id];
                        $stock = VariationLocationDetails::where('variation_id', $line->variation_id)->where('location_id', $record->source_location_id)->lockForUpdate()->value('qty_available') ?? 0;
                        if ($quantity > (float) $line->quantity_requested || $quantity > max(0, (float) $stock)) throw ValidationException::withMessages(['approved_lines' => 'Approved quantities cannot exceed requested quantities or current source stock.']);
                        $line->update(['quantity_approved' => $quantity]); $partial = $partial || $quantity < (float) $line->quantity_requested; $positive = $positive || $quantity > 0;
                    }
                    if (!$positive) throw ValidationException::withMessages(['approved_lines' => 'Approve a positive quantity or reject the request.']);
                }
                $status = $data['status'] === 'Rejected' ? 'Rejected' : ($partial ? 'Partially Approved' : 'Approved');
                $record->update(['status' => $status, 'approved_by' => $actor->id, 'rejection_reason' => $status === 'Rejected' ? $data['rejection_reason'] : null]);
                app(\App\Http\Controllers\InventoryRequestController::class)->notifyInventoryRequestUsers($record, strtolower(str_replace(' ', '_', $status)));
            } elseif ($action === 'accept') {
                $request = \Illuminate\Http\Request::create('/inventory-requests/'.$record->id.'/accept', 'POST'); $request->setLaravelSession(request()->session()); $request->attributes->set('offline_inventory_sync', true);
                $output = app(\App\Http\Controllers\InventoryRequestController::class)->accept($request, $record->id);
                if (empty($output['success'])) throw ValidationException::withMessages(['request' => $output['msg'] ?? 'Stock transfer failed.']);
            }
            $result ??= self::record($record->fresh());
            $output = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $result];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $output]); return $output;
        }, 3);
    }
}
