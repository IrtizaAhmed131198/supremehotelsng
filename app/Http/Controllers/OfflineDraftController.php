<?php
namespace App\Http\Controllers;

use App\{Business, OfflineOperation, Transaction};
use App\Services\{OfflinePos, OfflineDrafts, OfflineQuotations};
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfflineDraftController extends Controller
{
    public function synchronize(Request $request, OfflinePos $pos)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => 'required|in:draft.create,draft.delete,quotation.create,quotation.update,quotation.delete,quotation.convert', 'form' => 'required_if:type,draft.create,quotation.create,quotation.update|array|max:200', 'targetId' => 'required_unless:type,draft.create,quotation.create|integer|min:1', 'version' => 'required_unless:type,draft.create,quotation.create|string|regex:/^[a-f0-9]{64}$/', 'convertToProforma' => 'sometimes|boolean']);
        $action = explode('.', $input['type'])[1];
        $quotation = str_starts_with($input['type'], 'quotation.');
        abort_if(!empty($input['convertToProforma']) && (!$quotation || !in_array($action, ['create', 'update']) || !OfflineQuotations::permissions($actor)['convert']), 403);
        abort_unless($action === 'create' ? $actor->can('direct_sell.access') : ($quotation ? (OfflineQuotations::permissions($actor)['view'] && (OfflineQuotations::permissions($actor)[$action] ?? false)) : (OfflineDrafts::permissions($actor)['view'] && $actor->can('draft.delete'))), 403);
        return response()->json(DB::transaction(function () use ($actor, $input, $request, $pos, $action, $quotation) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $old = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($old) { abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, 'This operation belongs to different data.'); return $old->result; }
            $modules = app(ModuleUtil::class); abort_if($modules->notAllowedInDemo(), 403); abort_unless($modules->isSubscribed($actor->business_id), 403);
            $existing = null;
            if ($quotation && $action !== 'create') {
                $existing = OfflineQuotations::scope(Transaction::query(), $actor)->lockForUpdate()->findOrFail($input['targetId']);
                $existing->setRelation('sell_lines', $existing->sell_lines()->orderBy('id')->lockForUpdate()->get());
                abort_unless(hash_equals(OfflinePos::record($existing)['version'], $input['version']), 409, 'This quotation changed on the server. Your offline action remains saved.');
                abort_if($existing->payment_lines->contains(fn ($payment) => (float) $payment->amount != 0), 409, 'This quotation has payments. Review it online.');
                abort_if(app(\App\Utils\TransactionUtil::class)->isReturnExist($existing->id), 409, 'This quotation has a return. Review it online.');
            }
            if ($action === 'convert') {
                $result = \App\Services\OfflinePosData::read($request, SellPosController::class, 'convertToProforma', [$existing->id]);
                abort_unless(!empty($result['success']), 409, $result['msg'] ?? 'Conversion failed.');
                $output = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => OfflinePos::record($existing->fresh())];
                OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $output]);
                return $output;
            }
            if ($action === 'delete') {
                $sale = $existing ?: OfflineDrafts::scope(Transaction::query(), $actor)->lockForUpdate()->findOrFail($input['targetId']);
                $sale->setRelation('sell_lines', $sale->sell_lines()->orderBy('id')->lockForUpdate()->get());
                abort_unless(hash_equals(OfflinePos::record($sale)['version'], $input['version']), 409, 'This draft changed on the server. Refresh it online before deleting.');
                abort_if(!$quotation && $sale->sub_status === 'quotation', 409, 'Delete quotations online with quotation permissions.');
                abort_if($sale->payment_lines->contains(fn ($payment) => (float) $payment->amount != 0), 409, 'This draft has payments. Review it online.');
                $result = app(\App\Utils\TransactionUtil::class)->deleteSale($actor->business_id, $sale->id);
                abort_unless(!empty($result['success']), 409, $result['msg'] ?? 'Draft could not be deleted.');
                $output = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => ['id' => $sale->id, 'deleted' => true]];
                OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $output]);
                return $output;
            }
            $form = $input['form'];
            $status = $quotation ? 'quotation' : 'draft';
            if ($existing) {
                abort_unless($actor->can($existing->is_direct_sale ? 'direct_sell.update' : 'sell.update') && app(\App\Utils\TransactionUtil::class)->canBeEdited($existing->id, session('business.transaction_edit_days')), 409, 'This quotation cannot be edited offline.');
            }
            validator($form, ['status' => 'required|in:'.$status, 'type' => 'nullable|in:sell'])->validate();
            foreach ($form['payment'] ?? [] as $payment) foreach (['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name'] as $secret) abort_if(!empty($payment[$secret]), 422, 'Card credentials cannot be saved offline.');
            unset($form['is_direct_sale'], $form['payment']);
            $form = $pos->validateForm($actor, $form, $existing, $quotation && $existing !== null);
            $form['is_direct_sale'] = $existing ? (int) $existing->is_direct_sale : 1; $form['is_credit_sale'] = 1; $form['status'] = $status; $form['type'] = 'sell';
            $form['sub_status'] = $status === 'quotation' ? 'quotation' : null;
            $nested = Request::create($request->root().'/pos'.($existing ? '/'.$existing->id : ''), $existing ? 'PUT' : 'POST', $form, $request->cookies->all(), [], $request->server->all());
            $nested->setLaravelSession($request->session()); $nested->setUserResolver(fn () => $actor);
            $nested->headers->set('Content-Type', 'application/x-www-form-urlencoded'); $nested->headers->set('X-Requested-With', 'XMLHttpRequest'); $nested->attributes->set('offline_pos_sync', true);
            $result = OfflinePos::invoke($nested, fn () => $existing ? app(SellPosController::class)->update($nested, $existing->id) : app(SellPosController::class)->store($nested));
            abort_unless(is_array($result) && !empty($result['success']), 422, is_array($result) ? ($result['msg'] ?? 'Draft save failed.') : 'Verify draft settings online.');
            $sale = Transaction::where('business_id', $actor->business_id)->where('type', 'sell')->where('status', 'draft')->where('is_direct_sale', $existing ? (int) $existing->is_direct_sale : 1)->findOrFail($existing?->id ?: $nested->attributes->get('offline_pos_transaction_id'));
            abort_unless($status === 'quotation' ? $sale->sub_status === 'quotation' && $sale->is_quotation : $sale->sub_status !== 'quotation', 409, 'The saved document type does not match this operation.');
            if (!empty($input['convertToProforma'])) {
                $converted = \App\Services\OfflinePosData::read($request, SellPosController::class, 'convertToProforma', [$sale->id]);
                abort_unless(!empty($converted['success']), 409, 'Quotation conversion failed.');
                $sale = $sale->fresh();
            }
            $output = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => OfflinePos::record($sale)];
            if ($quotation ? OfflineQuotations::permissions($actor)['view'] : OfflineDrafts::permissions($actor)['view']) {
                try { $output['record'] = $quotation ? OfflineQuotations::record($request, $sale) : OfflineDrafts::record($request, $sale); }
                catch (\Throwable $e) { report($e); }
            }
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $output]);
            return $output;
        }, 3))->header('Cache-Control', 'private, no-store');
    }
}
