@if(($sale_type ?? $transaction->type ?? '') === 'sales_order')
<script type="application/json" id="offline_sales_order_config">@json(\App\Services\OfflinePosData::config(auth()->user(), isset($walk_in_customer) ? (array) $walk_in_customer : null) + ['salesOrderPermissions' => \App\Services\OfflineSalesOrders::permissions(auth()->user())])</script>
@if(isset($transaction))
<script type="application/json" id="offline_sales_order_record">@json(\App\Services\OfflineSalesOrders::record($transaction))</script>
@endif
@endif
