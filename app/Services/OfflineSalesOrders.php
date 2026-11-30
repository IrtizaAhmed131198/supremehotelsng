<?php
namespace App\Services;

use App\{Business, Contact, OfflineOperation, Transaction};
use App\Http\Controllers\{SalesOrderController, SellController, SellPosController};
use App\Utils\{ModuleUtil, TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Sales orders retain the native sale engine, without POS register or stock movements. */
class OfflineSalesOrders
{
    public static function permissions($actor): array
    {
        $permissions = ['view' => $actor->can('so.view_all') || $actor->can('so.view_own'), 'create' => $actor->can('so.create'),
            'update' => $actor->can('so.update'), 'delete' => $actor->can('so.delete')];
        $permissions['status'] = (bool) array_filter($permissions) && app(\App\Utils\BusinessUtil::class)->is_admin($actor);
        return $permissions;
    }
    public static function scope($query, $actor)
    {
        $query->where('transactions.business_id', $actor->business_id)->where('transactions.type', 'sales_order');
        if (!$actor->can('so.view_all')) $query->where('transactions.created_by', $actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('transactions.location_id', $actor->permitted_locations());
        return $query;
    }
    public static function record(Transaction $order): array
    {
        return OfflinePos::record($order) + ['type' => 'sales_order', 'invoiced' => $order->sell_lines->sum('so_quantity_invoiced'),
            'remaining' => $order->sell_lines->sum(fn ($line) => $line->quantity - $line->so_quantity_invoiced)];
    }
    public static function templates(Request $request): array
    {
        $actor = $request->user();
        $config = OfflinePosData::config($actor);
        $config['permissions'] = self::permissions($actor);
        $config['statuses'] = Transaction::sales_order_statuses(true);
        $config['statusClasses'] = Transaction::sales_order_statuses();
        $config['rowView'] = $actor->can('sell.view') || $actor->can('view_own_sell_only');
        $config['taxes'] = \App\TaxRate::where('business_id', $actor->business_id)->pluck('amount', 'id')->all();
        $config['services'] = [];
        if (app(ModuleUtil::class)->isModuleEnabled('types_of_service')) {
            foreach (array_keys($config['paymentMethods']) as $location) foreach (\App\TypesOfService::where('business_id', $actor->business_id)->pluck('id') as $service) {
                $value = OfflinePosData::read($request, SellPosController::class, 'getTypesOfServiceDetails', [], ['location_id' => $location, 'types_of_service_id' => $service]);
                $config['services'][$location.':'.$service] = is_string($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value;
            }
        }
        $config['referrals'] = \App\User::where('business_id', $actor->business_id)->whereNotNull('referral_code')->get(['id', 'first_name', 'last_name', 'referral_code'])
            ->map(fn ($user) => ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'code' => $user->referral_code])->all();
        $config['detail'] = self::emptyDetail($actor);
        // Use the original list action renderer even when there are no existing orders.
        $order = new Transaction(['id' => 987654321, 'type' => 'sales_order', 'is_direct_sale' => 1]);
        $order->id = 987654321;
        $config['actions'] = str_replace('987654321', '__SO_ID__', SellController::offlineSalesOrderActions($order));
        return $config;
    }
    public static function emptyDetail($actor, string $type = 'sales_order', string $status = 'ordered'): string
    {
        $order = new Transaction(['id' => 987654321, 'type' => $type, 'status' => $status, 'transaction_date' => now(), 'invoice_no' => '',
            'total_before_tax' => 0, 'discount_type' => 'fixed', 'discount_amount' => 0, 'shipping_address' => '', 'shipping_charges' => 0, 'round_off_amount' => 0, 'final_total' => 0]);
        $order->setAttribute('shipping_address', '');
        $order->id = 987654321;
        $order->setRelation('contact', new Contact());
        foreach (['sell_lines', 'payment_lines', 'media'] as $relation) $order->setRelation($relation, collect());
        foreach (['delivery_person_user', 'types_of_service', 'table', 'service_staff'] as $relation) $order->setRelation($relation, null);
        return str_replace('987654321', '__SO_ID__', app(OfflineWorkspace::class)->sanitize(view('sale_pos.show', ['sell' => $order, 'taxes' => [], 'payment_types' => [], 'order_taxes' => [], 'line_taxes' => [],
            'pos_settings' => json_decode($actor->business->pos_settings ?: '{}', true), 'shipping_statuses' => app(TransactionUtil::class)->shipping_statuses(),
            'shipping_status_colors' => [], 'is_warranty_enabled' => false, 'activities' => collect(), 'statuses' => Transaction::sales_order_statuses(true),
            'status_color_in_activity' => Transaction::sales_order_statuses(), 'sales_orders' => null])->render()));
    }
    public static function productDetail($product, $variation, string $type = 'sales_order'): string
    {
        $line = new \App\TransactionSellLine(['quantity' => 1, 'so_quantity_invoiced' => 0, 'unit_price_before_discount' => 0, 'unit_price_inc_tax' => 0, 'item_tax' => 0, 'line_discount_amount' => 0, 'line_discount_type' => 'fixed']);
        $line->setRelation('product', $product); $line->setRelation('variations', $variation);
        foreach (['warranties', 'modifiers'] as $relation) $line->setRelation($relation, collect());
        foreach (['sub_unit', 'lot_details', 'service_staff'] as $relation) $line->setRelation($relation, null);
        $order = new Transaction(['type' => $type]); $order->setRelation('sell_lines', collect([$line]));
        $html = view('sale_pos.partials.sale_line_details', ['sell' => $order, 'pos_settings' => json_decode(session('business.pos_settings', '{}'), true) ?: [], 'is_warranty_enabled' => false, 'taxes' => []])->render();
        preg_match_all('/<tr\b[^>]*>[\s\S]*?<\/tr>/i', $html, $rows);
        return $rows[0][1] ?? '';
    }
    public static function batch(Request $request, string $path, int $start): array
    {
        if ($path === 'sales-order/customers') return OfflinePosData::batch($request, 'pos/customers', $start);
        if ($path === 'sales-order/products') return OfflinePosData::products($request, $start, true);
        $actor = $request->user();
        if (!self::permissions($actor)['view']) return ['data' => [], 'recordsFiltered' => 0];
        $query = self::scope(Transaction::query(), $actor); $count = (clone $query)->count();
        $rows = [];
        foreach ($query->orderBy('id')->offset($start)->limit(10)->get() as $order) {
            $record = self::record($order);
            $creator = \App\User::where('business_id', $actor->business_id)->find($order->created_by);
            $record['added_by'] = $creator?->user_full_name;
            $record['detail_html'] = OfflinePosData::read($request, SellController::class, 'show', [$order->id]);
            if ($actor->can('so.update') && app(TransactionUtil::class)->canBeEdited($order->id, session('business.transaction_edit_days'))) {
                $html = OfflinePosData::read($request, SellController::class, 'edit', [$order->id]);
                if (is_string($html)) $record['edit_html'] = $html;
            }
            if (self::permissions($actor)['status']) $record['status_html'] = OfflinePosData::read($request, SalesOrderController::class, 'getEditSalesOrderStatus', [$order->id]);
            $record['action'] = SellController::offlineSalesOrderActions($order);
            $rows[] = ['offline_meta' => $record];
        }
        return ['data' => $rows, 'recordsFiltered' => $count];
    }
    public function synchronize($actor, array $input): array
    {
        $action = explode('.', $input['type'])[1];
        abort_unless(self::permissions($actor)[$action] ?? false, 403, 'Your sales order permission has changed.');
        $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403);
        return DB::transaction(function () use ($actor, $input, $action, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409, 'This operation already belongs to different data.'); return $previous->result; }
            abort_unless($modules->isSubscribed($actor->business_id), 403, 'An active subscription is required.');
            $order = null;
            if ($action !== 'create') {
                $order = self::scope(Transaction::query(), $actor)->lockForUpdate()->findOrFail($input['targetId']);
                $order->setRelation('sell_lines', $order->sell_lines()->orderBy('id')->lockForUpdate()->get());
                abort_unless(hash_equals(self::record($order)['version'], $input['version']), 409, 'This order changed on the server. Your offline changes remain saved.');
                if ($action !== 'status') {
                    abort_if($order->payment_lines->contains(fn ($payment) => (float) $payment->amount != 0), 409, 'This order has payment entries. Review it online.');
                    $linked = Transaction::where('business_id', $actor->business_id)->where('sales_order_ids', 'like', '%'.$order->id.'%')->cursor()->contains(fn ($sale) => in_array((string) $order->id, array_map('strval', $sale->sales_order_ids ?? []), true));
                    abort_if($order->sell_lines->sum('so_quantity_invoiced') > 0 || $linked, 409, 'This order has linked sales. Review it online before changing or deleting it.');
                    abort_unless(app(TransactionUtil::class)->canBeEdited($order->id, session('business.transaction_edit_days')), 409, 'The order edit period has expired.');
                }
            }
            $form = $input['form'] ?? [];
            if ($action === 'status') {
                validator($form, ['status' => 'required|in:ordered,partial,completed'])->validate();
                $before = $order->replicate(); $order->status = $form['status']; $order->save();
                app(TransactionUtil::class)->activityLog($order, 'status_updated', $before, ['from' => $before->status, 'to' => $order->status]);
            } else {
                if ($action !== 'delete') {
                    validator($form, ['type' => 'required|in:sales_order', 'status' => 'required|in:ordered,partial,completed'])->validate();
                    foreach (['delivery_person' => 'users', 'prefer_payment_account' => 'accounts'] as $field => $table) if (!empty($form[$field])) abort_unless(DB::table($table)->where('business_id', $actor->business_id)->where('id', $form[$field])->exists(), 422, 'This order option is not available in this business.');
                    if (!empty($form['shipping_status'])) abort_unless(array_key_exists($form['shipping_status'], app(TransactionUtil::class)->shipping_statuses()), 422, 'Select a valid shipping status.');
                    if (!empty($form['prefer_payment_method'])) abort_unless(array_key_exists($form['prefer_payment_method'], app(\App\Utils\ProductUtil::class)->payment_types($form['location_id'] ?? null, true)), 422, 'Select an available preferred payment method.');
                    if (!empty($form['price_group'])) abort_unless($actor->can('selling_price_group.'.$form['price_group']), 403, 'This selling price group is not assigned to you.');
                    abort_if($action === 'create' && $form['status'] !== 'ordered', 422, 'New sales orders must start as ordered.');
                    abort_if($order && $form['status'] !== $order->status, 422, 'Use the existing order-status action to change status.');
                    foreach ($form['payment'] ?? [] as $payment) abort_if(app(\App\Utils\ProductUtil::class)->num_uf($payment['amount'] ?? 0) != 0, 422, 'Sales orders cannot record payments.');
                    $status = $form['status']; $invoice = $form['invoice_no'] ?? null;
                    validator(['invoice_no' => $invoice], ['invoice_no' => 'nullable|string|max:191'])->validate();
                    if ($invoice) abort_if(Transaction::where('business_id', $actor->business_id)->where('invoice_no', $invoice)->when($order, fn ($q) => $q->where('id', '!=', $order->id))->exists(), 422, 'This order number is already in use.');
                    unset($form['type'], $form['is_direct_sale'], $form['payment']); $form['status'] = 'draft';
                    $form = app(OfflinePos::class)->validateForm($actor, $form, $order);
                    $form['type'] = 'sales_order'; $form['status'] = $status; $form['is_direct_sale'] = 1; $form['is_credit_sale'] = 1;
                    if ($invoice) $form['invoice_no'] = $invoice;
                    // Orders have no payments; the native engine only posts payment/stock for final sales.
                    unset($form['payment']);
                }
                $original = request(); $nested = Request::create($original->root().'/pos'.($order ? '/'.$order->id : ''), $action === 'delete' ? 'DELETE' : 'POST', $form, $original->cookies->all(), [], $original->server->all());
                $nested->setLaravelSession($original->session()); $nested->setUserResolver(fn () => $actor);
                $nested->headers->set('Content-Type', 'application/x-www-form-urlencoded'); $nested->headers->set('X-Requested-With', 'XMLHttpRequest'); $nested->attributes->set('offline_pos_sync', true);
                $result = OfflinePos::invoke($nested, function () use ($action, $order, $nested) {
                    $controller = app(SellPosController::class);
                    return $action === 'create' ? $controller->store($nested) : ($action === 'update' ? $controller->update($nested, $order->id) : $controller->destroy($order->id));
                });
                abort_unless(is_array($result) && !empty($result['success']), 422, is_array($result) ? ($result['msg'] ?? 'The order was not saved.') : 'Verify the sales order settings online.');
                $id = $order?->id ?? $nested->attributes->get('offline_pos_transaction_id'); abort_unless($id, 500, 'The order engine did not confirm an identity.');
            }
            $id = $order?->id ?? $id;
            $record = $action === 'delete' ? ['id' => $id, 'deleted' => true] : self::record(Transaction::where('business_id', $actor->business_id)->where('type', 'sales_order')->findOrFail($id));
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => $record];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]);
            return $result;
        }, 3);
    }
}
