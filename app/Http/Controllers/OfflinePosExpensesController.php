<?php

namespace App\Http\Controllers;

use App\{Business, BusinessLocation, CashRegister, OfflineOperation};
use App\Services\OfflinePos;
use App\Utils\{CashRegisterUtil, ModuleUtil, TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfflinePosExpensesController extends Controller
{
    public function closeRegister(Request $request, TransactionUtil $transactions, ModuleUtil $modules)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && $actor->can('close_cash_register') &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => 'required|in:posRegister.close', 'registerId' => 'required|integer|min:1',
            'form' => 'required|array:closing_amount,total_card_slips,total_cheques,closing_note,user_id,denominations', 'form.closing_amount' => 'required',
            'form.total_card_slips' => 'nullable|integer|min:0', 'form.total_cheques' => 'nullable|integer|min:0', 'form.closing_note' => 'nullable|string|max:5000',
            'form.denominations' => 'sometimes|array|max:50', 'form.denominations.*' => 'nullable|integer|min:0']);
        $result = DB::transaction(function () use ($actor, $input, $transactions, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409); return $previous->result; }
            abort_if($modules->notAllowedInDemo(), 403); abort_unless($modules->isSubscribed($actor->business_id), 403);
            $register = CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->whereKey($input['registerId'])->lockForUpdate()->first();
            abort_unless($register, 409, 'The original register has already been closed. Review this request online.');
            $form = $input['form']; $closing = $transactions->num_uf($form['closing_amount']);
            if (!is_finite((float) $closing) || $closing < 0 || $closing > 999999999) throw ValidationException::withMessages(['closing_amount' => 'Enter a valid closing amount.']);
            if (!empty($form['user_id'])) abort_unless((int) $form['user_id'] === (int) $actor->id, 403);
            $register->update(['closing_amount' => $closing, 'total_card_slips' => $form['total_card_slips'] ?? 0, 'total_cheques' => $form['total_cheques'] ?? 0,
                'closing_note' => $form['closing_note'] ?? null, 'closed_at' => now(), 'status' => 'close', 'denominations' => empty($form['denominations']) ? null : json_encode($form['denominations'])]);
            $ids = DB::table('cash_register_transactions')->where('cash_register_id', $register->id)->whereNotNull('transaction_id')->pluck('transaction_id');
            \App\Transaction::where('business_id', $actor->business_id)->whereIn('id', $ids)->where('is_suspend', 1)->update(['is_suspend' => 0, 'status' => 'final']);
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => ['id' => $register->id, 'closed' => true]];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]);
            return $result;
        }, 3);
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
    public function synchronize(Request $request, TransactionUtil $transactions, CashRegisterUtil $registers, ModuleUtil $modules)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && $actor->can('expense.add') &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => 'required|in:posExpense.create', 'registerId' => 'required|integer|min:1',
            'form' => 'required|array:location_id,expense_category_id,ref_no,transaction_date,expense_for,tax_id,tax_calculation_amount,final_total,additional_notes,payment,contact_id',
            'form.location_id' => 'required|integer|min:1', 'form.final_total' => 'required', 'form.transaction_date' => 'required|string|max:100',
            'form.ref_no' => 'nullable|string|max:191', 'form.additional_notes' => 'nullable|string|max:5000', 'form.payment' => 'sometimes|array|max:30',
            'form.payment.*' => 'array:amount,method,account_id,note,paid_on,transaction_no,transaction_no_1,transaction_no_2,transaction_no_3,transaction_no_4,transaction_no_5,transaction_no_6,transaction_no_7,card_type,card_transaction_number,cheque_number,bank_account_number,card_number,card_security,card_month,card_year,card_holder_name,denominations',
            'form.payment.*.denominations' => 'sometimes|array|max:50', 'form.payment.*.denominations.*' => 'nullable|integer|min:0',
            'form.payment.*.method' => 'required|string', 'form.payment.*.amount' => 'required']);
        $result = DB::transaction(function () use ($request, $actor, $input, $transactions, $registers, $modules) {
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
            $previous = OfflineOperation::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('operation_id', $input['operationId'])->first();
            if ($previous) { abort_unless(hash_equals($previous->fingerprint, $fingerprint), 409); return $previous->result; }
            abort_if($modules->notAllowedInDemo(), 403); abort_unless($modules->isSubscribed($actor->business_id), 403);
            $register = CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->whereKey($input['registerId'])->lockForUpdate()->first();
            abort_unless($register, 409, 'The original register is closed. The expense remains saved for review.');
            abort_unless((int) CashRegister::where('business_id', $actor->business_id)->where('user_id', $actor->id)->where('status', 'open')->orderBy('id')->value('id') === (int) $register->id, 409, 'The active register changed.');
            $form = $input['form']; $location = (int) $form['location_id'];
            abort_unless(BusinessLocation::where('business_id', $actor->business_id)->active()->whereKey($location)->exists() &&
                ($actor->permitted_locations() === 'all' || in_array($location, $actor->permitted_locations())), 403);
            abort_if($register->location_id && (int) $register->location_id !== $location, 409, 'Select the original register location.');
            foreach (['expense_category_id' => 'expense_categories', 'expense_for' => 'users', 'tax_id' => 'tax_rates', 'contact_id' => 'contacts'] as $field => $table) {
                if (!empty($form[$field])) abort_unless(DB::table($table)->where('business_id', $actor->business_id)->where('id', $form[$field])->exists(), 422, 'Select an available expense option.');
            }
            $amount = fn ($value) => $transactions->num_uf($value);
            $total = $amount($form['final_total']);
            if (!is_finite((float) $total) || $total <= 0 || $total > 999999999) throw ValidationException::withMessages(['final_total' => 'Enter a positive expense amount.']);
            $paid = 0;
            foreach ($form['payment'] ?? [] as $payment) {
                $value = $amount($payment['amount']);
                if (!is_finite((float) $value) || $value < 0 || $value > 999999999) throw ValidationException::withMessages(['payment' => 'Enter valid payment amounts.']);
                $paid += $value;
                abort_unless($payment['method'] !== 'advance' && array_key_exists($payment['method'], $transactions->payment_types($location, false, $actor->business_id)), 422, 'Select an available payment method.');
                foreach (['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name'] as $secret) if (!empty($payment[$secret])) throw ValidationException::withMessages(['payment' => 'Card credentials must be entered online.']);
                if (!empty($payment['account_id'])) abort_unless(DB::table('accounts')->where('business_id', $actor->business_id)->where('id', $payment['account_id'])->exists(), 422);
            }
            if ($paid > $total + 0.0001) throw ValidationException::withMessages(['payment' => 'Expense payments cannot exceed the expense amount.']);
            $nested = Request::create($request->root().'/expenses', 'POST', $form);
            $nested->setLaravelSession($request->session()); $nested->setUserResolver(fn () => $actor); $nested->headers->set('X-Requested-With', 'XMLHttpRequest');
            $expense = OfflinePos::invoke($nested, function () use ($nested, $actor, $transactions, $registers, $form) {
                $expense = $transactions->createExpense($nested, $actor->business_id, $actor->id);
                $registers->addSellPayments($expense, $form['payment'] ?? []);
                $transactions->activityLog($expense, 'added');
                event(new \App\Events\ExpenseCreatedOrModified($expense));
                return $expense;
            });
            $result = ['accepted' => true, 'operationId' => $input['operationId'], 'record' => ['id' => $expense->id, 'ref_no' => $expense->ref_no]];
            OfflineOperation::create(['business_id' => $actor->business_id, 'user_id' => $actor->id, 'operation_id' => $input['operationId'], 'fingerprint' => $fingerprint, 'result' => $result]);
            return $result;
        }, 3);
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
