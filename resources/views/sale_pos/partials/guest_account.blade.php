@if(\Illuminate\Support\Facades\Route::has('hms.guest-stays') && \App\Services\GuestFolio::installed() && app(\App\Utils\ModuleUtil::class)->hasThePermissionInSubscription(session('user.business_id'), 'hms_module'))
<div class="row"><div class="col-md-12 form-group" id="pos_guest_account"
    data-search-url="{{ route('hms.guest-stays') }}" data-customer-url="{{ action([\App\Http\Controllers\ContactController::class, 'getCustomers']) }}">
    <label for="guest_stay_selector">In-house guest / room <small>(optional)</small></label>
    <select id="guest_stay_selector" class="form-control" style="width:100%">
        <option value=""></option>
        @if(!empty($transaction->hms_booking_id))
            <option selected value="{{ $transaction->hms_booking_id }}:{{ $transaction->hms_room_id }}">{{ $transaction->contact->name }} — Room {{ $transaction->hms_room_number }} — Booking #{{ $transaction->hms_booking_id }}</option>
        @endif
    </select>
    <input type="hidden" name="hms_booking_id" id="pos_hms_booking_id" value="{{ $transaction->hms_booking_id ?? '' }}">
    <input type="hidden" name="hms_room_id" id="pos_hms_room_id" value="{{ $transaction->hms_room_id ?? '' }}">
    @if(!empty($transaction->hms_booking_id))
        <input type="hidden" name="guest_sale_version" value="{{ \App\Services\OfflinePos::record($transaction)['version'] }}">
    @endif
    <a id="pos_guest_folio_link" class="btn btn-link {{ empty($transaction->hms_booking_id) ? 'hide' : '' }}" target="_blank" rel="noopener"
        href="{{ !empty($transaction->hms_booking_id) ? route('hms.guest-folio.show', $transaction->hms_booking_id) : '#' }}">View guest bill / take payment</a>
    <small class="help-block">Search guest name or room. Credit charges this stay; paying at POS marks the order paid.</small>
</div></div>
@endif
