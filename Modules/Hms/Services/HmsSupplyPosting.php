<?php
namespace Modules\Hms\Services;

use App\{Business, Transaction, Variation};
use App\Services\OfflineStockAdjustments;
use App\Utils\{ProductUtil, TransactionUtil, ModuleUtil};

class HmsSupplyPosting
{
    // Runs within the caller's transaction and shares its business/stock locks.
    public function post($actor, $item, float $quantity, $lotId, string $reference, string $reason): int
    {
        abort_unless($actor->can('purchase.create') && in_array('stock_adjustment', session('business.enabled_modules', [])), 403);
        abort_unless(app(ModuleUtil::class)->isSubscribed($actor->business_id), 403);
        $variation = Variation::with('product')->findOrFail($item->variation_id);
        $util = app(ProductUtil::class);
        $price = (float)$variation->dpp_inc_tax;
        app(OfflineStockAdjustments::class)->validateForm($actor, [
            'location_id' => $item->location_id, 'transaction_date' => now()->toDateTimeString(), 'adjustment_type' => 'abnormal',
            'ref_no' => $reference, 'additional_notes' => $reason, 'total_amount_recovered' => '0',
            'products' => [['product_id' => $variation->product_id, 'variation_id' => $variation->id, 'quantity' => number_format($quantity, 4, session('currency.decimal_separator', '.'), ''), 'unit_price' => number_format($price, 4, session('currency.decimal_separator', '.'), ''), 'lot_no_line_id' => $lotId]],
        ]);
        $transaction = Transaction::create(['business_id' => $actor->business_id, 'location_id' => $item->location_id, 'type' => 'stock_adjustment', 'created_by' => $actor->id,
            'transaction_date' => now(), 'adjustment_type' => 'abnormal', 'ref_no' => $reference, 'additional_notes' => $reason, 'total_amount_recovered' => 0, 'final_total' => $quantity * $price]);
        $transaction->stock_adjustment_lines()->create(['product_id' => $variation->product_id, 'variation_id' => $variation->id, 'quantity' => $quantity, 'unit_price' => $price, 'lot_no_line_id' => $lotId]);
        $util->decreaseProductQuantity($variation->product_id, $variation->id, $item->location_id, $quantity);
        $business = Business::findOrFail($actor->business_id);
        app(TransactionUtil::class)->mapPurchaseSell(['id' => $business->id, 'location_id' => $item->location_id, 'accounting_method' => $business->accounting_method, 'pos_settings' => ['allow_overselling' => false]], $transaction->stock_adjustment_lines, 'stock_adjustment');
        event(new \App\Events\StockAdjustmentCreatedOrModified($transaction, 'added'));
        app(TransactionUtil::class)->activityLog($transaction, 'added', null, [], false);
        return $transaction->id;
    }
}
