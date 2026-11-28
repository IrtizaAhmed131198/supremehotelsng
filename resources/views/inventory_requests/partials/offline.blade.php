@php
    $offlineInventoryConfig = ['permissions' => [], 'locations' => \App\BusinessLocation::forDropdown(auth()->user()->business_id), 'allowedLocations' => auth()->user()->permitted_locations(), 'requester' => auth()->user()->user_full_name];
    foreach (['view', 'create', 'approve', 'accept', 'update', 'delete'] as $action) $offlineInventoryConfig['permissions'][$action] = auth()->user()->can('inventory_request.'.$action);
@endphp
<script type="application/json" id="offline_inventory_config">{!! json_encode($offlineInventoryConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@if(isset($inventoryRequest) && $inventoryRequest->exists)
<script type="application/json" id="offline_inventory_record">{!! json_encode(\App\Services\OfflineInventoryRequests::record($inventoryRequest), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endif
