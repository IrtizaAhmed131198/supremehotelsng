<?php
namespace App\Services;

use App\{Business, BusinessLocation, Contact, OfflineOperation, Product, Transaction, Variation};
use App\Http\Controllers\{PurchaseController, PurchaseOrderController, PurchaseRequisitionController};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Purchase creation uses the native engine only after an idempotent server acceptance. */
class OfflinePurchases
{
    const MODULES = [
        'purchases' => [PurchaseController::class, 'purchase', 'purchase.create'],
        'purchase-order' => [PurchaseOrderController::class, 'purchase_order', 'purchase_order.create'],
        'purchase-requisition' => [PurchaseRequisitionController::class, 'purchase_requisition', 'purchase_requisition.create'],
    ];

    public static function allowed($actor, string $path): bool
    {
        $module = self::MODULES[$path] ?? null;
        if (!$module) return false;
        $enabled = $path === 'purchases' ? in_array('purchases', session('business.enabled_modules', [])) : !empty(session('business.common_settings', [])['enable_'.$module[1]]);
        return $enabled && $actor->can($module[2]);
    }

    public static function modules($actor): array
    {
        $out = [];
        foreach (self::MODULES as $path => [$controller]) if (self::allowed($actor, $path)) {
            $out[$path] = ['path' => $path, 'controller' => $controller, 'collection' => 'purchase-records', 'meta' => 'offline_meta', 'params' => [], 'purchaseData' => true];
        }
        $kinds = [];
        if (isset($out['purchases']) || isset($out['purchase-order'])) $kinds = ['products', 'suppliers'];
        if (isset($out['purchase-requisition'])) $kinds[] = 'requisitions';
        foreach ($kinds as $kind) $out['purchase-data/'.$kind] = ['path' => 'purchase-data/'.$kind, 'controller' => null, 'collection' => 'purchase-'.$kind, 'meta' => 'offline_meta', 'params' => [], 'dataOnly' => true, 'purchaseData' => true];
        return $out;
    }

    public static function quickProductRows($actor): array
    {
        if (!$actor->can('product.create')) return [];
        $rows = []; $currency_details = app(\App\Utils\TransactionUtil::class)->purchaseCurrencyDetails($actor->business_id);
        $taxes = \App\TaxRate::where('business_id', $actor->business_id)->ExcludeForTaxGroup()->get();
        foreach (\App\Unit::where('business_id', $actor->business_id)->whereNull('base_unit_id')->get() as $unit) {
            $product = new Product(['id' => 987654322, 'name' => '__PURCHASE_NAME__', 'type' => 'single', 'enable_stock' => 1, 'unit_id' => $unit->id]);
            $product->id = 987654322;
            $product->setRelation('unit', $unit); $product->setRelation('second_unit', null);
            $variation = new Variation(['id' => 987654323, 'name' => 'DUMMY', 'sub_sku' => '__PURCHASE_SKU__', 'default_purchase_price' => 0, 'dpp_inc_tax' => 0, 'sell_price_inc_tax' => 0]);
            $variation->id = 987654323;
            $variation->setRelation('variation_location_details', collect());
            foreach (['entry' => false, 'order' => true] as $kind => $is_purchase_order) {
                $rows[$unit->id][$kind] = str_replace(['987654322', '987654323'], ['__PURCHASE_PRODUCT__', '__PURCHASE_VARIATION__'], view('purchase.partials.purchase_entry_row', [
                    'product' => $product, 'variations' => [$variation], 'row_count' => 987654321, 'variation_id' => 987654323, 'taxes' => $taxes,
                    'currency_details' => $currency_details, 'hide_tax' => session('business.enable_inline_tax') ? '' : 'hide', 'sub_units' => [], 'is_purchase_order' => $is_purchase_order, 'last_purchase_line' => null,
                ])->render());
            }
        }
        return $rows;
    }

    public static function paymentMethods($actor): array
    {
        $locations = BusinessLocation::where('business_id', $actor->business_id)->active();
        if ($actor->permitted_locations() !== 'all') $locations->whereIn('id', $actor->permitted_locations());
        $methods = [];
        foreach ($locations->get() as $location) $methods[$location->id] = array_keys(app(\App\Utils\ProductUtil::class)->payment_types($location, true, $actor->business_id));
        return $methods;
    }

    private function payments($actor, array $form, string $path): array
    {
        validator($form, ['payment' => 'sometimes|array|max:50', 'payment.*' => 'array', 'payment.*.amount' => 'required', 'payment.*.method' => 'required|string',
            'payment.*.account_id' => 'nullable|integer', 'payment.*.note' => 'nullable|string|max:5000', 'payment.*.paid_on' => 'nullable|string|max:64',
            'payment.*.denominations' => 'sometimes|array|max:100', 'payment.*.denominations.*' => 'integer|min:0'])->validate();
        $util = app(\App\Utils\ProductUtil::class); $payments = []; $advance = 0;
        $allowed = $path === 'purchases' ? $util->payment_types($form['location_id'], true) : [];
        foreach ($form['payment'] ?? [] as $payment) {
            foreach (['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name'] as $secret) abort_if(!empty($payment[$secret]), 422, 'Card credentials cannot be stored offline. Use the payment reference.');
            abort_if(!empty($payment['payment_id']) || !empty($payment['is_return']), 422, 'Only new purchase payments can be synchronized.');
            abort_unless(is_scalar($payment['amount']), 422, 'Enter a valid payment amount.');
            $amount = $util->num_uf($payment['amount']);
            abort_unless(is_finite((float) $amount) && $amount >= 0 && $amount <= 999999999, 422, 'Enter a valid payment amount.');
            if ($amount == 0) continue;
            abort_unless($path === 'purchases', 422, 'Payments belong to purchase entries, not orders or requisitions.');
            abort_unless(array_key_exists($payment['method'], $allowed), 422, 'Select an available payment method.');
            if (!empty($payment['account_id'])) abort_unless(\App\Account::where('business_id', $actor->business_id)->where('is_closed', 0)->whereKey($payment['account_id'])->exists(), 422, 'Select an open payment account from this business.');
            if ($payment['method'] === 'advance') $advance += $amount;
            foreach ($payment['denominations'] ?? [] as $denomination => $count) abort_unless(is_numeric($denomination) && $denomination > 0, 422, 'Invalid cash denomination.');
            $payments[] = Arr::only($payment, array_merge(['amount', 'method', 'account_id', 'paid_on', 'note', 'card_transaction_number', 'card_type', 'cheque_number', 'bank_account_number', 'denominations'], array_map(fn ($i) => 'transaction_no_'.$i, range(1, 7))));
        }
        if ($advance > 0) {
            $supplier = Contact::where('business_id', $actor->business_id)->whereKey($form['contact_id'])->lockForUpdate()->firstOrFail();
            abort_unless($advance <= (float) $supplier->balance, 422, 'The supplier advance balance is insufficient. Your purchase remains saved.');
        }
        return $payments;
    }

    public static function batch(Request $request, string $path, int $start): array
    {
        $actor = $request->user(); $rows = [];
        if (isset(self::MODULES[$path])) {
            if ($path !== 'purchases' && !$actor->can(self::MODULES[$path][1].'.view_all') && !$actor->can(self::MODULES[$path][1].'.view_own')) return ['data' => [], 'recordsFiltered' => 0];
            $raw = app(OfflineWorkspace::class)->read($request, ['path' => $path, 'controller' => self::MODULES[$path][0], 'params' => []], 'index', [], ['draw' => 1, 'start' => $start, 'length' => 50], true);
            foreach ($raw['data'] as $index => $row) {
                // Preserve native columns, but remote mutation actions require connectivity.
                $record = ['id' => $path.':'.($row['id'] ?? ($start + $index)), 'module' => $path, 'row' => $row];
                if (!empty($row['id'])) $record['filters'] = Transaction::where('business_id', $actor->business_id)->where('type', self::MODULES[$path][1])->whereKey($row['id'])->first()?->only(['location_id', 'contact_id', 'status', 'payment_status', 'transaction_date']);
                $record['version'] = hash('sha256', json_encode($record)); $rows[] = ['offline_meta' => $record];
            }
            return ['data' => $rows, 'recordsFiltered' => $raw['recordsFiltered']];
        }
        if ($path === 'purchase-data/suppliers') {
            $query = Contact::where('business_id', $actor->business_id)->whereIn('type', ['supplier', 'both'])->where('contact_status', 'active');
            $count = (clone $query)->count();
            foreach ($query->orderBy('id')->offset($start)->limit(100)->get() as $contact) {
                $record = $contact->only(['id', 'name', 'supplier_business_name', 'contact_id', 'mobile', 'pay_term_number', 'pay_term_type', 'address_line_1', 'address_line_2', 'city', 'state', 'country', 'zip_code']);
                $record['text'] = $contact->name; $record['business_name'] = $contact->supplier_business_name; $record['balance'] = 0;
                $record['version'] = hash('sha256', json_encode($record)); $rows[] = ['offline_meta' => $record];
            }
        } elseif ($path === 'purchase-data/requisitions') {
            $locations = BusinessLocation::where('business_id', $actor->business_id);
            if ($actor->permitted_locations() !== 'all') $locations->whereIn('id', $actor->permitted_locations());
            $count = (clone $locations)->count();
            foreach ($locations->orderBy('id')->offset($start)->limit(1)->pluck('id') as $location) {
                $html = OfflinePosData::read($request, PurchaseRequisitionController::class, 'getRequisitionProducts', [], ['location_id' => $location]);
                $record = ['id' => $location, 'html' => $html]; $record['version'] = hash('sha256', json_encode($record)); $rows[] = ['offline_meta' => $record];
            }
        } else {
            $query = Variation::whereHas('product', function ($q) use ($actor) { $q->where('business_id', $actor->business_id)->where('is_inactive', 0)->where('enable_stock', 1); })->with('product');
            $count = (clone $query)->count();
            foreach ($query->orderBy('id')->offset($start)->limit(10)->get() as $variation) {
                $product = $variation->product;
                $locations = $product->product_locations();
                if ($actor->permitted_locations() !== 'all') $locations->whereIn('business_locations.id', $actor->permitted_locations());
                $record = ['id' => $variation->id, 'product_id' => $product->id, 'variation_id' => $variation->id, 'name' => $product->name, 'type' => $product->type, 'variation' => $variation->name, 'sub_sku' => $variation->sub_sku, 'locations' => []];
                foreach ($locations->pluck('business_locations.id') as $location) {
                    foreach (['entry', 'order'] as $kind) {
                        $params = ['product_id' => $product->id, 'variation_id' => (string) $variation->id, 'location_id' => $location, 'row_count' => 987654321];
                        if ($kind === 'order') $params['is_purchase_order'] = true;
                        $nested = Request::create($request->root().'/purchases/get_purchase_entry_row', 'POST', $params);
                        $nested->setLaravelSession($request->session()); $nested->setUserResolver($request->getUserResolver()); $nested->headers->set('X-Requested-With', 'XMLHttpRequest');
                        $record['locations'][$location][$kind] = OfflinePos::invoke($nested, fn () => app(PurchaseController::class)->getPurchaseEntryRow($nested)->render());
                    }
                }
                $record['version'] = hash('sha256', json_encode($record)); $rows[] = ['offline_meta' => $record];
            }
        }
        return ['data' => $rows, 'recordsFiltered' => $count];
    }

    public function synchronize($actor, array $input): array
    {
        $path = $input['module']; abort_unless(self::allowed($actor, $path), 403);
        return DB::transaction(function () use ($actor, $input, $path) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $old = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($old) { abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, 'Operation data changed.'); return $old->result; }
            abort_unless(app(\App\Utils\ModuleUtil::class)->isSubscribed($actor->business_id), 403);
            $form = $input['form'];
            validator($form, ['location_id' => 'required|integer', 'purchases' => 'required|array|min:1|max:200', 'purchases.*.product_id' => 'required|integer', 'purchases.*.variation_id' => 'required|integer'])->validate();
            abort_unless(BusinessLocation::where('business_id', $actor->business_id)->whereKey($form['location_id'])->exists(), 422);
            abort_unless($actor->permitted_locations() === 'all' || in_array($form['location_id'], $actor->permitted_locations()), 403);
            $util = app(\App\Utils\ProductUtil::class);
            $currency = app(\App\Utils\TransactionUtil::class)->purchaseCurrencyDetails($actor->business_id);
            foreach ($form['purchases'] as &$line) {
                abort_unless(Variation::whereKey($line['variation_id'])->where('product_id', $line['product_id'])->whereHas('product', fn ($q) => $q->where('business_id', $actor->business_id)->where('is_inactive', 0)->ForLocation($form['location_id']))->exists(), 422, 'A product is unavailable at this location.');
                foreach (['purchase_line_id', 'purchase_order_line_id', 'purchase_requisition_line_id'] as $field) abort_if(!empty($line[$field]), 422, 'Linked lines require an online save.');
                $quantity = $util->num_uf($line['quantity'] ?? 0, $currency);
                abort_unless(is_finite($quantity) && $quantity >= 0 && $quantity <= 999999999, 422, 'Invalid quantity.');
                if ($path !== 'purchase-requisition') abort_unless($quantity > 0, 422, 'Enter a positive quantity.');
                foreach (['purchase_price', 'purchase_price_inc_tax', 'item_tax', 'pp_without_discount', 'discount_percent'] as $field) if (isset($line[$field])) abort_unless(is_finite($util->num_uf($line[$field], $currency)) && $util->num_uf($line[$field], $currency) >= 0, 422, 'Invalid purchase amount.');
                if (!empty($line['sub_unit_id'])) abort_unless(array_key_exists($line['sub_unit_id'], $util->getSubUnits($actor->business_id, Product::findOrFail($line['product_id'])->unit_id, false, $line['product_id'])), 422);
                if (!empty($line['purchase_line_tax_id'])) abort_unless(\App\TaxRate::where('business_id', $actor->business_id)->whereKey($line['purchase_line_tax_id'])->exists(), 422);
            }
            unset($line);
            abort_unless(collect($form['purchases'])->contains(fn ($line) => $util->num_uf($line['quantity'] ?? 0, $currency) > 0), 422, 'Enter a positive quantity.');
            foreach (['purchase_order_ids', 'purchase_requisition_ids', 'document', 'shipping_documents'] as $field) abort_if(!empty($form[$field]), 422, 'Linked documents and attachments require an online save.');
            if ($path !== 'purchase-requisition') {
                if (!empty($form['ref_no'])) abort_if(Transaction::where('business_id', $actor->business_id)->where('type', self::MODULES[$path][1])->where('ref_no', $form['ref_no'])->exists(), 422, 'This reference number is already in use.');
                abort_unless(Contact::where('business_id', $actor->business_id)->whereIn('type', ['supplier', 'both'])->where('contact_status', 'active')->whereKey($form['contact_id'] ?? null)->exists(), 422, 'Select an available supplier.');
                validator($form, ['status' => $path === 'purchases' ? 'required|in:received,pending,ordered' : 'nullable', 'exchange_rate' => 'required|numeric|min:0.000001', 'transaction_date' => 'required|string', 'final_total' => 'required', 'total_before_tax' => 'required'])->validate();
                foreach (['final_total', 'total_before_tax', 'tax_amount', 'shipping_charges', 'discount_amount'] as $field) abort_unless(is_finite($util->num_uf($form[$field] ?? 0, $currency)) && $util->num_uf($form[$field] ?? 0, $currency) >= 0, 422, 'Invalid total.');
                if (!empty($form['tax_id'])) abort_unless(\App\TaxRate::where('business_id', $actor->business_id)->whereKey($form['tax_id'])->exists(), 422);
            }
            $form['payment'] = $this->payments($actor, $form, $path);
            $original = request(); $nested = Request::create($original->root().'/'.$path, 'POST', $form, $original->cookies->all(), [], $original->server->all());
            $nested->setLaravelSession($original->session()); $nested->setUserResolver(fn () => $actor); $nested->attributes->set('offline_purchase_sync', true);
            $nested->headers->set('Content-Type', 'application/x-www-form-urlencoded');
            OfflinePos::invoke($nested, fn () => app(self::MODULES[$path][0])->store($nested));
            $id = $nested->attributes->get('offline_purchase_id'); abort_unless($id, 422, 'Purchase was not accepted. Review the saved entry.');
            $record = Transaction::where('business_id', $actor->business_id)->where('type', self::MODULES[$path][1])->findOrFail($id);
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => ['id' => $record->id, 'ref_no' => $record->ref_no, 'status' => $record->status, 'payment_status' => $record->payment_status]];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]);
            return $result;
        }, 3);
    }
}
