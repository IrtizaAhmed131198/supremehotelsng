<?php
namespace App\Services;

use App\{BusinessLocation, CashRegister, Contact, CustomerGroup, Product, SellingPriceGroup, Transaction, Variation};
use App\Http\Controllers\{SellController, SellPosController};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Batch preparation renders the original Blade partials; it makes no HTTP requests. */
class OfflinePosData
{
    public static function read(Request $original, string $controller, string $method, array $args = [], array $params = [])
    {
        // Layout selection depends on the request path. A shipping/expense/return form is not POS create.
        $path = $controller === SellPosController::class && $method === 'edit' ? 'pos/'.($args[0] ?? 0).'/edit'
            : ($controller === SellController::class ? 'sells'.(isset($args[0]) ? '/'.$args[0].($method === 'edit' ? '/edit' : '') : '') : 'offline/reference');
        $nested = Request::create($original->root().'/'.$path, 'GET', $params, $original->cookies->all(), [], $original->server->all());
        $nested->setLaravelSession($original->session()); $nested->setUserResolver($original->getUserResolver()); $nested->headers->remove('Content-Type'); $nested->headers->set('X-Requested-With', 'XMLHttpRequest'); $nested->attributes->set('offline_template', true);
        return OfflinePos::invoke($nested, function () use ($controller, $method, $args, $nested) {
            $result = app($controller)->{$method}(...($method === 'getEditSalesOrderStatus' ? [$nested, ...$args] : ($args ?: (in_array($method, ['getPaymentRow', 'getRecentTransactions', 'getTypesOfServiceDetails']) ? [$nested] : []))));
            if ($result instanceof \Illuminate\Http\JsonResponse) return $result->getData(true);
            if ($result instanceof \Illuminate\Contracts\View\View) return app(OfflineWorkspace::class)->sanitize($result->render());
            return $result;
        });
    }
    public static function config($actor, ?array $defaultCustomer = null): array
    {
        $register = CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->latest('id')->first();
        $locations = BusinessLocation::where('business_id', $actor->business_id)->active();
        if ($actor->permitted_locations() !== 'all') $locations->whereIn('id', $actor->permitted_locations());
        $paymentMethods = [];
        foreach ($locations->get() as $location) $paymentMethods[$location->id] = array_keys(app(\App\Utils\ProductUtil::class)->payment_types($location, false, $actor->business_id));
        return ['permissions' => OfflinePos::permissions($actor), 'registerId' => $register?->id, 'registerLocation' => $register?->location_id,
            'paymentMethods' => $paymentMethods,
            'actions' => OfflinePosActions::permissions($actor),
            'shippingStatuses' => app(\App\Utils\TransactionUtil::class)->shipping_statuses(),
            'defaultCustomer' => $defaultCustomer && (int) ($defaultCustomer['business_id'] ?? 0) === (int) $actor->business_id
                ? array_intersect_key($defaultCustomer, array_flip(['id', 'business_id', 'name', 'mobile', 'type', 'contact_status', 'contact_id', 'is_default', 'customer_group_id', 'pay_term_number', 'pay_term_type', 'balance', 'shipping_address', 'discount_percent', 'price_calculation_type', 'selling_price_group_id'])) : null,
            'customerCreate' => $actor->can('customer.create'), 'expenseCreate' => $actor->can('expense.add'), 'inventoryAccept' => $actor->can('inventory_request.accept'),
            'scale' => session('business.weighing_scale_setting'),
            'allowedLocations' => $actor->permitted_locations(), 'decimal' => session('currency.decimal_separator', '.'), 'thousand' => session('currency.thousand_separator', ','),
            'groups' => CustomerGroup::where('business_id', $actor->business_id)->get(['id', 'amount', 'price_calculation_type', 'selling_price_group_id'])->keyBy('id')->toArray()];
    }
    public static function templates(Request $request): array
    {
        $actor = $request->user(); $config = self::config($actor); $payments = []; $services = []; $modals = []; $errors = [];
        $locations = BusinessLocation::where('business_id', $request->user()->business_id)->active();
        if ($config['allowedLocations'] !== 'all') $locations->whereIn('id', $config['allowedLocations']);
        foreach ($locations->pluck('id') as $id) {
            $payments[$id] = self::read($request, SellPosController::class, 'getPaymentRow', [], ['row_index' => '__POS_PAYMENT__', 'location_id' => $id]);
            if (app(\App\Utils\ModuleUtil::class)->isModuleEnabled('types_of_service')) foreach (\App\TypesOfService::where('business_id', $actor->business_id)->pluck('id') as $service) {
                $result = self::read($request, SellPosController::class, 'getTypesOfServiceDetails', [], ['location_id' => $id, 'types_of_service_id' => $service]);
                $services[$id.':'.$service] = is_string($result) ? json_decode($result, true, 512, JSON_THROW_ON_ERROR) : $result;
            }
            if ($config['expenseCreate']) {
                try { $modals['expense:'.$id] = self::read($request, \App\Http\Controllers\ExpenseController::class, 'create', [], ['location_id' => $id]); }
                catch (\Throwable $error) { report($error); $errors[] = 'Expense form could not be prepared.'; }
            }
        }
        if ($config['registerId'] && $actor->can('view_cash_register')) {
            try { $modals['register'] = self::read($request, \App\Http\Controllers\CashRegisterController::class, 'getRegisterDetails'); }
            catch (\Throwable $error) { report($error); $errors[] = 'Register details could not be prepared.'; }
        }
        if ($config['registerId'] && $actor->can('close_cash_register')) {
            try { $modals['closeRegister'] = self::read($request, \App\Http\Controllers\CashRegisterController::class, 'getCloseRegister', [$config['registerId']]); }
            catch (\Throwable $error) { report($error); $errors[] = 'Register closing form could not be prepared.'; }
        }
        $referrals = \App\User::where('business_id', $actor->business_id)->whereNotNull('referral_code')->get(['id', 'first_name', 'last_name', 'referral_code'])
            ->map(fn ($person) => ['id' => $person->id, 'name' => trim($person->first_name.' '.$person->last_name), 'code' => $person->referral_code])->all();
        $sale = new Transaction(); $sale->setRawAttributes(['id' => 987654321, 'invoice_no' => '__POS_INVOICE__', 'final_total' => '__POS_TOTAL__']);
        $sale->setRelation('contact', new Contact(['name' => '__POS_CUSTOMER__', 'mobile' => null, 'is_default' => 1])); $sale->setRelation('table', null);
        return $config + ['payments' => $payments, 'services' => $services, 'referrals' => $referrals, 'modals' => $modals, 'errors' => array_unique($errors),
            'quickProductRows' => $actor->can('product.create') ? self::quickProductRows($actor) : [],
            'recentRow' => str_replace('987654321', '__POS_ID__', view('sale_pos.partials.recent_transactions', ['transactions' => collect([$sale]), 'transaction_sub_type' => null])->render())];
    }
    private static function quickProductRows($actor): array
    {
        $tax_dropdown = \App\TaxRate::forBusinessDropdown($actor->business_id, true, true);
        $pos_settings = json_decode(session('business.pos_settings', '{}'), true) ?: [];
        // Newly created local products have no stock; final saves still enforce stock in both adapters.
        $pos_settings['allow_overselling'] = true;
        $rows = [];
        foreach (\App\Unit::where('business_id', $actor->business_id)->get() as $unit) {
            $product = new \Illuminate\Support\Fluent(['product_id' => '__POS_PRODUCT__', 'variation_id' => '__POS_VARIATION__', 'product_name' => '__POS_NAME__',
                'sub_sku' => '__POS_SKU__', 'product_type' => 'single', 'unit_id' => $unit->id, 'unit' => $unit->short_name, 'unit_allow_decimal' => $unit->allow_decimal,
                'quantity_ordered' => 1, 'qty_available' => 0, 'formatted_qty_available' => '0', 'default_sell_price' => 0, 'sell_price_inc_tax' => 0,
                'enable_stock' => 0, 'enable_sr_no' => 0, 'secondary_unit_quantity' => 0, 'media' => collect(), 'lot_numbers' => [], 'warranties' => collect()]);
            $rows[$unit->id] = view('sale_pos.product_row', ['product' => $product, 'row_count' => '__POS_ROW__', 'tax_dropdown' => $tax_dropdown,
                'pos_settings' => $pos_settings, 'enabled_modules' => [], 'sub_units' => [], 'discount' => null, 'waiters' => [], 'warranties' => [],
                'edit_discount' => $actor->can('edit_product_discount_from_pos_screen'), 'edit_price' => $actor->can('edit_product_price_from_pos_screen'),
                'purchase_line_id' => null, 'quantity' => 1, 'is_direct_sell' => false, 'so_line' => null, 'is_sales_order' => false, 'last_sell_line' => null])->render();
        }
        return $rows;
    }
    public static function batch(Request $request, string $path, int $start): array
    {
        $actor = $request->user();
        if ($path === 'pos/customers') {
            $query = Contact::where('contacts.business_id', $actor->business_id)->onlyCustomers()->active()->select('contacts.*')->distinct(); $total = (clone $query)->count('contacts.id');
            $records = $query->orderBy('contacts.id')->offset($start)->limit(100)->get()->map(function ($contact) {
                $record = $contact->only(['id', 'name', 'mobile', 'contact_id', 'is_default', 'supplier_business_name', 'customer_group_id', 'pay_term_number', 'pay_term_type', 'balance', 'total_rp', 'shipping_address', 'address_line_1', 'address_line_2', 'city', 'state', 'country', 'zip_code']);
                $record['text'] = $contact->name.($contact->contact_id ? ' ('.$contact->contact_id.')' : '');
                $due = app(\App\Utils\TransactionUtil::class)->getContactDue($contact->id, $contact->business_id);
                $record['due'] = $due != 0 ? app(\App\Utils\TransactionUtil::class)->num_f($due, true) : '';
                if (session('business.enable_rp') == 1) $record['rewards'] = app(\App\Utils\TransactionUtil::class)->getRewardRedeemDetails($contact->business_id, $contact->id);
                $record['version'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)); return ['offline_meta' => $record];
            })->all();
            return ['data' => $records, 'recordsFiltered' => $total];
        }
        if ($path === 'pos/products') return self::products($request, $start);
        $table = self::read($request, SellController::class, 'index', [], ['is_direct_sale' => 0, 'draw' => 1, 'start' => $start, 'length' => 20, 'created_by' => $actor->can('sell.view') ? null : $actor->id, 'order' => [['column' => 0, 'dir' => 'asc']], 'columns' => [['data' => 'id', 'name' => 'transactions.id']]]);
        foreach ($table['data'] as &$row) {
            $id = $row['_offline_transaction_id'] ?? $row['id'] ?? null;
            if (!$id) throw new \RuntimeException('The sale table did not provide its offline transaction identity.');
            $sale = OfflinePos::scope(Transaction::query(), $actor)->find($id);
            if (!$sale) throw new \RuntimeException('POS sale scope did not match the table.');
            $record = OfflinePos::record($sale); $record['row'] = $row;
            $record += OfflinePosActions::views($request, $sale);
            if ($actor->can('sell.update')) {
                try { $html = self::read($request, SellPosController::class, 'edit', [$sale->id]); if (is_string($html)) $record['edit_html'] = self::sanitizePayments($html); }
                catch (\Throwable $error) { report($error); }
            }
            try { $html = self::read($request, SellController::class, 'show', [$sale->id]); if (is_string($html)) $record['detail_html'] = self::sanitizePayments($html); } catch (\Throwable $error) { report($error); }
            $row['offline_meta'] = $record;
        } unset($row);
        return $table;
    }
    public static function sanitizePayments(string $html): string
    {
        return preg_replace_callback('/<input\b[^>]*>/i', fn ($m) => preg_match('/(?:name|id)=["\'](?:[^"\']*\[)?(?:card_number|card_security|card_month|card_year|card_holder_name)(?:\]|_\w+)?["\']/i', $m[0]) ? preg_replace('/value=["\'][^"\']*["\']/i', 'value=""', $m[0]) : $m[0], $html);
    }
    public static function selectedProduct($actor, $variationId, $locationId): ?array
    {
        if (!OfflinePos::permissions($actor)['view'] || ($actor->permitted_locations() !== 'all' && !in_array($locationId, $actor->permitted_locations()))) return null;
        if (!BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($locationId)->exists()) return null;
        $variation = Variation::find($variationId);
        if (!$variation) return null;
        $product = Product::where('business_id', $actor->business_id)->where('is_inactive', 0)->where('not_for_selling', 0)->whereIn('type', ['single', 'variable'])
            ->whereHas('product_locations', fn ($query) => $query->where('business_locations.id', $locationId))->find($variation->product_id);
        if (!$product) return null;
        return ['id' => $variation->id.':'.$locationId, 'business_id' => $actor->business_id, 'product_id' => $product->id, 'variation_id' => $variation->id, 'location_id' => (int) $locationId,
            'name' => $product->name, 'variation' => $variation->name, 'sub_sku' => $variation->sub_sku, 'type' => $product->type,
            'category_id' => $product->category_id, 'sub_category_id' => $product->sub_category_id, 'brand_id' => $product->brand_id,
            'enable_stock' => (int) $product->enable_stock, 'selling_price' => $variation->sell_price_inc_tax,
            'qty_available' => (float) DB::table('variation_location_details')->where('variation_id', $variation->id)->where('location_id', $locationId)->value('qty_available'), 'stockVerifiedAt' => now()->getTimestampMs()];
    }
    public static function products(Request $request, int $start, bool $salesOrder = false, bool $directDraft = false): array
    {
        $actor = $request->user(); $locations = BusinessLocation::where('business_id', $actor->business_id)->active();
        if ($actor->permitted_locations() !== 'all') $locations->whereIn('id', $actor->permitted_locations());
        $query = Variation::join('products as p', 'p.id', '=', 'variations.product_id')->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
            ->where('p.business_id', $actor->business_id)->where('p.is_inactive', 0)->where('p.not_for_selling', 0)->whereIn('p.type', ['single', 'variable'])->whereIn('pl.location_id', $locations->pluck('id'));
        $total = (clone $query)->count();
        if (!$salesOrder) {
            $registerLocation = CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->latest('id')->value('location_id');
            if ($registerLocation) $query->orderByRaw('CASE WHEN pl.location_id = ? THEN 0 ELSE 1 END', [$registerLocation]);
        }
        $items = $query->orderBy('variations.id')->orderBy('pl.location_id')->offset($start)->limit(20)->select('variations.*', 'pl.location_id')->get();
        $groups = array_keys(SellingPriceGroup::forDropdown($actor->business_id)); $records = [];
        foreach ($items as $variation) {
            $product = Product::findOrFail($variation->product_id); $location = $variation->location_id;
            $record = ['id' => $variation->id.':'.$location, 'variation_id' => $variation->id, 'product_id' => $product->id, 'location_id' => $location, 'name' => $product->name, 'variation' => $variation->name,
                'type' => $product->type, 'category_id' => $product->category_id, 'sub_category_id' => $product->sub_category_id, 'brand_id' => $product->brand_id, 'sub_sku' => $variation->sub_sku,
                'enable_stock' => $product->enable_stock, 'selling_price' => $variation->sell_price_inc_tax, 'rows' => []];
            $record['qty_available'] = (float) DB::table('variation_location_details')->where('variation_id', $variation->id)->where('location_id', $location)->value('qty_available');
            $record['group_prices'] = $variation->group_prices->whereIn('price_group_id', $groups)->pluck('price_inc_tax', 'price_group_id')->all();
            foreach ($groups as $group) {
                $output = self::read($request, SellPosController::class, 'getProductRow', [$variation->id, $location], ['product_row' => 987654320, 'quantity' => 1, 'price_group' => $group, 'is_draft' => 'true', 'is_sales_order' => $salesOrder ? 'true' : 'false', 'is_direct_sell' => $salesOrder || $directDraft ? 'true' : 'false']);
                if (!empty($output['success'])) { $output['html_content'] = str_replace('987654321', '__POS_ROW__', $output['html_content']); if (isset($output['html_modifier'])) $output['html_modifier'] = str_replace('987654321', '__POS_ROW__', $output['html_modifier']); $record['rows'][$group] = $output; }
            }
            $display = clone $variation; $display->name = $product->name; $display->variation = $variation->name; $display->type = $product->type; $display->product_image = $product->image;
            $display->enable_stock = $product->enable_stock; $display->qty_available = $record['qty_available']; $display->unit = $product->unit?->short_name; $display->setRelation('media', $product->media);
            // POS remains fully usable offline without downloading product thumbnails.
            $display->image = null; $display->product_image = null; $display->setRelation('media', collect());
            $record['suggestion'] = view('sale_pos.partials.product_list', ['products' => collect([$display]), 'show_prices' => false])->render();
            $featured = BusinessLocation::findOrFail($location)->featured_products ?? [];
            if (in_array($variation->id, $featured)) $record['featured'] = view('sale_pos.partials.featured_products', ['featured_products' => collect([$variation])])->render();
            if ($salesOrder || $directDraft) $record['detail_row'] = OfflineSalesOrders::productDetail($product, $variation, $salesOrder ? 'sales_order' : 'sell');
            $record['version'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)); $records[] = ['offline_meta' => $record];
        }
        return ['data' => $records, 'recordsFiltered' => $total];
    }
}
