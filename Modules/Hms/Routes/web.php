<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


Route::middleware(['web', 'SetSessionData', 'auth', 'language', 'timezone', 'AdminSidebarMenu'])->prefix('hms')->group(function () {
    Route::get('/photography', [Modules\Hms\Http\Controllers\PhotographyController::class, 'index'])->name('hms.photography.index');
    Route::get('/photography/calendar', [Modules\Hms\Http\Controllers\PhotographyController::class, 'index'])->name('hms.photography.calendar');
    Route::get('/photography/sessions', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'sessions'])->name('hms.photography.sessions');
    Route::get('/photography/bookings/{booking}/amend', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'amend'])->whereNumber('booking')->name('hms.photography.amend');
    Route::post('/photography/bookings/{booking}/amend', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'amend'])->whereNumber('booking')->name('hms.photography.amend.quote');
    Route::get('/photography/incidents', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'incidents'])->name('hms.photography.incidents');
    Route::post('/photography/incidents', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'incidentSave'])->name('hms.photography.incidents.save');
    Route::post('/photography/incidents/{incident}/resolve', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'resolve'])->whereNumber('incident')->name('hms.photography.incidents.resolve');
    Route::get('/photography/reports', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'reports'])->name('hms.photography.reports');
    Route::get('/photography/reports/export/{format}', [Modules\Hms\Http\Controllers\PhotographyCompletionController::class, 'export'])->where('format','pdf|xlsx')->name('hms.photography.reports.export');
    Route::get('/photography/permits', [Modules\Hms\Http\Controllers\PhotographyOperationsController::class, 'permits'])->name('hms.photography.permits');
    Route::get('/photography/verify', [Modules\Hms\Http\Controllers\PhotographyOperationsController::class, 'verify'])->name('hms.photography.verify');
    Route::post('/photography/bookings/{booking}/actions', [Modules\Hms\Http\Controllers\PhotographyOperationsController::class, 'operate'])->whereNumber('booking')->name('hms.photography.operate');
    Route::get('/photography/bookings/{booking}/permit', [Modules\Hms\Http\Controllers\PhotographyOperationsController::class, 'permit'])->whereNumber('booking')->name('hms.photography.permit');
    Route::get('/photography/bookings/{booking}/receipts/{operation}', [Modules\Hms\Http\Controllers\PhotographyOperationsController::class, 'receipt'])->whereNumber('booking')->whereUuid('operation')->name('hms.photography.receipt');
    Route::get('/photography/settings', [Modules\Hms\Http\Controllers\PhotographyController::class, 'settings'])->name('hms.photography.settings');
    Route::post('/photography/settings/{kind}', [Modules\Hms\Http\Controllers\PhotographyController::class, 'save'])->where('kind','category|venue|rate|exemption')->name('hms.photography.settings.save');
    Route::post('/photography/settings/{kind}/{setting}/disable', [Modules\Hms\Http\Controllers\PhotographyController::class, 'disable'])->where('kind','rate|exemption')->whereNumber('setting')->name('hms.photography.settings.disable');
    Route::get('/photography/bookings/create', [Modules\Hms\Http\Controllers\PhotographyController::class, 'create'])->name('hms.photography.create');
    Route::get('/photography/guests', [Modules\Hms\Http\Controllers\PhotographyController::class, 'guests'])->name('hms.photography.guests');
    Route::post('/photography/quote', [Modules\Hms\Http\Controllers\PhotographyController::class, 'quote'])->name('hms.photography.quote');
    Route::post('/photography/bookings', [Modules\Hms\Http\Controllers\PhotographyController::class, 'store'])->name('hms.photography.store');
    Route::get('/photography/bookings/{booking}', [Modules\Hms\Http\Controllers\PhotographyController::class, 'show'])->whereNumber('booking')->name('hms.photography.show');
    Route::get('/pool', [Modules\Hms\Http\Controllers\PoolController::class, 'index'])->name('hms.pool.index');
    Route::get('/pool/safety', [Modules\Hms\Http\Controllers\PoolOperationsController::class, 'safety'])->name('hms.pool.safety');
    Route::post('/pool/facilities/{facility}/safety/{action}', [Modules\Hms\Http\Controllers\PoolOperationsController::class, 'mutate'])->whereNumber('facility')->where('action','checklist|log|incident|resolve|hold|closure|release_hold|release_closure')->name('hms.pool.safety.mutate');
    Route::get('/pool/reports', [Modules\Hms\Http\Controllers\PoolOperationsController::class, 'reports'])->name('hms.pool.reports');
    Route::get('/pool/reports/export/{format}', [Modules\Hms\Http\Controllers\PoolOperationsController::class, 'export'])->where('format','pdf|xlsx')->name('hms.pool.reports.export');
    Route::get('/pool/alerts/{event}', [Modules\Hms\Http\Controllers\PoolOperationsController::class, 'alert'])->whereNumber('event')->name('hms.pool.alert');
    Route::get('/pool/reception', [Modules\Hms\Http\Controllers\PoolController::class, 'reception'])->name('hms.pool.reception');
    Route::post('/pool/reservations/{booking}/actions', [Modules\Hms\Http\Controllers\PoolController::class, 'operate'])->whereNumber('booking')->name('hms.pool.operate');
    Route::get('/pool/reservations/{booking}/receipts/{operation}', [Modules\Hms\Http\Controllers\PoolController::class, 'receipt'])->whereNumber(['booking','operation'])->name('hms.pool.receipt');
    Route::get('/pool/calendar', [Modules\Hms\Http\Controllers\PoolController::class, 'index'])->name('hms.pool.calendar');
    Route::get('/pool/settings', [Modules\Hms\Http\Controllers\PoolController::class, 'settings'])->name('hms.pool.settings');
    Route::post('/pool/settings', [Modules\Hms\Http\Controllers\PoolController::class, 'save'])->name('hms.pool.settings.save');
    Route::post('/pool/facilities/{facility}/rates', [Modules\Hms\Http\Controllers\PoolController::class, 'rate'])->whereNumber('facility')->name('hms.pool.rates');
    Route::post('/pool/facilities/{facility}/rates/disable', [Modules\Hms\Http\Controllers\PoolController::class, 'disable'])->whereNumber('facility')->name('hms.pool.rates.disable');
    Route::post('/pool/facilities/{facility}/closures', [Modules\Hms\Http\Controllers\PoolController::class, 'closure'])->whereNumber('facility')->name('hms.pool.closures');
    Route::get('/pool/reservations/create', [Modules\Hms\Http\Controllers\PoolController::class, 'create'])->name('hms.pool.create');
    Route::get('/pool/guests', [Modules\Hms\Http\Controllers\PoolController::class, 'guests'])->name('hms.pool.guests');
    Route::post('/pool/quote', [Modules\Hms\Http\Controllers\PoolController::class, 'quote'])->name('hms.pool.quote');
    Route::post('/pool/reservations', [Modules\Hms\Http\Controllers\PoolController::class, 'store'])->name('hms.pool.store');
    Route::get('/pool/reservations/{booking}', [Modules\Hms\Http\Controllers\PoolController::class, 'show'])->whereNumber('booking')->name('hms.pool.show');
    Route::get('/housekeeping', [Modules\Hms\Http\Controllers\HousekeepingController::class, 'index'])->name('hms.housekeeping.board');
    Route::get('/housekeeping/dashboard', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'dashboard'])->name('hms.housekeeping.dashboard');
    Route::get('/housekeeping/reports', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'reports'])->name('hms.housekeeping.reports');
    Route::get('/housekeeping/reports/export/{format}', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'export'])->where('format','pdf|xlsx')->name('hms.housekeeping.reports.export');
    Route::post('/housekeeping/options', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'options'])->name('hms.housekeeping.options');
    Route::get('/housekeeping/alerts/{event}', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'alert'])->whereNumber('event')->name('hms.housekeeping.alert');
    Route::get('/housekeeping/qr/labels', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'labels'])->name('hms.housekeeping.qr.labels');
    Route::post('/housekeeping/qr/labels', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'generate'])->name('hms.housekeeping.qr.generate');
    Route::get('/housekeeping/qr/room/{token}', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'room'])->whereUuid('token')->name('hms.housekeeping.qr.room');
    Route::post('/housekeeping/stock/{item}/minimum', [Modules\Hms\Http\Controllers\HousekeepingOperationsController::class, 'minimum'])->whereNumber('item')->name('hms.housekeeping.stock.minimum');
    Route::get('/housekeeping/stock', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'stock'])->name('hms.housekeeping.stock.index');
    Route::post('/housekeeping/stock', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'setup'])->name('hms.housekeeping.stock.setup');
    Route::get('/housekeeping/stock/{item}', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'item'])->whereNumber('item')->name('hms.housekeeping.stock.show');
    Route::post('/housekeeping/stock/{item}', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'move'])->whereNumber('item')->name('hms.housekeeping.stock.move');
    Route::get('/housekeeping/lost-found', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'lost'])->name('hms.housekeeping.lost.index');
    Route::get('/housekeeping/lost-found/create', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'found'])->name('hms.housekeeping.lost.create');
    Route::post('/housekeeping/lost-found', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'storeFound'])->name('hms.housekeeping.lost.store');
    Route::get('/housekeeping/lost-found/{item}', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'lostItem'])->whereNumber('item')->name('hms.housekeeping.lost.show');
    Route::post('/housekeeping/lost-found/{item}', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'updateLost'])->whereNumber('item')->name('hms.housekeeping.lost.update');
    Route::get('/housekeeping/lost-found/{item}/photo', [Modules\Hms\Http\Controllers\HousekeepingStoresController::class, 'photo'])->whereNumber('item')->name('hms.housekeeping.lost.photo');
    Route::get('/housekeeping/{kind}', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'index'])->where('kind', 'requests|maintenance')->name('hms.housekeeping.tickets.index');
    Route::get('/housekeeping/{kind}/create', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'create'])->where('kind', 'requests|maintenance')->name('hms.housekeeping.tickets.create');
    Route::post('/housekeeping/{kind}', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'store'])->where('kind', 'requests|maintenance')->name('hms.housekeeping.tickets.store');
    Route::get('/housekeeping/{kind}/{ticket}', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'show'])->where('kind', 'requests|maintenance')->whereNumber('ticket')->name('hms.housekeeping.tickets.show');
    Route::post('/housekeeping/{kind}/{ticket}', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'update'])->where('kind', 'requests|maintenance')->whereNumber('ticket')->name('hms.housekeeping.tickets.update');
    Route::get('/housekeeping/{kind}/{ticket}/photos/{photo}', [Modules\Hms\Http\Controllers\HmsServiceTicketController::class, 'photo'])->where('kind', 'requests|maintenance')->whereNumber('ticket')->whereNumber('photo')->name('hms.housekeeping.tickets.photo');
    Route::get('/housekeeping/inspections', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'index'])->name('hms.housekeeping.inspections.index');
    Route::get('/housekeeping/inspections/{task}', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'show'])->whereNumber('task')->name('hms.housekeeping.inspections.show');
    Route::post('/housekeeping/inspections/{task}', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'store'])->whereNumber('task')->name('hms.housekeeping.inspections.store');
    Route::get('/housekeeping/settings', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'settings'])->name('hms.housekeeping.settings');
    Route::post('/housekeeping/settings', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'saveSettings'])->name('hms.housekeeping.settings.save');
    Route::post('/housekeeping/checklists', [Modules\Hms\Http\Controllers\HousekeepingInspectionController::class, 'saveChecklist'])->name('hms.housekeeping.checklists.save');
    Route::get('/housekeeping/tasks', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'index'])->name('hms.housekeeping.tasks.index');
    Route::get('/housekeeping/my-tasks', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'mine'])->name('hms.housekeeping.tasks.mine');
    Route::get('/housekeeping/tasks/create', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'create'])->name('hms.housekeeping.tasks.create');
    Route::post('/housekeeping/tasks', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'store'])->name('hms.housekeeping.tasks.store');
    Route::post('/housekeeping/tasks/assign', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'assign'])->name('hms.housekeeping.tasks.assign');
    Route::get('/housekeeping/tasks/{task}', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'show'])->whereNumber('task')->name('hms.housekeeping.tasks.show');
    Route::post('/housekeeping/tasks/{task}', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'update'])->whereNumber('task')->name('hms.housekeeping.tasks.update');
    Route::post('/housekeeping/tasks/{task}/edit', [Modules\Hms\Http\Controllers\HousekeepingTaskController::class, 'edit'])->whereNumber('task')->name('hms.housekeeping.tasks.edit');
    Route::get('/housekeeping/rooms/{room}/history', [Modules\Hms\Http\Controllers\HousekeepingController::class, 'history'])->whereNumber('room')->name('hms.housekeeping.history');
    Route::post('/housekeeping/rooms/{room}', [Modules\Hms\Http\Controllers\HousekeepingController::class, 'update'])->whereNumber('room')->name('hms.housekeeping.update');
    Route::get('/guest-stays', [Modules\Hms\Http\Controllers\GuestFolioController::class, 'stays'])->name('hms.guest-stays');
    Route::get('/guest-folio/{id}', [Modules\Hms\Http\Controllers\GuestFolioController::class, 'show'])->name('hms.guest-folio.show');
    Route::post('/guest-folio/{id}/pay', [Modules\Hms\Http\Controllers\GuestFolioController::class, 'pay'])->name('hms.guest-folio.pay');
    Route::get('dashboard', [Modules\Hms\Http\Controllers\HmsController::class, 'index']);
    Route::resource('/rooms', Modules\Hms\Http\Controllers\RoomController::class);
    Route::resource('/buildings', Modules\Hms\Http\Controllers\HmsBuildingController::class)->names('hms.buildings');
    Route::resource('/floors', Modules\Hms\Http\Controllers\HmsFloorController::class)->names('hms.floors');
    Route::get('/get-floors-by-building', [Modules\Hms\Http\Controllers\HmsFloorController::class, 'getByBuilding'])->name('hms.floors.by_building');
    Route::get('/room_status', [Modules\Hms\Http\Controllers\RoomController::class,'room_status']);
    Route::get('/room/{id}/destroy', [Modules\Hms\Http\Controllers\RoomController::class, 'destroy']);
    Route::get('/room/delete-media/{media_id}', [Modules\Hms\Http\Controllers\RoomController::class, 'deleteMedia'])->name('hms.room.delete_media');
    Route::get('/room/pricing', [Modules\Hms\Http\Controllers\RoomController::class, 'pricing'])->name('room_pricing');
    Route::get('/room/spacial-pricing', [Modules\Hms\Http\Controllers\RoomController::class, 'get_spacial_pricing_html'])->name('get_spacial_pricing_html');
    Route::post('/room/pricing', [Modules\Hms\Http\Controllers\RoomController::class, 'post_pricing']);

    // hms extra  route
    Route::resource('/extras', Modules\Hms\Http\Controllers\ExtraController::class);
    Route::get('/extra/{id}/destroy', [Modules\Hms\Http\Controllers\ExtraController::class, 'destroy'])->name('delete_extra');

    Route::get('settings', [Modules\Hms\Http\Controllers\HmsSettingController::class, 'index']);
    Route::post('settings', [Modules\Hms\Http\Controllers\HmsSettingController::class, 'store']);
    Route::post('settings-print-pdf', [Modules\Hms\Http\Controllers\HmsSettingController::class, 'post_pdf']);


    Route::post('store-email-template', [Modules\Hms\Http\Controllers\HmsSettingController::class, 'store_email_template']);
    
    // booking route — specific routes must come BEFORE the resource wildcard routes
    Route::get('/bookings/available-rooms-for-change', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_available_rooms_for_change'])->name('hms.bookings.available_rooms_for_change');
    Route::resource('/bookings', Modules\Hms\Http\Controllers\HmsBookingController::class)->names('hms.bookings');
    Route::post('/bookings/{id}/cancel', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'cancel'])->name('hms.bookings.cancel');
    Route::get('/bookings/{id}/change-room', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_change_room'])->name('hms.bookings.change_room');
    Route::post('/bookings/{id}/change-room', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'post_change_room'])->name('hms.bookings.post_change_room');
    Route::get('/booking/{id}/receipt', [
        \Modules\Hms\Http\Controllers\HmsBookingController::class,
        'generateReceipt'
    ])->name('hms.booking.receipt');
    Route::get('/booking-room-add', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'booking_room_add'])->name('booking_room_add');

    Route::get('/booking-room-edit', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'booking_room_edit'])->name('booking_room_edit');

    Route::get('/get-room-type-by', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_room_type_by'])->name('get_room_type_by');

    Route::get('/get-room-detail', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_room_detail'])->name('get_room_detail');
    Route::get('/print/{id}', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'print'])->name('print');

    // coupons code
    Route::resource('/coupons', Modules\Hms\Http\Controllers\HmsCouponController::class);
    Route::get('/coupon/{id}/destroy', [Modules\Hms\Http\Controllers\HmsCouponController::class, 'destroy'])->name('delete_coupon');

    Route::get('/get-coupon-discount', [Modules\Hms\Http\Controllers\HmsCouponController::class, 'get_coupon_discount'])->name('get_coupon_discount');

    Route::get('/calendar', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'calendar'])->name('booking_calendar');
    Route::get('/get-check-in-out/{id}', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_check_in_out'])->name('get_check_in_out');
    Route::put('/get-check-in-out/{id}', [Modules\Hms\Http\Controllers\HmsBookingController::class, 'post_check_in_out'])->name('post_check_in_out');

    Route::resource('/unavailables', Modules\Hms\Http\Controllers\UnavailableController::class);

    Route::get('/unavailable/{id}/destroy', [Modules\Hms\Http\Controllers\UnavailableController::class, 'destroy'])->name('delete_unavailable');

    // General guest report routes MUST be before Route::resource('/reports') to prevent
    // the resource route from capturing /reports/general-guest as /reports/{id}
    Route::get('/reports/general-guest', [\Modules\Hms\Http\Controllers\HmsReportController::class, 'general_guest_report'])->name('hms.reports.general_guest');
    Route::get('/reports/general-guest/data', [\Modules\Hms\Http\Controllers\HmsReportController::class, 'general_guest_data'])->name('hms.reports.general_guest.data');
    Route::get('/reports/general-guest/pdf', [\Modules\Hms\Http\Controllers\HmsReportController::class, 'general_guest_pdf'])->name('hms.reports.general_guest.pdf');
    Route::get('/reports/general-guest/excel', [\Modules\Hms\Http\Controllers\HmsReportController::class, 'general_guest_excel'])->name('hms.reports.general_guest.excel');

    Route::resource('/reports', Modules\Hms\Http\Controllers\HmsReportController::class);

    Route::get('install', [\Modules\Hms\Http\Controllers\InstallController::class, 'index']);
    Route::post('install', [\Modules\Hms\Http\Controllers\InstallController::class, 'install']);
    Route::get('install/uninstall', [\Modules\Hms\Http\Controllers\InstallController::class, 'uninstall']);
    Route::get('install/update', [\Modules\Hms\Http\Controllers\InstallController::class, 'update']);

    Route::post('/booking/{id}/cancel', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'cancel'])->name('hms.booking.cancel');
    Route::delete('/booking/{id}', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'destroy'])->name('hms.booking.destroy');

    Route::get('/get-change-room/{id}', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_change_room'])->name('hms.booking.get_change_room');
    Route::put('/post-change-room/{id}', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'post_change_room'])->name('hms.booking.post_change_room');
    Route::get('/get-change-room-type-by', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_change_room_type_by'])->name('get_change_room_type_by');
    Route::get('/get-change-room-price', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_change_room_price'])->name('get_change_room_price');

    Route::get('/get-extend-stay/{id}', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'get_extend_stay'])->name('hms.booking.get_extend_stay');
    Route::post('/post-extend-stay/{id}', [\Modules\Hms\Http\Controllers\HmsBookingController::class, 'post_extend_stay'])->name('hms.booking.post_extend_stay');

});
