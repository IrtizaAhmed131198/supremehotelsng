<?php

namespace Modules\Hms\Services;

use App\Utils\ModuleUtil;

class HmsNavigation
{
    public const BOOKING_PERMISSIONS = [
        'hms.view_bookings', 'hms.add_booking', 'hms.edit_booking', 'hms.reciept_booking',
        'hms.cancel_booking', 'hms.extend_stay', 'hms.delete_booking',
        'hms.add_booking_payment', 'hms.edit_booking_payment', 'hms.delete_booking_payment',
        'hms.manage_settings',
    ];

    public function canReadBookings($actor): bool
    {
        return $actor && ($actor->can('superadmin') || $actor->canAny(self::BOOKING_PERMISSIONS));
    }

    public function authorize($actor, int $business, ?string $permission = null): void
    {
        abort_unless($actor, 403);
        if ($actor->can('superadmin')) return;
        abort_unless((int) $actor->business_id === $business, 403);
        abort_unless(app(ModuleUtil::class)->hasThePermissionInSubscription($business, 'hms_module'), 403);
        abort_unless($permission ? $actor->can($permission) : $this->canReadBookings($actor), 403);
    }

    public function home($actor): ?string
    {
        if (!$actor) return null;
        if ($this->canReadBookings($actor)) return action([\Modules\Hms\Http\Controllers\HmsController::class, 'index']);
        $links = [
            ['hms.housekeeping_view', 'hms.housekeeping.dashboard', []],
            ['hms.housekeeping_tasks_all', 'hms.housekeeping.tasks.index', []],
            ['hms.housekeeping_tasks_own', 'hms.housekeeping.tasks.mine', []],
            ['hms.housekeeping_inspect', 'hms.housekeeping.inspections.index', []],
            ['hms.housekeeping_settings', 'hms.housekeeping.settings', []],
            ['hms.requests_view', 'hms.housekeeping.tickets.index', ['kind'=>'requests']],
            ['hms.requests_all', 'hms.housekeeping.tickets.index', ['kind'=>'requests']],
            ['hms.maintenance_view', 'hms.housekeeping.tickets.index', ['kind'=>'maintenance']],
            ['hms.maintenance_all', 'hms.housekeeping.tickets.index', ['kind'=>'maintenance']],
            ['hms.supplies_view', 'hms.housekeeping.stock.index', []],
            ['hms.lost_found_view', 'hms.housekeeping.lost.index', []],
            ['hms.housekeeping_reports', 'hms.housekeeping.reports', []],
            ['hms.housekeeping_qr_manage', 'hms.housekeeping.qr.labels', []],
            ['hms.pool_view', 'hms.pool.index', []],
            ['hms.photography_view', 'hms.photography.index', []],
            ['hms.photography_verify', 'hms.photography.verify', []],
        ];
        foreach ($links as [$permission, $route, $parameters]) {
            if ($actor->can($permission)) return route($route, $parameters);
        }
        if ($actor->can('hms.room_status')) return action([\Modules\Hms\Http\Controllers\RoomController::class, 'room_status']);
        if ($actor->can('hms.manage_rooms')) return action([\Modules\Hms\Http\Controllers\RoomController::class, 'index']);
        foreach ([
            'hms.manage_price'=>[\Modules\Hms\Http\Controllers\RoomController::class,'pricing'],
            'hms.manage_extra'=>[\Modules\Hms\Http\Controllers\ExtraController::class,'index'],
            'hms.manage_unavailable'=>[\Modules\Hms\Http\Controllers\UnavailableController::class,'index'],
            'hms.manage_coupon'=>[\Modules\Hms\Http\Controllers\HmsCouponController::class,'index'],
        ] as $permission=>$action) if ($actor->can($permission)) return action($action);
        if ($actor->can('hms.manage_amenities')) return action([\App\Http\Controllers\TaxonomyController::class,'index'],['type'=>'amenities']);
        return null;
    }
}
