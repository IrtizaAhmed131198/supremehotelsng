<?php
namespace App\Services;

use App\Transaction;
use App\Http\Controllers\SellController;
use Illuminate\Http\Request;

class OfflineDrafts
{
    public static function permissions($actor): array
    {
        return ['view' => $actor->can('draft.view_all') || $actor->can('draft.view_own'), 'delete' => $actor->can('draft.delete')];
    }

    public static function scope($query, $actor)
    {
        $query->where('transactions.business_id', $actor->business_id)->where('transactions.type', 'sell')->where('transactions.status', 'draft');
        if (!$actor->can('draft.view_all')) $query->where('transactions.created_by', $actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('transactions.location_id', $actor->permitted_locations());
        return $query;
    }

    public static function record(Request $request, Transaction $sale): array
    {
        $record = OfflinePos::record($sale);
        $record['created_by'] = $sale->created_by;
        $record['added_by'] = \App\User::where('business_id', $sale->business_id)->find($sale->created_by)?->user_full_name;
        $record['total_items'] = $sale->sell_lines->whereNull('parent_sell_line_id')->count();
        $record['detail_html'] = OfflinePosData::read($request, SellController::class, 'show', [$sale->id]);
        $record['action'] = SellController::offlineDraftActions($sale);
        return $record;
    }

    public static function batch(Request $request, int $start): array
    {
        $actor = $request->user();
        abort_unless(self::permissions($actor)['view'], 403);
        $query = self::scope(Transaction::query(), $actor);
        $count = (clone $query)->count();
        $rows = [];
        foreach ($query->orderBy('id')->offset($start)->limit(10)->get() as $sale) $rows[] = ['offline_meta' => self::record($request, $sale)];
        return ['data' => $rows, 'recordsFiltered' => $count];
    }

    public static function templates($actor): array
    {
        $sale = new Transaction(['type' => 'sell', 'status' => 'draft', 'is_direct_sale' => 1]);
        $sale->id = 987654321;
        return ['permissions' => self::permissions($actor), 'detail' => OfflineSalesOrders::emptyDetail($actor, 'sell', 'draft'),
            'actions' => str_replace('987654321', '__SO_ID__', SellController::offlineDraftActions($sale)),
            'statuses' => ['draft' => __('sale.draft')], 'allowedLocations' => $actor->permitted_locations()];
    }
}
