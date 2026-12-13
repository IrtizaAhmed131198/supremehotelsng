<?php
namespace App\Services;

use App\{Business, BusinessLocation, CashRegister, Contact, OfflineOperation, Product, Transaction, Variation, VariationLocationDetails};
use App\Http\Controllers\SellPosController;
use App\Utils\{ModuleUtil, ProductUtil, TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Facade, URL, Validator};
use Illuminate\Validation\ValidationException;

/** Offline POS writes use the existing sale engine inside the operation-ledger transaction. */
class OfflinePos
{
    public function __construct(private ModuleUtil $modules, private ProductUtil $products, private TransactionUtil $transactions) {}

    public static function scope($query, $actor)
    {
        $query->where('transactions.business_id', $actor->business_id)->where('transactions.type', 'sell')->where('transactions.is_direct_sale', 0)->whereNull('transactions.sub_type');
        if (!$actor->can('sell.view')) $query->where('transactions.created_by', $actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('transactions.location_id', $actor->permitted_locations());
        return $query;
    }
    public static function record(Transaction $sale): array
    {
        $sale->loadMissing(['sell_lines', 'payment_lines', 'contact', 'location']);
        $raw = ['transaction' => $sale->getAttributes(), 'lines' => $sale->sell_lines->sortBy('id')->values()->map->getAttributes()->all(),
            'payments' => $sale->payment_lines->sortBy('id')->values()->map->getAttributes()->all()];
        // Payment credentials are never downloaded, even if legacy online records contain them.
        $lines = $sale->sell_lines->map(fn ($line) => $line->only(['id', 'product_id', 'variation_id', 'quantity', 'unit_price', 'unit_price_inc_tax', 'sub_unit_id', 'quantity_returned']) + ['base_unit_multiplier' => (float) ($line->sub_unit?->base_unit_multiplier ?: 1)])->all();
        return $sale->only(['id', 'business_id', 'location_id', 'contact_id', 'invoice_no', 'status', 'sub_status', 'is_suspend', 'created_by', 'commission_agent', 'transaction_date', 'final_total', 'payment_status', 'shipping_status', 'res_waiter_id', 'additional_notes', 'staff_note', 'shipping_details', 'delivered_to', 'delivery_person', 'shipping_custom_field_1', 'shipping_custom_field_2', 'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5', 'invoice_token', 'is_quotation', 'created_at', 'updated_at']) +
            ['shipping_address' => $sale->getRawOriginal('shipping_address'), 'lines' => $lines, 'contact_name' => $sale->contact?->name, 'mobile' => $sale->contact?->mobile, 'location_name' => $sale->location?->name,
                'customer' => $sale->contact?->only(['id', 'business_id', 'name', 'mobile', 'type', 'contact_status', 'customer_group_id', 'balance', 'shipping_address', 'pay_term_number', 'pay_term_type']),
                'payments' => $sale->payment_lines->map(fn ($payment) => $payment->only(['id', 'method', 'amount', 'is_return', 'account_id']))->all(),
                'total_paid' => $sale->payment_lines->sum(fn ($p) => $p->is_return ? -(float) $p->amount : (float) $p->amount),
                'version' => hash('sha256', json_encode(Arr::sortRecursive($raw), JSON_THROW_ON_ERROR))];
    }
    public static function permissions($actor): array
    {
        return ['view' => $actor->can('sell.view') || $actor->can('sell.create') || $actor->can('view_own_sell_only'),
            'create' => $actor->can('sell.create'), 'update' => $actor->can('sell.update'), 'delete' => $actor->can('sell.delete')];
    }
    public function authorize($actor, string $action, ?Transaction $sale = null): void
    {
        abort_unless(self::permissions($actor)[$action] ?? false, 403, 'Your POS permission has changed.');
        if ($sale) {
            abort_unless(self::scope(Transaction::query(), $actor)->whereKey($sale->id)->exists(), 403, 'This POS sale is not available to this account.');
            $this->location($actor, $sale->location_id);
        }
    }
    private function location($actor, $id): void
    {
        abort_unless(BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($id)->exists() &&
            ($actor->permitted_locations() === 'all' || in_array($id, $actor->permitted_locations())), 403, 'This POS location is not assigned to you.');
    }
    private function invalid(string $field, string $message): never { throw ValidationException::withMessages([$field => $message]); }

    public function validateForm($actor, array $form, ?Transaction $sale, bool $allowExistingDraftLines = false): array
    {
        Validator::make($form, ['location_id' => 'required|integer|min:1', 'contact_id' => 'required|integer|min:1', 'status' => 'required|in:final,draft,quotation,proforma',
            'products' => 'required|array|min:1|max:200', 'products.*.product_id' => 'required|integer|min:1', 'products.*.variation_id' => 'required|integer|min:1',
            'products.*' => 'array', 'products.*.quantity' => 'required', 'products.*.unit_price' => 'required', 'products.*.unit_price_inc_tax' => 'required',
            'payment' => 'sometimes|array|max:30', 'payment.*' => 'array', 'discount_type' => 'required|in:fixed,percentage', 'discount_amount' => 'required', 'final_total' => 'required'])->validate();
        $this->location($actor, $form['location_id']);
        if ($sale && (int) $sale->location_id !== (int) $form['location_id']) $this->invalid('location_id', 'An existing POS sale must keep its original location.');
        abort_unless(Contact::where('business_id', $actor->business_id)->onlyCustomers()->active()->whereKey($form['contact_id'])->exists(), 422, 'Select an active customer from this business.');
        // POS queues cannot impersonate direct sales, repairs, purchase orders or subscription jobs.
        foreach (['is_direct_sale', 'is_recurring', 'sales_order_ids', 'sub_type'] as $field) if (!empty($form[$field])) $this->invalid($field, 'This POS option requires an online save. Your entry remains on this device.');
        foreach (['rp_redeemed', 'rp_redeemed_amount'] as $field) if (!empty($form[$field]) && $this->products->num_uf($form[$field]) != 0) $this->invalid($field, 'Reward redemption requires an online save. Your entry remains on this device.');
        if (!empty($form['type']) && $form['type'] !== 'sell') $this->invalid('type', 'Only POS sales can use this queue.');
        foreach (['tax_rate_id' => 'tax_rates', 'price_group' => 'selling_price_groups', 'default_price_group' => 'selling_price_groups', 'invoice_scheme_id' => 'invoice_schemes', 'invoice_layout_id' => 'invoice_layouts',
            'types_of_service_id' => 'types_of_services', 'res_table_id' => 'res_tables', 'res_waiter_id' => 'users', 'commission_agent' => 'users'] as $field => $table) {
            if (!empty($form[$field]) && !DB::table($table)->where('business_id', $actor->business_id)->where('id', $form[$field])->exists()) $this->invalid($field, 'This selected value is not available in this business.');
        }
        $numbers = ['discount_amount', 'final_total', 'shipping_charges', 'packing_charge', 'round_off_amount', 'change_return', 'additional_expense_value_1', 'additional_expense_value_2', 'additional_expense_value_3', 'additional_expense_value_4'];
        foreach ($numbers as $field) if (isset($form[$field]) && $form[$field] !== '') {
            $n = $this->products->num_uf($form[$field]); if (!is_finite((float) $n) || abs($n) > 999999999 || ($n < 0 && $field !== 'round_off_amount')) $this->invalid($field, 'Enter a valid amount.');
        }
        $stockNeeds = []; $ids = []; $original = $sale?->sell_lines ?? collect();
        foreach ($form['products'] as $key => &$line) {
            $product = Product::where('business_id', $actor->business_id)->where('is_inactive', 0)->where('not_for_selling', 0)->find($line['product_id']);
            $variation = Variation::where('product_id', $line['product_id'])->find($line['variation_id']);
            $existingDraftLine = $allowExistingDraftLines && $sale?->status === 'draft' && $sale?->sub_status === 'quotation' && !empty($line['transaction_sell_lines_id']) && $original->contains(fn ($old) => (int) $old->id === (int) $line['transaction_sell_lines_id'] && (int) $old->product_id === (int) $line['product_id'] && (int) $old->variation_id === (int) $line['variation_id']);
            if (!$product || !$variation || (!$existingDraftLine && !$product->product_locations()->where('business_locations.id', $form['location_id'])->exists())) $this->invalid('products', 'A product or variation is no longer available at this location.');
            if (!in_array($product->type, ['single', 'variable']) || !empty($line['modifier']) || !empty($line['modifier_price'])) $this->invalid('products', 'Combo products and modifier orders require an online save.');
            $quantity = $this->products->num_uf($line['quantity'] ?? '');
            if (!is_finite((float) $quantity) || $quantity <= 0 || $quantity > 999999999) $this->invalid('products', 'Enter positive product quantities.');
            $multiplier = 1;
            if (!empty($line['sub_unit_id']) && (int) $line['sub_unit_id'] !== (int) $product->unit_id) {
                $unit = \App\Unit::where('business_id', $actor->business_id)->where('base_unit_id', $product->unit_id)->find($line['sub_unit_id']);
                if (!$unit || $unit->base_unit_multiplier <= 0) $this->invalid('products', 'Select an available product unit.'); $multiplier = (float) $unit->base_unit_multiplier;
            }
            $line['base_unit_multiplier'] = $multiplier; $line['enable_stock'] = $product->enable_stock; $line['product_type'] = $product->type;
            if (!empty($line['transaction_sell_lines_id'])) {
                $id = (int) $line['transaction_sell_lines_id'];
                if (in_array($id, $ids) || !$original->contains(fn ($old) => $old->id === $id && (int) $old->variation_id === (int) $variation->id)) $this->invalid('products', 'This sale line belongs to another sale.'); $ids[] = $id;
            }
            foreach (['unit_price', 'unit_price_inc_tax', 'item_tax', 'line_discount_amount'] as $field) {
                $number = $this->products->num_uf($line[$field] ?? 0); if (!is_finite((float) $number) || $number < 0 || $number > 999999999) $this->invalid('products', 'Enter valid product prices and discounts.');
            }
            if (!empty($line['tax_id']) && !DB::table('tax_rates')->where('business_id', $actor->business_id)->where('id', $line['tax_id'])->exists()) $this->invalid('products', 'This product tax is not available.');
            foreach (['res_service_staff_id' => 'users', 'warranty_id' => 'warranties'] as $field => $table) if (!empty($line[$field]) && !DB::table($table)->where('business_id', $actor->business_id)->where('id', $line[$field])->exists()) $this->invalid('products', 'This line option is not available in this business.');
            if (!empty($line['lot_no_line_id']) && !DB::table('purchase_lines')->join('transactions', 'transactions.id', '=', 'purchase_lines.transaction_id')->where('transactions.business_id', $actor->business_id)->where('transactions.location_id', $form['location_id'])->where('purchase_lines.variation_id', $variation->id)->where('purchase_lines.id', $line['lot_no_line_id'])->exists()) $this->invalid('products', 'The selected stock lot is not available.');
            if ($product->enable_stock) $stockNeeds[$variation->id] = ($stockNeeds[$variation->id] ?? 0) + $quantity * $multiplier;
        } unset($line);
        ksort($stockNeeds); $settings = json_decode($actor->business->pos_settings ?? '{}', true) ?: [];
        foreach ($stockNeeds as $variation => $needed) {
            $stock = (float) (VariationLocationDetails::where('variation_id', $variation)->where('location_id', $form['location_id'])->lockForUpdate()->value('qty_available') ?? 0);
            $previous = $sale?->status === 'final' ? $original->where('variation_id', $variation)->sum(fn ($line) => (float) $line->quantity - (float) $line->quantity_returned) : 0;
            if ($form['status'] === 'final' && empty($settings['allow_overselling']) && $needed > $stock + $previous + 0.0000001) $this->invalid('products', 'Current stock is insufficient. Your offline sale remains saved for correction.');
        }
        $paymentIds = [];
        foreach ($form['payment'] ?? [] as &$payment) {
            $method = $payment['method'] ?? 'cash';
            if ($method === 'advance') $this->invalid('payment', 'Advance-balance payments require an online save.');
            if (!array_key_exists($method, $this->products->payment_types($form['location_id'], true))) $this->invalid('payment', 'Select an available payment method.');
            $amount = $this->products->num_uf($payment['amount'] ?? 0); if (!is_finite((float) $amount) || $amount < 0 || $amount > 999999999) $this->invalid('payment', 'Enter a valid payment amount.');
            // Card entry online must remain online: never persist PAN/CVV in IndexedDB or the replay ledger.
            foreach (['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name'] as $secret) if (!empty($payment[$secret])) $this->invalid('payment', 'Enter card credentials online. Only the payment reference can be saved offline.');
            if (!empty($payment['payment_id'])) {
                $id = (int) $payment['payment_id']; if (in_array($id, $paymentIds) || !$sale?->payment_lines->contains('id', $id)) $this->invalid('payment', 'This payment belongs to another sale.'); $paymentIds[] = $id;
            }
            if (!empty($payment['account_id']) && !DB::table('accounts')->where('business_id', $actor->business_id)->where('id', $payment['account_id'])->exists()) $this->invalid('payment', 'Select an account from this business.');
        } unset($payment);
        if (!empty($form['change_return_id']) && !$sale?->payment_lines->contains('id', (int) $form['change_return_id'])) $this->invalid('payment', 'This change-return payment belongs to another sale.');
        $invoice = $this->products->calculateInvoiceTotal($form['products'], $form['tax_rate_id'] ?? null, Arr::only($form, ['discount_type', 'discount_amount']));
        $expected = $invoice['final_total'] + $this->products->num_uf($form['shipping_charges'] ?? 0) + $this->products->num_uf($form['round_off_amount'] ?? 0);
        foreach (range(1, 4) as $i) $expected += $this->products->num_uf($form['additional_expense_value_'.$i] ?? 0);
        if (!empty($form['types_of_service_id'])) $expected += ($form['packing_charge_type'] ?? 'fixed') === 'percentage' ? $invoice['total_before_tax'] * $this->products->num_uf($form['packing_charge'] ?? 0) / 100 : $this->products->num_uf($form['packing_charge'] ?? 0);
        if (abs($expected - $this->products->num_uf($form['final_total'])) > 0.02) $this->invalid('final_total', 'The sale total does not match its products, taxes, discounts and charges. Recalculate the sale before synchronizing.');
        return Arr::except($form, ['_token', '_method', 'business_id', 'created_by', 'is_direct_sale', 'invoice_no', 'is_save_and_print', 'documents', 'sell_document', 'shipping_documents']);
    }

    /** Temporarily bind the original Request too: the sale engine uses both injected and global helpers. */
    public static function invoke(Request $request, callable $callback)
    {
        $previous = request(); app()->instance('request', $request); Facade::clearResolvedInstance('request'); URL::setRequest($request);
        try { return $callback(); }
        finally { app()->instance('request', $previous); Facade::clearResolvedInstance('request'); URL::setRequest($previous); }
    }
    public function synchronize($actor, array $input): array
    {
        $action = substr($input['type'], 4); $this->authorize($actor, $action); abort_if($this->modules->notAllowedInDemo(), 403);
        return DB::transaction(function () use ($actor, $input, $action) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409, 'This operation ID already belongs to different data.'); return $previous->result; }
            abort_unless($this->modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $register = CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->whereKey($input['registerId'])->lockForUpdate()->first();
            abort_unless($register, 409, 'The original cash register is closed. Reopen online and resolve this saved sale before retrying.');
            abort_unless((int) CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->orderBy('id')->value('id') === (int) $register->id, 409, 'The active register changed. Resolve this saved sale online.');
            $sale = null;
            if ($action !== 'create') {
                $sale = Transaction::where('business_id', $actor->business_id)->lockForUpdate()->findOrFail($input['targetId']); $this->authorize($actor, $action, $sale);
                $sale->setRelation('sell_lines', $sale->sell_lines()->orderBy('id')->lockForUpdate()->get()); $sale->setRelation('payment_lines', $sale->payment_lines()->orderBy('id')->lockForUpdate()->get());
                abort_unless(hash_equals(self::record($sale)['version'], $input['version']), 409, 'This sale or its payments changed on the server. Your offline entry remains saved.');
                abort_if($this->transactions->isReturnExist($sale->id), 409, 'A sale with returns cannot be changed offline.');
                abort_unless($this->transactions->canBeEdited($sale->id, session('business.transaction_edit_days')), 409, 'The allowed sale-edit period has expired.');
            }
            $form = $action === 'delete' ? [] : $this->validateForm($actor, $input['form'] ?? [], $sale);
            // The offline version check above is authoritative, including payments added from Front Desk.
            if ($sale?->hms_booking_id && $action !== 'delete') $form['guest_sale_version'] = self::record($sale)['version'];
            if ($action === 'create' && !empty($register->location_id)) abort_unless((int) $register->location_id === (int) $form['location_id'], 409, 'Select the original register location.');
            $original = request(); $nested = Request::create($original->root().'/pos'.($sale ? '/'.$sale->id : ''), $action === 'delete' ? 'DELETE' : 'POST', $form, $original->cookies->all(), [], $original->server->all());
            $nested->setLaravelSession($original->session()); $nested->setUserResolver(fn () => $actor); $nested->headers->set('Content-Type', 'application/x-www-form-urlencoded'); $nested->headers->set('X-Requested-With', 'XMLHttpRequest'); $nested->attributes->set('offline_pos_sync', true);
            $output = self::invoke($nested, function () use ($nested, $sale, $action) {
                $controller = app(SellPosController::class);
                return $action === 'create' ? $controller->store($nested) : ($action === 'update' ? $controller->update($nested, $sale->id) : $controller->destroy($sale->id));
            });
            if (!is_array($output) || empty($output['success'])) $this->invalid('sale', is_array($output) ? ($output['msg'] ?? 'POS save failed.') : 'Open your cash register and verify the POS settings online.');
            $id = $sale?->id ?? $nested->attributes->get('offline_pos_transaction_id'); abort_unless($id, 500, 'The sale engine did not confirm a transaction identity.');
            $record = $action === 'delete' ? ['id' => $id, 'invoice_no' => $sale->invoice_no, 'deleted' => true] : self::record(Transaction::where('business_id', $actor->business_id)->findOrFail($id));
            if ($action !== 'delete' && $record['status'] === 'final' && ($actor->can('access_sell_return') || $actor->can('access_own_sell_return'))) {
                try {
                    $confirmed = Transaction::where('business_id', $actor->business_id)->findOrFail($id);
                    $record['return_version'] = OfflinePosActions::returnVersion($confirmed);
                    $html = OfflinePosData::read($original, \App\Http\Controllers\SellReturnController::class, 'add', [$id]);
                    if (is_string($html)) $record['action_views']['return'] = $html;
                } catch (\Throwable $error) { report($error); $record['action_errors']['return'] = 'Open the return form online to prepare it on this device.'; }
            }
            $variationIds = collect($record['lines'] ?? [])->pluck('variation_id')->merge($sale?->sell_lines->pluck('variation_id') ?? [])->unique();
            $location = $sale?->location_id ?? $form['location_id'];
            $stocks = VariationLocationDetails::where('location_id', $location)->whereIn('variation_id', $variationIds)->get(['variation_id', 'qty_available'])->map(fn ($row) => ['id' => $row->variation_id.':'.$location, 'quantity' => (float) $row->qty_available])->all();
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record, 'stocks' => $stocks, 'stockVerifiedAt' => now()->getTimestampMs()];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]); return $result;
        }, 3);
    }
}
