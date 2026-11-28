<script type="application/json" id="offline_pos_config">{!! json_encode(\App\Services\OfflinePosData::config(auth()->user(), isset($transaction) && $transaction->exists ? $transaction->contact?->toArray() : ($walk_in_customer ?? null)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@include('inventory_requests.partials.offline')
@if(isset($transaction) && $transaction->exists)
<script type="application/json" id="offline_pos_record">{!! json_encode(\App\Services\OfflinePos::record($transaction), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endif
