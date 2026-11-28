<?php

namespace App\Services;

use App\{Business, OfflineOperation, Transaction, User, VariationLocationDetails};
use App\Http\Controllers\{NotificationController, SellController, SellReturnController, TransactionPaymentController};
use App\Utils\{BusinessUtil, ModuleUtil, TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

class OfflinePosActions
{
    public static function permissions($actor): array
    {
        return ['shipping' => $actor->can('access_shipping') || $actor->can('access_own_shipping') || $actor->can('access_commission_agent_shipping') || app(BusinessUtil::class)->is_admin($actor),
            'payments' => $actor->can('sell.payments') || $actor->can('purchase.payments') || $actor->can('hms.add_booking_payment'),
            'return' => $actor->can('access_sell_return') || $actor->can('access_own_sell_return'),
            'invoice' => $actor->can('sell.create') || $actor->can('direct_sell.access'), 'notification' => OfflinePos::permissions($actor)['view']];
    }

    public static function returnVersion(Transaction $sale): string
    {
        $returned = Transaction::where('business_id', $sale->business_id)->where('type', 'sell_return')->where('return_parent_id', $sale->id)->first();
        return hash('sha256', json_encode($returned ? [$returned->getAttributes(), $returned->payment_lines()->orderBy('id')->get()->map->getAttributes()->all()] : null, JSON_THROW_ON_ERROR));
    }

    /** Render the existing forms/modal markup only. Invoice preparation must not create a token here. */
    public static function views(Request $request, Transaction $sale): array
    {
        $permissions = self::permissions($request->user()); $views = []; $errors = [];
        $render = function ($key, $allow, $controller, $method, $args) use (&$views, &$errors, $request) {
            if (!$allow) return;
            try {
                $html = OfflinePosData::read($request, $controller, $method, $args);
                if (!is_string($html)) throw new \RuntimeException('The action did not render a form.');
                $views[$key] = OfflinePosData::sanitizePayments($html);
            } catch (\Throwable $error) { report($error); $errors[$key] = 'This action could not be prepared. Open it online to refresh it.'; }
        };
        $render('shipping', $permissions['shipping'], SellController::class, 'editShipping', [$sale->id]);
        $render('payments', $permissions['payments'], TransactionPaymentController::class, 'show', [$sale->id]);
        $render('return', $permissions['return'] && $sale->status === 'final', SellReturnController::class, 'add', [$sale->id]);
        $render('notification', $permissions['notification'], NotificationController::class, 'getTemplate', [$sale->id, 'new_sale']);
        if ($permissions['payments']) foreach ($sale->payment_lines as $payment) $render('payment:'.$payment->id, true, TransactionPaymentController::class, 'viewPayment', [$payment->id]);
        if ($permissions['invoice']) {
            $url = route($sale->is_quotation ? 'show_quote' : 'show_invoice', ['token' => $sale->invoice_token ?: '__OFFLINE_INVOICE_TOKEN__']);
            $views['invoice'] = view('sale_pos.partials.invoice_url_modal', ['transaction' => $sale, 'url' => $url])->render();
            $render('invoice_page', !empty($sale->invoice_token), \App\Http\Controllers\SellPosController::class, 'showInvoice', [$sale->invoice_token]);
        }
        return ['action_views' => $views, 'action_errors' => $errors, 'return_version' => self::returnVersion($sale)];
    }

    public function synchronize($actor, array $input): array
    {
        $action = explode('.', $input['type'])[0];
        $key = ['posShipping' => 'shipping', 'posReturn' => 'return', 'posInvoice' => 'invoice', 'posNotification' => 'notification'][$action];
        abort_unless(self::permissions($actor)[$key], 403, 'Your permission for this sale action has changed.');
        abort_if(app(ModuleUtil::class)->notAllowedInDemo(), 403);
        $claim = DB::transaction(function () use ($actor, $input, $action) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409, 'This operation ID belongs to different data.');
                abort_unless(!empty($previous->result['accepted']), 409, 'Notification delivery needs online review. It will not be sent again automatically.');
                return $previous->result;
            }
            abort_unless(app(ModuleUtil::class)->isSubscribed($actor->business_id), 403);
            $sale = OfflinePos::scope(Transaction::query(), $actor)->whereKey($input['targetId'])->lockForUpdate()->firstOrFail();
            if ($action === 'posReturn' && !$actor->can('access_sell_return')) abort_unless((int) $sale->created_by === (int) $actor->id, 403, 'You can only return your own sales.');
            if ($action === 'posShipping' && !$actor->can('access_shipping') && !app(BusinessUtil::class)->is_admin($actor)) {
                abort_unless(($actor->can('access_own_shipping') && (int) $sale->created_by === (int) $actor->id) ||
                    ($actor->can('access_commission_agent_shipping') && (int) $sale->commission_agent === (int) $actor->id), 403, 'This shipment is not assigned to you.');
            }
            $sale->setRelation('sell_lines', $sale->sell_lines()->orderBy('id')->lockForUpdate()->get());
            $sale->setRelation('payment_lines', $sale->payment_lines()->orderBy('id')->lockForUpdate()->get());
            abort_unless(hash_equals(OfflinePos::record($sale)['version'], $input['version']), 409, 'This sale changed on the server. Your offline action remains saved.');
            if ($action === 'posReturn') {
                abort_unless($sale->status === 'final', 422, 'Only finalized sales can be returned.');
                abort_unless(hash_equals(self::returnVersion($sale), $input['returnVersion'] ?? ''), 409, 'The existing return or refund payments changed on the server.');
                $this->returnSale($actor, $sale, $input['form']);
            } elseif ($action === 'posShipping') $this->shipping($actor, $sale, $input['form']);
            elseif ($action === 'posInvoice') {
                Validator::make($input['form'], ['token' => 'required|uuid'])->validate();
                if (empty($sale->invoice_token)) {
                    abort_if(Transaction::where('invoice_token', $input['form']['token'])->where('id', '!=', $sale->id)->exists(), 422, 'This invoice token is already in use.');
                    $sale->invoice_token = $input['form']['token']; $sale->save();
                }
                else abort_unless(hash_equals($sale->invoice_token, $input['form']['token']), 409, 'An invoice URL was already created online. Refresh the saved link.');
            } else {
                $form = $this->notification($sale, $input['form']);
                $operation = OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint,
                    'result' => ['accepted' => false, 'state' => 'sending', 'operationId' => $input['operationId']]]);
                return ['notificationClaim' => $operation->id, 'form' => $form, 'saleId' => $sale->id];
            }
            $sale = $sale->fresh(); $result = $this->result($input['operationId'], $sale);
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]);
            return $result;
        }, 3);
        if (!isset($claim['notificationClaim'])) return $claim;
        // Claim is durable before external delivery. An interrupted send is never blindly replayed.
        try {
            return DB::transaction(function () use ($actor, $claim, $input) {
                Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
                $sale = OfflinePos::scope(Transaction::query(), $actor)->whereKey($claim['saleId'])->lockForUpdate()->firstOrFail();
                abort_unless(hash_equals(OfflinePos::record($sale)['version'], $input['version']), 409, 'This sale changed before notification delivery.');
                $original = request(); $nested = Request::create($original->root().'/notification/send', 'POST', $claim['form']);
                $nested->setLaravelSession($original->session()); $nested->setUserResolver(fn () => $actor);
                $output = OfflinePos::invoke($nested, fn () => app(NotificationController::class)->send($nested));
                if (!is_array($output) || empty($output['success'])) throw new \RuntimeException('Notification could not be confirmed. Review delivery online before sending again.');
                $result = $this->result($input['operationId'], $sale->fresh());
                OfflineOperation::whereKey($claim['notificationClaim'])->update(['result' => $result]);
                return $result;
            }, 1); // External delivery must not be retried by a database deadlock handler.
        } catch (\Throwable $error) {
            report($error);
            OfflineOperation::whereKey($claim['notificationClaim'])->update(['result' => ['accepted' => false, 'state' => 'needs_review', 'operationId' => $input['operationId']]]);
            abort(409, 'Notification delivery needs online review. It will not be sent again automatically.');
        }
    }

    private function result(string $operationId, Transaction $sale): array
    {
        $request = request(); $record = OfflinePos::record($sale); $record += self::views($request, $sale);
        try { $record['detail_html'] = OfflinePosData::read($request, SellController::class, 'show', [$sale->id]); } catch (\Throwable $error) { report($error); }
        $stocks = VariationLocationDetails::where('location_id', $sale->location_id)->whereIn('variation_id', $sale->sell_lines->pluck('variation_id'))->get()
            ->map(fn ($stock) => ['id' => $stock->variation_id.':'.$sale->location_id, 'quantity' => (float) $stock->qty_available])->all();
        return ['accepted' => true, 'operationId' => $operationId, 'record' => $record, 'stocks' => $stocks, 'stockVerifiedAt' => now()->getTimestampMs()];
    }

    private function shipping($actor, Transaction $sale, array $form): void
    {
        $rules = ['shipping_details' => 'nullable|string|max:5000', 'shipping_address' => 'nullable|string|max:5000', 'shipping_status' => 'nullable|in:'.implode(',', array_keys(app(TransactionUtil::class)->shipping_statuses())),
            'delivered_to' => 'nullable|string|max:191', 'delivery_person' => 'nullable|integer|min:1', 'shipping_note' => 'nullable|string|max:5000'];
        foreach (range(1, 5) as $i) $rules['shipping_custom_field_'.$i] = 'nullable|string|max:5000';
        $input = Validator::make($form, $rules)->validate();
        if (!empty($input['delivery_person'])) abort_unless(User::where('business_id', $actor->business_id)->whereKey($input['delivery_person'])->exists(), 422, 'Select a delivery person from this business.');
        $before = $sale->replicate(); $sale->update(Arr::except($input, ['shipping_note']));
        app(TransactionUtil::class)->activityLog($sale, 'shipping_edited', $before, ['update_note' => $input['shipping_note'] ?? '']);
    }

    private function returnSale($actor, Transaction $sale, array $form): void
    {
        $input = Validator::make($form, ['products' => 'required|array|min:1|max:200', 'products.*' => 'array:quantity,unit_price_inc_tax,sell_line_id', 'products.*.sell_line_id' => 'required|integer|min:1',
            'products.*.quantity' => 'required', 'transaction_date' => 'required|string|max:100', 'invoice_no' => 'nullable|string|max:191', 'discount_type' => 'nullable|in:fixed,percentage', 'discount_amount' => 'required'])->validate();
        $util = app(TransactionUtil::class); $seen = []; $positive = false; $stockNeeds = [];
        foreach ($input['products'] as &$row) {
            $line = $sale->sell_lines->firstWhere('id', (int) $row['sell_line_id']);
            if (!$line || in_array($line->id, $seen, true)) throw ValidationException::withMessages(['products' => 'Select each original sale line once.']);
            $seen[] = $line->id; $multiplier = (float) ($line->sub_unit?->base_unit_multiplier ?: 1);
            $quantity = $util->num_uf($row['quantity']); $base = $quantity * $multiplier;
            if (!is_finite((float) $quantity) || $quantity < 0 || $base > (float) $line->quantity + 0.000001) throw ValidationException::withMessages(['products' => 'Return quantities must stay within the original sold quantity.']);
            $unit = $line->sub_unit ?: $line->product?->unit;
            if ($unit && !$unit->allow_decimal && floor($quantity) != $quantity) throw ValidationException::withMessages(['products' => 'This return unit requires a whole-number quantity.']);
            if ($line->product?->enable_stock) $stockNeeds[$line->variation_id] = ($stockNeeds[$line->variation_id] ?? 0) + (float) $line->quantity_returned - $base;
            $positive = $positive || $quantity > 0;
            $row['unit_price_inc_tax'] = $util->num_f((float) $line->unit_price_inc_tax * $multiplier, false);
        } unset($row);
        if (count($seen) !== $sale->sell_lines->count()) throw ValidationException::withMessages(['products' => 'The return form is incomplete. Reopen the prepared return form.']);
        ksort($stockNeeds);
        foreach ($stockNeeds as $variation => $needed) {
            $stock = VariationLocationDetails::where('location_id', $sale->location_id)->where('variation_id', $variation)->lockForUpdate()->value('qty_available') ?? 0;
            if ($needed > $stock + 0.000001) throw ValidationException::withMessages(['products' => 'Current stock is insufficient to reduce this return.']);
        }
        if (!$positive) throw ValidationException::withMessages(['products' => 'Enter at least one return quantity.']);
        $input['discount_type'] = $input['discount_type'] ?? 'fixed';
        $discount = $util->num_uf($input['discount_amount']);
        if (!is_finite((float) $discount) || $discount < 0 || ($input['discount_type'] === 'percentage' && $discount > 100)) throw ValidationException::withMessages(['discount_amount' => 'Enter a valid return discount.']);
        $subtotal = array_reduce($input['products'], fn ($total, $row) => $total + $util->num_uf($row['quantity']) * $util->num_uf($row['unit_price_inc_tax']), 0);
        if ($input['discount_type'] === 'fixed' && $discount > $subtotal + 0.000001) throw ValidationException::withMessages(['discount_amount' => 'The return discount cannot exceed its subtotal.']);
        $input['transaction_id'] = $sale->id; $input['tax_id'] = $sale->tax_id;
        $util->addSellReturn($input, $actor->business_id, $actor->id);
    }

    private function notification(Transaction $sale, array $form): array
    {
        $input = Validator::make($form, ['to_email' => 'nullable|string|max:2000', 'cc' => 'nullable|string|max:2000', 'bcc' => 'nullable|string|max:2000', 'subject' => 'nullable|string|max:1000',
            'email_body' => 'nullable|string|max:200000', 'sms_body' => 'nullable|string|max:10000', 'mobile_number' => 'nullable|string|max:1000', 'whatsapp_text' => 'nullable|string|max:10000',
            'notification_type' => 'required|array|min:1|max:2', 'notification_type.*' => 'required|in:email,sms', 'attach_pdf' => 'sometimes|boolean'])->validate();
        if (in_array('email', $input['notification_type'])) {
            $emails = array_map('trim', explode(',', $input['to_email'] ?? ''));
            foreach ($emails as $email) if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['to_email' => 'Enter valid notification recipients.']);
        }
        if (in_array('sms', $input['notification_type']) && empty($input['mobile_number'])) throw ValidationException::withMessages(['mobile_number' => 'Enter an SMS recipient.']);
        return array_merge(['to_email' => '', 'subject' => '', 'email_body' => '', 'mobile_number' => '', 'sms_body' => '', 'cc' => '', 'bcc' => '', 'whatsapp_text' => ''], $input,
            ['transaction_id' => $sale->id, 'template_for' => 'new_sale']);
    }
}
