<?php

namespace App\Services;

use App\{Account, Business, Transaction, TransactionPayment};
use App\Events\TransactionPaymentAdded;
use App\Utils\{ModuleUtil, TransactionUtil};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** A stay groups existing transactions; charges are never copied into the booking. */
class GuestFolio
{
    public function __construct(private TransactionUtil $transactions, private ModuleUtil $modules) {}

    public static function installed(): bool
    {
        return Schema::hasColumn('transactions', 'hms_booking_id') && Schema::hasTable('hms_folio_receipts');
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['guest_account' => $message]);
    }

    public function authorize($actor, bool $payment = false): void
    {
        abort_unless($this->modules->hasThePermissionInSubscription($actor->business_id, 'hms_module'), 403);
        abort_unless($actor->can('sell.create') || $actor->can('sell.view') || $actor->can('hms.reciept_booking') ||
            $actor->can('hms.edit_booking') || $actor->can('hms.add_booking_payment'), 403);
        if ($payment) abort_unless($actor->can('hms.add_booking_payment'), 403, 'Booking payment permission is required.');
    }

    public function booking($actor, int $id, bool $lock = false): Transaction
    {
        $query = Transaction::where('business_id', $actor->business_id)->where('type', 'hms_booking');
        if ($lock) $query->lockForUpdate();
        return $query->findOrFail($id);
    }

    public function hasOrders(Transaction $booking): bool
    {
        return self::installed() && Transaction::where('business_id', $booking->business_id)->where('hms_booking_id', $booking->id)->exists();
    }

    public function guardOrderDeletion($actor, Transaction $sale): void
    {
        if (!$sale->hms_booking_id) return;
        Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
        $booking = $this->booking($actor, (int) $sale->hms_booking_id, true);
        if ($booking->check_out) $this->invalid('A checked-out guest order cannot be deleted. Use the authorized return/refund workflow.');
    }

    /** Must be called inside the sale transaction, before the sale engine changes an existing order. */
    public function link($actor, array $input, ?Transaction $existing = null): array
    {
        $bookingId = $input['hms_booking_id'] ?? $existing?->hms_booking_id;
        if (empty($bookingId) && empty($existing?->hms_booking_id)) return [];
        abort_unless(self::installed(), 422, 'Install the guest billing migration first.');
        $this->authorize($actor);
        if ($existing?->hms_booking_id && (int) $bookingId !== (int) $existing->hms_booking_id) {
            $this->invalid('An existing guest order must keep its original stay.');
        }
        Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
        $booking = $this->booking($actor, (int) $bookingId, true);
        if ($booking->status !== 'confirmed' || !$booking->check_in || $booking->check_out) {
            $this->invalid('Select a currently checked-in guest. This stay is no longer open.');
        }
        if ((int) $booking->contact_id !== (int) ($input['contact_id'] ?? 0)) {
            $this->invalid('The selected customer does not match the guest booking.');
        }
        if ($existing?->hms_booking_id) {
            $existing = $existing->fresh();
            $version = OfflinePos::record($existing)['version'];
            if (empty($input['guest_sale_version']) || !hash_equals($version, $input['guest_sale_version'])) {
                $this->invalid('This guest order or its payments changed. Reload the order before editing it.');
            }
        }
        // Historical room assignment remains attached when the guest later changes room.
        if ($existing?->hms_booking_id) return $existing->only(['hms_booking_id', 'hms_room_id', 'hms_room_number']);
        $room = DB::table('hms_booking_lines as lines')->join('hms_rooms as rooms', 'rooms.id', '=', 'lines.hms_room_id')
            ->where('lines.transaction_id', $booking->id)->where('rooms.id', $input['hms_room_id'] ?? 0)
            ->select('rooms.id', 'rooms.room_number')->first();
        if (!$room) $this->invalid('Select a room assigned to this booking.');
        return ['hms_booking_id' => $booking->id, 'hms_room_id' => $room->id, 'hms_room_number' => $room->room_number];
    }

    public function summary(Transaction $booking, bool $lock = false): array
    {
        $query = Transaction::where('business_id', $booking->business_id)->where(function ($query) use ($booking) {
            $query->where('id', $booking->id)->orWhere(function ($query) use ($booking) {
                $query->where('hms_booking_id', $booking->id)->where('type', 'sell')->where('status', 'final')->where('is_suspend', 0);
            });
        })->orderBy('id');
        if ($lock) $query->lockForUpdate();
        $charges = $query->with(['location', 'sell_lines.product'])->get();
        $returns = Transaction::where('business_id', $booking->business_id)->where('type', 'sell_return')
            ->whereIn('return_parent_id', $charges->where('type', 'sell')->pluck('id'))->orderBy('id');
        if ($lock) $returns->lockForUpdate();
        $returns = $returns->get();
        $all = $charges->concat($returns);
        $payments = TransactionPayment::whereIn('transaction_id', $all->pluck('id'))->orderBy('id');
        if ($lock) $payments->lockForUpdate();
        $payments = $payments->get();
        $rows = []; $total = 0; $paid = 0; $due = 0; $credit = 0;
        foreach ($charges as $charge) {
            $chargeReturns = $returns->where('return_parent_id', $charge->id);
            $gross = (float) $charge->final_total - (float) $chargeReturns->sum('final_total');
            $netPaid = $payments->where('transaction_id', $charge->id)->sum(fn ($p) => $p->is_return ? -(float) $p->amount : (float) $p->amount);
            foreach ($chargeReturns as $return) {
                $netPaid -= $payments->where('transaction_id', $return->id)->sum(fn ($p) => $p->is_return ? -(float) $p->amount : (float) $p->amount);
            }
            $balance = round($gross - $netPaid, 4);
            $rows[] = ['transaction' => $charge, 'total' => $gross, 'paid' => $netPaid, 'due' => max(0, $balance), 'credit' => max(0, -$balance)];
            $total += $gross; $paid += $netPaid; $due += max(0, $balance); $credit += max(0, -$balance);
        }
        $pending = Transaction::where('business_id', $booking->business_id)->where('hms_booking_id', $booking->id)
            ->where('type', 'sell')->where(fn ($q) => $q->where('status', '!=', 'final')->orWhere('is_suspend', 1))->exists();
        $version = hash('sha256', json_encode([$all->map->getAttributes()->all(), $payments->map->getAttributes()->all(), $pending]));
        return ['booking' => $booking, 'rows' => $rows, 'total' => $total, 'paid' => $paid, 'due' => round($due, 4),
            'credit' => round($credit, 4), 'pending_orders' => $pending, 'version' => $version];
    }

    public function methods(array $folio): array
    {
        $methods = null;
        foreach ($folio['rows'] as $row) {
            if ($row['due'] <= 0) continue;
            $available = $this->transactions->payment_types($row['transaction']->location_id, false, $folio['booking']->business_id);
            unset($available['advance']);
            $methods = $methods === null ? $available : array_intersect_key($methods, $available);
        }
        return $methods ?? $this->transactions->payment_types(null, false, $folio['booking']->business_id);
    }

    /** Share the folio lock with the ordinary Add Payment action to prevent concurrent overpayment. */
    public function guardPayment($actor, Transaction $transaction, float $amount): void
    {
        $bookingId = $transaction->type === 'hms_booking' ? $transaction->id : $transaction->hms_booking_id;
        if (!$bookingId || !self::installed()) return;
        Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
        $booking = $this->booking($actor, (int) $bookingId, true);
        $folio = $this->summary($booking, true);
        $row = collect($folio['rows'])->first(fn ($r) => $r['transaction']->id === $transaction->id);
        if (!$row || !is_finite($amount) || $amount <= 0 || $amount > $row['due'] + 0.0001) {
            $this->invalid('This charge changed or is already settled. Reload the guest account before taking payment.');
        }
    }

    /** Append standard payment records with events; never replace an order's existing payments. */
    public function settle($actor, int $bookingId, array $input, ?string $checkoutAt = null): array
    {
        $this->authorize($actor, true);
        if ($checkoutAt) abort_unless($actor->can('hms.edit_booking'), 403, 'Booking edit permission is required for checkout.');
        return DB::transaction(function () use ($actor, $bookingId, $input, $checkoutAt) {
            // Offline writes already take this lock before locking their sale rows.
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();
            $booking = $this->booking($actor, $bookingId, true);
            $fingerprint = hash('sha256', json_encode([$bookingId, $actor->id, $input, $checkoutAt]));
            $receipt = DB::table('hms_folio_receipts')->where('business_id', $actor->business_id)->where('operation_id', $input['operation_id'])->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $fingerprint), 409, 'This payment reference was already used.');
                return json_decode($receipt->result, true);
            }
            if ($booking->status !== 'confirmed' || !$booking->check_in || $booking->check_out) $this->invalid('This stay is not open for payment or checkout.');
            $folio = $this->summary($booking, true);
            if (!hash_equals($folio['version'], $input['version'])) $this->invalid('The guest bill changed. Reload it before taking payment.');
            if ($folio['credit'] > 0.0001) $this->invalid('Resolve the overpayment or outstanding return refund before settling this guest bill.');
            $amount = round((float) $input['amount'], 4);
            if (!is_finite($amount) || $amount < 0 || $amount > $folio['due'] + 0.0001) $this->invalid('Payment must be between zero and the current outstanding balance.');
            if ($checkoutAt && ($folio['pending_orders'] || $amount + 0.0001 < $folio['due'])) {
                $this->invalid('Finalize or delete pending guest orders and settle the full outstanding balance before checkout.');
            }
            if ($amount > 0) {
                if (collect($folio['rows'])->contains(fn ($r) => $r['due'] > 0 && $r['transaction']->type === 'sell')) {
                    abort_unless($actor->can('sell.payments'), 403, 'POS payment permission is required to settle guest orders.');
                }
                if (!array_key_exists($input['method'], $this->methods($folio))) $this->invalid('Select a payment method available for every outstanding charge.');
                if (!empty($input['account_id']) && !Account::where('business_id', $actor->business_id)->where('is_closed', 0)->whereKey($input['account_id'])->exists()) {
                    $this->invalid('Select an open payment account belonging to this business.');
                }
            }
            $remaining = $amount;
            foreach ($folio['rows'] as $row) {
                $allocation = min($remaining, $row['due']);
                if ($allocation <= 0) continue;
                $transaction = $row['transaction'];
                $count = $this->transactions->setAndGetReferenceCount('sell_payment', $actor->business_id);
                $data = ['business_id' => $actor->business_id, 'transaction_id' => $transaction->id, 'amount' => $allocation,
                    'method' => $input['method'], 'is_return' => 0, 'paid_on' => now(), 'created_by' => $actor->id,
                    'payment_for' => $booking->contact_id, 'account_id' => $input['account_id'] ?? null,
                    'payment_ref_no' => $this->transactions->generateReferenceNumber('sell_payment', $count, $actor->business_id),
                    'note' => $input['note'] ?? null];
                app(\Modules\Hms\Services\PoolNativeBilling::class)->folioPayment($actor, $transaction, function () use ($data, $transaction) {
                    $payment = TransactionPayment::create($data);
                    event(new TransactionPaymentAdded($payment, $data + ['transaction_type' => $transaction->type]));
                    $this->transactions->updatePaymentStatus($transaction->id);
                });
                $remaining = round($remaining - $allocation, 4);
            }
            if ($checkoutAt) {
                $booking->check_out = $checkoutAt; $booking->save();
                app(\Modules\Hms\Services\HousekeepingStayService::class)->checkout($actor, $booking);
            }
            $result = ['success' => true, 'msg' => $checkoutAt ? 'Guest bill settled and checkout completed.' : 'Guest payment saved.', 'booking_id' => $booking->id];
            DB::table('hms_folio_receipts')->insert(['business_id' => $actor->business_id, 'booking_id' => $booking->id,
                'operation_id' => $input['operation_id'], 'fingerprint' => $fingerprint, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now()]);
            return $result;
        });
    }
}
