<?php
namespace App\Services;

use App\{Business, BusinessLocation, OfflineOperation, Product, Transaction, Variation, VariationLocationDetails};
use App\Http\Controllers\{StockAdjustmentController, StockTransferController};
use App\Utils\{ModuleUtil, ProductUtil, TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfflineStockTransfers
{
    public static function permissions($actor): array
    {
        $enabled = in_array('stock_transfers', session('business.enabled_modules', []));
        return ['view' => $enabled && ($actor->can('purchase.view') || $actor->can('view_own_purchase') || $actor->can('purchase.create')),
            'create' => $enabled && $actor->can('purchase.create'), 'delete' => $enabled && $actor->can('purchase.delete')];
    }
    public static function modules($actor): array
    {
        if (!self::permissions($actor)['view']) return [];
        return ['stock-transfers' => ['path' => 'stock-transfers', 'controller' => StockTransferController::class, 'collection' => 'transfer-records', 'meta' => 'offline_meta', 'params' => [], 'transferData' => true],
            'stock-transfers/products' => ['path' => 'stock-transfers/products', 'controller' => null, 'collection' => 'transfer-products', 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'transferData' => true]];
    }
    public static function scope($actor)
    {
        $targets = Transaction::where('business_id', $actor->business_id)->where('type', 'purchase_transfer');
        if ($actor->permitted_locations() !== 'all') $targets->whereIn('location_id', $actor->permitted_locations());
        $query = Transaction::where('business_id', $actor->business_id)->where('type', 'sell_transfer')->whereIn('id', $targets->select('transfer_parent_id'));
        if (!$actor->can('purchase.view')) $query->where('created_by', $actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('location_id', $actor->permitted_locations());
        return $query;
    }
    public static function record(Transaction $source): array
    {
        $target = Transaction::where('business_id', $source->business_id)->where('type', 'purchase_transfer')->where('transfer_parent_id', $source->id)->firstOrFail();
        $lines = $source->sell_lines()->with(['product.unit', 'variations', 'sub_unit'])->orderBy('id')->get();
        $purchases = $target->purchase_lines()->orderBy('id')->get();
        return ['id' => $source->id, 'location_id' => $source->location_id, 'transfer_location_id' => $target->location_id,
            'location_from' => $source->location?->name, 'location_to' => $target->location?->name, 'transaction_date' => $source->transaction_date,
            'ref_no' => $source->ref_no, 'status' => $source->status, 'shipping_charges' => $source->shipping_charges, 'final_total' => $source->final_total, 'additional_notes' => $source->additional_notes,
            'lines' => $lines->map(fn ($line) => ['product_id' => $line->product_id, 'variation_id' => $line->variation_id, 'name' => $line->product?->name.' '.$line->variations?->name.' ('.$line->variations?->sub_sku.')',
                'quantity' => $line->quantity / ($line->sub_unit?->base_unit_multiplier ?: 1), 'unit' => $line->sub_unit?->short_name ?? $line->product?->unit?->short_name,
                'subtotal' => $line->quantity * $line->unit_price_inc_tax])->all(),
            'version' => hash('sha256', json_encode(Arr::sortRecursive([$source->getAttributes(), $target->getAttributes(), $lines->map->getAttributes()->all(), $purchases->map->getAttributes()->all(),
                \App\TransactionSellLinesPurchaseLines::whereIn('sell_line_id', $lines->pluck('id'))->orderBy('id')->get()->map->getAttributes()->all()]), JSON_THROW_ON_ERROR))];
    }
    public static function templates($actor): array
    {
        $location = new BusinessLocation(['name' => '__TRANSFER_LOCATION__']);
        $source = new Transaction(['ref_no' => '__TRANSFER_REF__', 'transaction_date' => now(), 'status' => 'pending', 'shipping_charges' => 1, 'final_total' => 0, 'additional_notes' => '__TRANSFER_NOTES__']);
        $source->id = 987654320; $source->setRelation('sell_lines', collect());
        return ['permissions' => self::permissions($actor), 'allowedLocations' => $actor->permitted_locations(), 'viewPrices' => $actor->can('view_purchase_price'),
            'detail' => app(OfflineWorkspace::class)->sanitize(view('stock_transfer.show', ['sell_transfer' => $source, 'location_details' => ['sell' => $location, 'purchase' => $location], 'lot_n_exp_enabled' => false,
                'statuses' => ['pending' => __('lang_v1.pending'), 'in_transit' => __('lang_v1.in_transit'), 'final' => __('restaurant.completed')], 'activities' => collect()])->render()),
            'statuses' => ['pending' => __('lang_v1.pending'), 'in_transit' => __('lang_v1.in_transit'), 'final' => __('restaurant.completed')]];
    }
    public static function batch(Request $request, string $path, int $start): array
    {
        $actor = $request->user(); $rows = [];
        if ($path === 'stock-transfers') {
            $query = self::scope($actor); $count = (clone $query)->count();
            foreach ($query->orderBy('id')->offset($start)->limit(15)->get() as $source) {
                $record = self::record($source);
                if ($actor->can('purchase.view')) $record['detail_html'] = OfflinePosData::read($request, StockTransferController::class, 'show', [$source->id]);
                $rows[] = ['offline_meta' => $record];
            }
        } else {
            $query = Variation::whereHas('product', fn ($q) => $q->where('business_id', $actor->business_id)->where('is_inactive', 0)->where('enable_stock', 1)->whereIn('type', ['single', 'variable']))->with(['product.product_locations', 'product.unit', 'variation_location_details']);
            $count = (clone $query)->count();
            foreach ($query->orderBy('id')->offset($start)->limit(15)->get() as $variation) {
                $product = $variation->product; $locations = $product->product_locations;
                if ($actor->permitted_locations() !== 'all') $locations = $locations->whereIn('id', $actor->permitted_locations());
                $record = ['id' => $variation->id, 'variation_id' => $variation->id, 'product_id' => $product->id, 'name' => $product->name, 'type' => $product->type, 'variation' => $variation->name,
                    'sub_sku' => $variation->sub_sku, 'unit' => $product->unit?->short_name, 'enable_stock' => 1, 'locations' => [], 'units' => app(ProductUtil::class)->getSubUnits($actor->business_id, $product->unit_id, false, $product->id)];
                foreach ($locations as $location) {
                    $stock = $variation->variation_location_details->firstWhere('location_id', $location->id);
                    if (!$stock || $stock->qty_available <= 0) {
                        $details = app(ProductUtil::class)->getDetailsFromVariation($variation->id, $actor->business_id, $location->id, false);
                        $details->qty_available = 0; $details->formatted_qty_available = app(ProductUtil::class)->num_f(0); $details->lot_numbers = [];
                        $record['locations'][$location->id] = ['stock' => 0, 'row' => view($path === 'stock-adjustments/products' ? 'stock_adjustment.partials.product_table_row' : 'stock_transfer.partials.product_table_row', ['product' => $details, 'row_index' => 987654321, 'sub_units' => $record['units']])->render()]; continue;
                    }
                    $nested = Request::create($request->root().'/stock-adjustments/get_product_row', 'POST', ['variation_id' => $variation->id, 'location_id' => $location->id, 'row_index' => 987654321, 'type' => $path === 'stock-adjustments/products' ? 'stock_adjustment' : 'stock_transfer']);
                    $nested->setLaravelSession($request->session()); $nested->setUserResolver($request->getUserResolver()); $nested->headers->set('X-Requested-With', 'XMLHttpRequest');
                    $record['locations'][$location->id] = ['stock' => (float) $stock->qty_available,
                        'row' => OfflinePos::invoke($nested, fn () => app(StockAdjustmentController::class)->getProductRow($nested)->render())];
                }
                $record['version'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)); $rows[] = ['offline_meta' => $record];
            }
        }
        return ['data' => $rows, 'recordsFiltered' => $count];
    }
    public function validateForm($actor, array $form): array
    {
        validator($form, ['location_id' => 'required|integer', 'transfer_location_id' => 'required|integer|different:location_id', 'transaction_date' => 'required|string|max:64',
            'status' => 'required|in:pending,in_transit,completed', 'ref_no' => 'nullable|string|max:191', 'additional_notes' => 'nullable|string|max:5000',
            'products' => 'required|array|min:1|max:200', 'products.*.product_id' => 'required|integer', 'products.*.variation_id' => 'required|integer', 'products.*.quantity' => 'required', 'products.*.unit_price' => 'required'])->validate();
        foreach (['location_id', 'transfer_location_id'] as $key) {
            abort_unless(BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($form[$key])->exists(), 422, 'Select an active business location.');
            abort_unless($actor->permitted_locations() === 'all' || in_array($form[$key], $actor->permitted_locations()), 403, 'Both transfer locations must be assigned to you.');
        }
        $util = app(ProductUtil::class); $needs = []; $lots = []; $total = 0;
        foreach ($form['products'] as &$line) {
            $variation = Variation::whereKey($line['variation_id'])->where('product_id', $line['product_id'])->whereHas('product', fn ($q) => $q->where('business_id', $actor->business_id)->where('is_inactive', 0)->where('enable_stock', 1)->ForLocation($form['location_id']))->with('product.unit')->firstOrFail();
            abort_if(!empty($line['transaction_sell_lines_id']), 422, 'Existing transfer lines cannot be reused.');
            foreach (['quantity', 'unit_price'] as $field) abort_unless(is_scalar($line[$field]), 422, 'Enter valid product amounts.');
            $quantity = $util->num_uf($line['quantity']); $price = $util->num_uf($line['unit_price']);
            abort_unless(is_finite((float) $quantity) && $quantity > 0 && $quantity <= 999999999 && is_finite((float) $price) && $price >= 0 && $price <= 999999999, 422, 'Enter valid positive quantities and non-negative prices.');
            $units = $util->getSubUnits($actor->business_id, $variation->product->unit_id, false, $line['product_id']);
            $unit = $units[$line['sub_unit_id'] ?? $variation->product->unit_id] ?? null; abort_unless($unit, 422, 'Select a valid product unit.');
            abort_if(empty($unit['allow_decimal']) && floor($quantity) != $quantity, 422, 'This unit needs a whole-number quantity.');
            $multiplier = (float) ($unit['multiplier'] ?? 1); $line['base_unit_multiplier'] = $multiplier; $line['product_unit_id'] = $variation->product->unit_id; $line['enable_stock'] = 1;
            $needs[$variation->id] = ($needs[$variation->id] ?? 0) + $quantity * $multiplier;
            if (!empty($line['lot_no_line_id'])) {
                $lot = \App\PurchaseLine::whereKey($line['lot_no_line_id'])->where('variation_id', $variation->id)->whereHas('transaction', fn ($q) => $q->where('business_id', $actor->business_id)->where('location_id', $form['location_id']))->lockForUpdate()->firstOrFail();
                $lots[$lot->id] = ($lots[$lot->id] ?? 0) + $quantity * $multiplier;
                abort_if($form['status'] === 'completed' && $lots[$lot->id] > $lot->quantity - $lot->quantity_sold - $lot->quantity_adjusted - $lot->quantity_returned - ($lot->mfg_quantity_used ?? 0) + 0.000001, 409, 'The selected lot no longer has enough stock.');
            }
            $total += $quantity * $price;
        } unset($line);
        ksort($needs);
        if ($form['status'] === 'completed') foreach ($needs as $variation => $quantity) {
            $stock = VariationLocationDetails::where('variation_id', $variation)->where('location_id', $form['location_id'])->lockForUpdate()->value('qty_available');
            abort_if($quantity > (float) $stock + 0.000001, 409, 'Current source stock is insufficient. The transfer remains saved on this device.');
        }
        abort_unless(is_scalar($form['shipping_charges'] ?? 0), 422);
        $shipping = $util->num_uf($form['shipping_charges'] ?? 0); abort_unless(is_finite((float) $shipping) && $shipping >= 0, 422, 'Enter valid shipping charges.');
        $form['shipping_charges'] = $form['shipping_charges'] ?? '0';
        $form['final_total'] = $total + $shipping;
        if (!empty($form['ref_no'])) abort_if(Transaction::where('business_id', $actor->business_id)->where('type', 'sell_transfer')->where('ref_no', $form['ref_no'])->exists(), 422, 'This transfer reference is already in use.');
        return Arr::only($form, ['location_id', 'transfer_location_id', 'transaction_date', 'status', 'ref_no', 'additional_notes', 'shipping_charges', 'final_total', 'products']);
    }
    public function synchronize($actor, array $input): array
    {
        $action = $input['type'] === 'transfer.create' ? 'create' : 'delete'; abort_unless(self::permissions($actor)[$action], 403);
        return DB::transaction(function () use ($actor, $input, $action) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $old = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($old) { abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, 'This operation already belongs to different data.'); return $old->result; }
            abort_unless(app(ModuleUtil::class)->isSubscribed($actor->business_id), 403);
            $source = null; $form = [];
            if ($action === 'create') $form = $this->validateForm($actor, $input['form']);
            else {
                $source = self::scope($actor)->lockForUpdate()->findOrFail($input['targetId']);
                $record = self::record($source); abort_unless(hash_equals($record['version'], $input['version']), 409, 'This transfer changed on the server. Review it before deleting.');
                $target = Transaction::where('business_id', $actor->business_id)->where('transfer_parent_id', $source->id)->where('type', 'purchase_transfer')->lockForUpdate()->firstOrFail();
                $reverse = [];
                foreach ($target->purchase_lines()->lockForUpdate()->get() as $line) {
                    abort_if($line->quantity_sold > 0 || $line->quantity_adjusted > 0 || $line->quantity_returned > 0 || ($line->mfg_quantity_used ?? 0) > 0, 409, 'Transferred stock has already been used.');
                    $reverse[$line->variation_id] = ($reverse[$line->variation_id] ?? 0) + (float) $line->quantity;
                }
                ksort($reverse);
                if ($source->status === 'final') foreach ($reverse as $variation => $quantity) abort_if((float) VariationLocationDetails::where('variation_id', $variation)->where('location_id', $target->location_id)->lockForUpdate()->value('qty_available') + 0.000001 < $quantity, 409, 'Destination stock is insufficient to reverse this transfer.');
                abort_unless(app(TransactionUtil::class)->canBeEdited($source->id, session('business.transaction_edit_days')), 409, 'The transfer deletion period has expired.');
            }
            $original = request(); $nested = Request::create($original->root().'/stock-transfers'.($source ? '/'.$source->id : ''), $source ? 'DELETE' : 'POST', $form);
            $nested->setLaravelSession($original->session()); $nested->setUserResolver(fn () => $actor); $nested->headers->set('X-Requested-With', 'XMLHttpRequest'); $nested->headers->set('Content-Type', 'application/x-www-form-urlencoded'); $nested->attributes->set('offline_transfer_sync', true);
            $stockScope = $record ?? null;
            $response = OfflinePos::invoke($nested, fn () => $source ? app(StockTransferController::class)->destroy($source->id) : app(StockTransferController::class)->store($nested));
            if ($source) { abort_unless(!empty($response['success']) && !Transaction::whereKey($source->id)->exists(), 422, $response['msg'] ?? 'The transfer was not deleted.'); $record = ['id' => $source->id, 'deleted' => true]; }
            else { $id = $nested->attributes->get('offline_transfer_id'); abort_unless($id, 422, 'The transfer was not accepted. Your saved form remains on this device.'); $record = self::record(self::scope($actor)->findOrFail($id)); }
            $stockScope = $stockScope ?? $record;
            $stock = VariationLocationDetails::whereIn('variation_id', array_column($stockScope['lines'], 'variation_id'))->whereIn('location_id', [$stockScope['location_id'], $stockScope['transfer_location_id']])->get(['variation_id', 'location_id', 'qty_available'])->toArray();
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record, 'stock' => $stock, 'confirmedAt' => (int) round(microtime(true) * 1000)];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]); return $result;
        }, 3);
    }
}
