<?php
namespace App\Services;

use App\{Transaction, User};
use App\Http\Controllers\{SellController, SellPosController};
use Illuminate\Http\Request;

class OfflineQuotations
{
    public static function permissions($actor): array
    {
        return ['view' => $actor->can('quotation.view_all') || $actor->can('quotation.view_own'),
            'update' => $actor->can('quotation.update') && ($actor->can('direct_sell.update') || $actor->can('sell.update')) && ($actor->can('direct_sell.access') || $actor->can('sell.update')),
            'delete' => $actor->can('quotation.delete'), 'convert' => $actor->can('sell.create') || $actor->can('direct_sell.access')];
    }
    public static function scope($query, $actor)
    {
        $query->where('transactions.business_id', $actor->business_id)->where('transactions.type', 'sell')->where('transactions.status', 'draft')->where('transactions.sub_status', 'quotation');
        if (!$actor->can('quotation.view_all')) $query->where('transactions.created_by', $actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('transactions.location_id', $actor->permitted_locations());
        return $query;
    }
    public static function record(Request $request, Transaction $sale): array
    {
        $record = OfflineDrafts::record($request, $sale);
        $record['is_direct_sale'] = (int) $sale->is_direct_sale;
        $record['line_views'] = [];
        foreach ($sale->sell_lines as $line) {
            if ($line->product && $line->variations) $record['line_views'][$line->id] = ['detail_row' => OfflineSalesOrders::productDetail($line->product, $line->variations, 'sell')];
        }
        if (self::permissions($request->user())['update'] && $request->user()->can($sale->is_direct_sale ? 'direct_sell.update' : 'sell.update') && app(\App\Utils\TransactionUtil::class)->canBeEdited($sale->id, session('business.transaction_edit_days')) && !app(\App\Utils\TransactionUtil::class)->isReturnExist($sale->id)) {
            $html = OfflinePosData::read($request, $sale->is_direct_sale ? SellController::class : SellPosController::class, 'edit', [$sale->id]);
            if (is_string($html)) $record['edit_html'] = $html;
        }
        return $record;
    }
    public static function batch(Request $request, int $start): array
    {
        abort_unless(self::permissions($request->user())['view'], 403);
        $query = self::scope(Transaction::query(), $request->user()); $count = (clone $query)->count(); $rows = [];
        foreach ($query->orderBy('id')->offset($start)->limit(10)->get() as $sale) $rows[] = ['offline_meta' => self::record($request, $sale)];
        return ['data' => $rows, 'recordsFiltered' => $count];
    }
    public static function templates($actor): array
    {
        $sale = new Transaction(['type' => 'sell', 'status' => 'draft', 'sub_status' => 'quotation', 'is_direct_sale' => 1]); $sale->id = 987654321;
        return ['permissions' => self::permissions($actor), 'actions' => str_replace('987654321', '__SO_ID__', SellController::offlineDraftActions($sale)),
            'detail' => OfflineSalesOrders::emptyDetail($actor, 'sell', 'draft'), 'statuses' => ['draft' => __('lang_v1.quotation')],
            'allowedLocations' => $actor->permitted_locations()];
    }
}
