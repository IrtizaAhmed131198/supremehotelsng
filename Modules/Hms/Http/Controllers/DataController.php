<?php

namespace Modules\Hms\Http\Controllers;

use App\Business;
use App\Transaction;
use App\Utils\ModuleUtil;
use App\Utils\TransactionUtil;
use App\Utils\Util;
use Carbon\Carbon;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Menu;
use Modules\Hms\Entities\HmsRoomType;

class DataController extends Controller
{
    /**
     * Defines user permissions for the module.
     *
     * @return array
     */
    public function user_permissions()
    {
        return [
            ['value'=>'hms.view_bookings','label'=>'View hotel bookings, dashboard and legacy reports','default'=>false],
            ['value'=>'hms.photography_sessions','label'=>'Photography sessions, actual entry/exit and no-shows','default'=>false],
            ['value'=>'hms.photography_extend','label'=>'Photography time extensions','default'=>false],
            ['value'=>'hms.photography_reschedule','label'=>'Photography pre-start rescheduling','default'=>false],
            ['value'=>'hms.photography_cancel','label'=>'Photography pre-start cancellation/credit','default'=>false],
            ['value'=>'hms.photography_refund','label'=>'Photography refunds against original collections','default'=>false],
            ['value'=>'hms.photography_incidents','label'=>'Photography private incidents/evidence notes','default'=>false],
            ['value'=>'hms.photography_incident_resolve','label'=>'Photography incident resolution','default'=>false],
            ['value'=>'hms.photography_reports','label'=>'Photography operational reports','default'=>false],
            ['value'=>'hms.photography_financial_reports','label'=>'Photography financial reports','default'=>false],
            ['value'=>'hms.photography_export','label'=>'Photography PDF/Excel export','default'=>false],
            ['value'=>'hms.photography_approve','label'=>'Photography booking approval/rejection','default'=>false],
            ['value'=>'hms.photography_waiver_approve','label'=>'Approve configured Photography guest exemptions','default'=>false],
            ['value'=>'hms.photography_collect','label'=>'Photography payment collection and receipts','default'=>false],
            ['value'=>'hms.photography_permit','label'=>'Issue, list and print Photography permits','default'=>false],
            ['value'=>'hms.photography_verify','label'=>'Security verification of Photography permits','default'=>false],
            ['value'=>'hms.photography_permit_manage','label'=>'Suspend, resume and revoke Photography permits','default'=>false],
            ['value'=>'hms.photography_view','label'=>'Photography dashboard, bookings and calendar','default'=>false],
            ['value'=>'hms.photography_book','label'=>'Create Photography bookings','default'=>false],
            ['value'=>'hms.photography_settings','label'=>'Photography categories, venues, pricing and exemptions','default'=>false],
            ['value'=>'hms.pool_view','label'=>__('hms::lang.pool_dashboard'),'default'=>false],
            ['value'=>'hms.pool_safety','label'=>'Pool checks and safety logs','default'=>false],
            ['value'=>'hms.pool_incidents','label'=>'Pool private incidents','default'=>false],
            ['value'=>'hms.pool_incident_resolve','label'=>'Pool incident resolution','default'=>false],
            ['value'=>'hms.pool_closures','label'=>'Pool closures and immediate safety holds','default'=>false],
            ['value'=>'hms.pool_release','label'=>'Pool supervisor inspection and release','default'=>false],
            ['value'=>'hms.pool_reports','label'=>'Pool operational reports','default'=>false],
            ['value'=>'hms.pool_financial_reports','label'=>'Pool financial reports','default'=>false],
            ['value'=>'hms.pool_export','label'=>'Pool report exports','default'=>false],
            ['value'=>'hms.pool_reception','label'=>'Pool admission, exits and no-shows','default'=>false],
            ['value'=>'hms.pool_collect','label'=>'Pool payment collection','default'=>false],
            ['value'=>'hms.pool_room_charge','label'=>'Pool charge to active guest stay','default'=>false],
            ['value'=>'hms.pool_cancel','label'=>'Pool cancellation / charge disposition','default'=>false],
            ['value'=>'hms.pool_refund','label'=>'Pool credit and refund approval','default'=>false],
            ['value'=>'hms.pool_reschedule','label'=>'Pool reservation rescheduling','default'=>false],
            ['value'=>'hms.pool_book','label'=>__('hms::lang.pool_new'),'default'=>false],
            ['value'=>'hms.pool_settings','label'=>__('hms::lang.pool_settings'),'default'=>false],
            ['value'=>'hms.housekeeping_reports','label'=>__('hms::lang.hr_title'),'default'=>false],
            ['value'=>'hms.housekeeping_export','label'=>__('hms::lang.hr_export_permission'),'default'=>false],
            ['value'=>'hms.housekeeping_qr','label'=>__('hms::lang.ho_room_qr'),'default'=>false],
            ['value'=>'hms.housekeeping_qr_manage','label'=>__('hms::lang.ho_labels'),'default'=>false],
            ['value'=>'hms.supplies_view','label'=>__('hms::lang.hs_perm_view'),'default'=>false],
            ['value'=>'hms.supplies_manage','label'=>__('hms::lang.hs_perm_manage'),'default'=>false],
            ['value'=>'hms.supplies_move','label'=>__('hms::lang.hs_perm_move'),'default'=>false],
            ['value'=>'hms.supplies_dispose','label'=>__('hms::lang.hs_perm_dispose'),'default'=>false],
            ['value'=>'hms.lost_found_view','label'=>__('hms::lang.hl_perm_view'),'default'=>false],
            ['value'=>'hms.lost_found_create','label'=>__('hms::lang.hl_perm_create'),'default'=>false],
            ['value'=>'hms.lost_found_store','label'=>__('hms::lang.hl_perm_store'),'default'=>false],
            ['value'=>'hms.lost_found_return','label'=>__('hms::lang.hl_perm_return'),'default'=>false],
            ['value'=>'hms.lost_found_dispose','label'=>__('hms::lang.hl_perm_dispose'),'default'=>false],
            ['value'=>'hms.lost_found_guest','label'=>__('hms::lang.hl_perm_guest'),'default'=>false],
            ['value' => 'hms.requests_view', 'label' => __('hms::lang.hk_perm_requests_view'), 'default' => false],
            ['value' => 'hms.requests_all', 'label' => __('hms::lang.hk_perm_requests_all'), 'default' => false],
            ['value' => 'hms.requests_create', 'label' => __('hms::lang.hk_perm_requests_create'), 'default' => false],
            ['value' => 'hms.requests_assign', 'label' => __('hms::lang.hk_perm_requests_assign'), 'default' => false],
            ['value' => 'hms.requests_update', 'label' => __('hms::lang.hk_perm_requests_update'), 'default' => false],
            ['value' => 'hms.maintenance_view', 'label' => __('hms::lang.hk_perm_maintenance_view'), 'default' => false],
            ['value' => 'hms.maintenance_all', 'label' => __('hms::lang.hk_perm_maintenance_all'), 'default' => false],
            ['value' => 'hms.maintenance_create', 'label' => __('hms::lang.hk_perm_maintenance_create'), 'default' => false],
            ['value' => 'hms.maintenance_assign', 'label' => __('hms::lang.hk_perm_maintenance_assign'), 'default' => false],
            ['value' => 'hms.maintenance_update', 'label' => __('hms::lang.hk_perm_maintenance_update'), 'default' => false],
            ['value' => 'hms.maintenance_close', 'label' => __('hms::lang.hk_perm_maintenance_close'), 'default' => false],
            ['value' => 'hms.maintenance_block', 'label' => __('hms::lang.hk_perm_maintenance_block'), 'default' => false],
            ['value' => 'hms.housekeeping_view', 'label' => __('hms::lang.hk_view'), 'default' => false],
            ['value' => 'hms.housekeeping_inspect', 'label' => __('hms::lang.hk_inspection_permission'), 'default' => false],
            ['value' => 'hms.housekeeping_settings', 'label' => __('hms::lang.hk_settings'), 'default' => false],
            ['value' => 'hms.housekeeping_tasks_all', 'label' => __('hms::lang.hk_tasks_all'), 'default' => false],
            ['value' => 'hms.housekeeping_tasks_own', 'label' => __('hms::lang.hk_tasks_own'), 'default' => false],
            ['value' => 'hms.housekeeping_tasks_create', 'label' => __('hms::lang.hk_tasks_create_permission'), 'default' => false],
            ['value' => 'hms.housekeeping_tasks_assign', 'label' => __('hms::lang.hk_tasks_assign_permission'), 'default' => false],
            ['value' => 'hms.housekeeping_tasks_update_own', 'label' => __('hms::lang.hk_tasks_update_permission'), 'default' => false],
            ['value' => 'hms.housekeeping_update', 'label' => __('hms::lang.hk_update'), 'default' => false],
            ['value' => 'hms.housekeeping_release', 'label' => __('hms::lang.hk_release_permission'), 'default' => false],
            [
                'value' => 'hms.manage_rooms',
                'label' => __('hms::lang.manage_rooms'),
                'default' => false,
            ],
            [
                'value' => 'hms.manage_price',
                'label' => __('hms::lang.manage_price'),
                'default' => false,
            ],
            [
                'value' => 'hms.manage_unavailable',
                'label' => __('hms::lang.manage_unavailable'),
                'default' => false,
            ],
            [
                'value' => 'hms.manage_extra',
                'label' => __('hms::lang.manage_extra'),
                'default' => false,
            ],
            [
                'value' => 'hms.manage_coupon',
                'label' => __('hms::lang.manage_coupon'),
                'default' => false,
            ],
            [
                'value' => 'hms.add_booking',
                'label' => __('hms::lang.add_booking'),
                'default' => false,
            ],
            [
                'value' => 'hms.edit_booking',
                'label' => __('hms::lang.edit_booking'),
                'default' => false,
            ],

             [
                'value' => 'hms.reciept_booking',
                'label' => __('hms::lang.reciept_booking'),
                'default' => false,
            ],
            [
                'value' => 'hms.cancel_booking',
                'label' => __('hms::lang.cancel_booking'),
                'default' => false,
            ],
            [
                'value' => 'hms.extend_stay',
                'label' => __('hms::lang.extend_stay'),
                'default' => false,
            ],
            [
                'value' => 'hms.delete_booking',
                'label' => __('hms::lang.delete_booking'),
                'default' => false,
            ],
            [
                'value' => 'hms.room_status',
                'label' => __('hms::lang.room_status'),
                'default' => false,
            ],
            [
                'value' => 'hms.manage_amenities',
                'label' => __('hms::lang.manage_amenities'),
                'default' => false,
            ],

            [
                'value' => 'hms.manage_settings',
                'label' => __('hms::lang.manage_settings'),
                'default' => false,
            ],

            [
                'value' => 'hms.add_booking_payment',
                'label' => __('hms::lang.add_booking_payment'),
                'default' => false,
            ],
            [
                'value' => 'hms.edit_booking_payment',
                'label' => __('hms::lang.edit_booking_payment'),
                'default' => false,
            ],
            [
                'value' => 'hms.delete_booking_payment',
                'label' => __('hms::lang.delete_booking_payment'),
                'default' => false,
            ],

        ];
    }

    /**
     * Superadmin package permissions
     *
     * @return array
     */
    public function superadmin_package()
    {
        return [
            [
                'name' => 'hms_module',
                'label' => __('hms::lang.hms_module'),
                'default' => false,
            ],
        ];
    }

    /**
     * Hms Report options
     *
     * @return array
     */
    public function InboxReportOptions()
    {
        return [
            [
                'name' => 'hms_report',
                'label' => __('hms::lang.hms_report'),
                'default' => false,
            ],
        ];
    }

    /**
     * Inbox Report hms
     *
     * @return array
     */

    public function hms_report($business)
    {

        $business_id = $business->id;

        $inbox_settings = json_decode($business->inbox_report_settings);
        $frequency = $inbox_settings->frequency ?? null;

        $commonUtil = new Util();

        $transactionUtil = new TransactionUtil();

        $date_from = Carbon::now()->subDays(1)->format('Y-m-d') . ' 23:59:59';

        $dates = ['date_to' => null, 'date_from' => $date_from];

        if ($frequency === 'weekly') {
            $date_to = Carbon::now()->startOfWeek()->format('Y-m-d') . ' 00:00:00';
            $dates = ['date_to' => $date_to, 'date_from' => $date_from];
        } elseif ($frequency === 'monthly') {
            $date_to = Carbon::now()->startOfMonth()->format('Y-m-d') . ' 00:00:00';
            $dates = ['date_to' => $date_to, 'date_from' => $date_from];
        } elseif ($frequency === 'daily') {
            $date_to = Carbon::now()->subDays(1)->format('Y-m-d') . ' 00:00:00';
            $dates = ['date_to' => $date_to, 'date_from' => null];
        }

        $pending_room_types = $this->room_type_count('pending', $date_to, $date_from, $business);

        $cancelled_room_types = $this->room_type_count('cancelled', $date_to, $date_from, $business);
        $confirmed_room_types = $this->room_type_count('confirmed', $date_to, $date_from, $business);

        $all_room_types = HmsRoomType::select(
            'hms_room_types.type',
            DB::raw('(SELECT COUNT(DISTINCT transactions.id) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as transactions_count'),
            DB::raw('(SELECT SUM(hms_booking_lines.total_price) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as total_price'),
            DB::raw('(SELECT SUM( DATEDIFF(transactions.hms_booking_departure_date_time, transactions.hms_booking_arrival_date_time)) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as total_days'),
            DB::raw('(SELECT SUM(hms_booking_lines.adults + hms_booking_lines.childrens) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?) as no_of_guest'),
        )
            ->setBindings([$date_to, $date_from, $date_to, $date_from, $date_to, $date_from, $date_to, $date_from])
            ->where('hms_room_types.business_id', $business_id)
            ->get();

        return [
            'html' => view('hms::report.email_report', compact('pending_room_types', 'cancelled_room_types', 'confirmed_room_types', 'all_room_types', 'business', 'transactionUtil', 'dates')),
        ];

    }

    /**
     * Adds hms menus
     *
     * @return null
     */
    public function modifyAdminMenu()
    {
        $module_util = app(ModuleUtil::class);

        $business_id = session()->get('user.business_id');
        $is_hms_enabled = (bool) $module_util->hasThePermissionInSubscription($business_id, 'hms_module');

        if ($is_hms_enabled) {
            Menu::modify('admin-sidebar-menu', function ($menu) {
                $landing = app(\Modules\Hms\Services\HmsNavigation::class)->home(auth()->user());
                if (!$landing) return;
                $actor = auth()->user();
                $canReadBookings = app(\Modules\Hms\Services\HmsNavigation::class)->canReadBookings($actor);
                $reservationLinks = [
                    [$canReadBookings, 'hms/dashboard', __('home.dashboard'), action([HmsController::class, 'index'])],
                    [$actor->can('hms.manage_rooms'), 'hms/buildings', __('hms::lang.buildings'), route('hms.buildings.index')],
                    [$actor->can('hms.manage_rooms'), 'hms/floors', __('hms::lang.floors'), route('hms.floors.index')],
                    [$actor->can('hms.manage_rooms'), 'hms/rooms', __('hms::lang.rooms'), action([RoomController::class, 'index'])],
                    [$actor->can('hms.room_status'), 'hms/room_status', __('hms::lang.room_status'), action([RoomController::class, 'room_status'])],
                    [$actor->can('hms.manage_price'), 'hms/room/pricing', __('hms::lang.prices'), action([RoomController::class, 'pricing'])],
                    [$canReadBookings, 'hms/bookings', __('hms::lang.bookings'), action([HmsBookingController::class, 'index'])],
                    [$canReadBookings, 'hms/calendar', __('hms::lang.calendar'), action([HmsBookingController::class, 'calendar'])],
                    [$actor->can('hms.manage_extra'), 'hms/extras', __('hms::lang.extras'), action([ExtraController::class, 'index'])],
                    [$actor->can('hms.manage_unavailable'), 'hms/unavailables', __('hms::lang.unavailable'), action([UnavailableController::class, 'index'])],
                    [$actor->can('hms.manage_coupon'), 'hms/coupons', __('hms::lang.coupons'), action([HmsCouponController::class, 'index'])],
                    [$canReadBookings, 'hms/reports', __('hms::lang.reports'), action([HmsReportController::class, 'index'])],
                    [$canReadBookings, 'hms/reports/general-guest', __('hms::lang.general_guest_report'), route('hms.reports.general_guest')],
                    [$actor->can('hms.manage_amenities'), 'amenities', __('hms::lang.amenities'), action([\App\Http\Controllers\TaxonomyController::class, 'index'], ['type' => 'amenities'])],
                    [$actor->can('hms.manage_settings'), 'hms/settings', __('messages.settings'), action([HmsSettingController::class, 'index'])],
                ];
                $reservationLinks = array_filter($reservationLinks, function ($link) {
                    return $link[0];
                });
                $isAmenities = request()->get('type') === 'amenities';

                if ($reservationLinks) {
                    $menu->dropdown(
                        __('hms::lang.hms'),
                        function ($sub) use ($reservationLinks, $isAmenities) {
                            foreach ($reservationLinks as [$allowed, $path, $label, $url]) {
                                $active = request()->is($path, $path.'/*');
                                if ($path === 'hms/reports') {
                                    $active = $active && !request()->is('hms/reports/general-guest', 'hms/reports/general-guest/*');
                                } elseif ($path === 'amenities') {
                                    $active = $isAmenities;
                                }
                                $sub->url($url, $label, ['icon' => '', 'active' => $active]);
                            }
                        },
                        ['icon' => '<svg xmlns="http://www.w3.org/2000/svg" class="tw-size-5 tw-shrink-0" width="24" height="24" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round">
                            <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                            <path d="M19.072 21h-14.144a1.928 1.928 0 0 1 -1.928 -1.928v-6.857c0 -.512 .203 -1 .566 -1.365l7.07 -7.063a1.928 1.928 0 0 1 2.727 0l7.071 7.063c.363 .362 .566 .853 .566 1.365v6.857a1.928 1.928 0 0 1 -1.928 1.928z" />
                            <path d="M7 13v4h10v-4l-5 -5" />
                            <path d="M14.8 5.2l-11.8 11.8" />
                            <path d="M7 17v4" />
                            <path d="M17 17v4" />
                            </svg>', 'style' => config('app.env') == 'demo' ? 'background-color: yellow !important;' : '', 'active' => $isAmenities || (request()->segment(1) == 'hms' && !in_array(request()->segment(2), ['housekeeping', 'pool', 'photography']))]
                    )->order(50);
                }

                $housekeepingLinks = [
                    [['hms.housekeeping_view'], 'hms.housekeeping.dashboard', [], 'ho_dashboard', 'dashboard'],
                    [['hms.housekeeping_view'], 'hms.housekeeping.board', [], 'hk_board', ''],
                    [['hms.housekeeping_tasks_all'], 'hms.housekeeping.tasks.index', [], 'hk_tasks', 'tasks'],
                    [['hms.housekeeping_tasks_own'], 'hms.housekeeping.tasks.mine', [], 'hk_my_tasks', 'my-tasks'],
                    [['hms.housekeeping_inspect'], 'hms.housekeeping.inspections.index', [], 'hk_inspections', 'inspections'],
                    [['hms.housekeeping_settings'], 'hms.housekeeping.settings', [], 'hk_settings', 'settings'],
                    [['hms.requests_view', 'hms.requests_all'], 'hms.housekeeping.tickets.index', ['kind' => 'requests'], 'hk_requests', 'requests'],
                    [['hms.maintenance_view', 'hms.maintenance_all'], 'hms.housekeeping.tickets.index', ['kind' => 'maintenance'], 'hk_maintenance', 'maintenance'],
                    [['hms.supplies_view'], 'hms.housekeeping.stock.index', [], 'hs_title', 'stock'],
                    [['hms.lost_found_view'], 'hms.housekeeping.lost.index', [], 'hl_title', 'lost-found'],
                    [['hms.housekeeping_reports'], 'hms.housekeeping.reports', [], 'hr_title', 'reports'],
                    [['hms.housekeeping_qr_manage'], 'hms.housekeeping.qr.labels', [], 'ho_labels', 'qr'],
                ];
                $housekeepingLinks = array_filter($housekeepingLinks, function ($link) {
                    return auth()->user()->canAny($link[0]);
                });

                if ($housekeepingLinks) {
                    $menu->dropdown(
                        __('hms::lang.housekeeping'),
                        function ($sub) use ($housekeepingLinks) {
                            foreach ($housekeepingLinks as [$permissions, $route, $parameters, $label, $path]) {
                                $active = request()->is('hms/housekeeping'.($path === '' ? '' : '/'.$path));
                                if ($path !== '') {
                                    $active = $active || request()->is('hms/housekeeping/'.$path.'/*');
                                }
                                if ($path === 'my-tasks' && !auth()->user()->can('hms.housekeeping_tasks_all')) {
                                    $active = $active || request()->is('hms/housekeeping/tasks/*');
                                }
                                $sub->url(route($route, $parameters), __('hms::lang.'.$label), [
                                    'icon' => '', 'active' => $active,
                                ]);
                            }
                        },
                        [
                            'icon' => '<svg xmlns="http://www.w3.org/2000/svg" class="tw-size-5 tw-shrink-0" width="24" height="24" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3h8v4H8z"/><path d="M8 5H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><path d="m9 14 2 2 4-4"/></svg>',
                            'active' => request()->segment(1) === 'hms' && request()->segment(2) === 'housekeeping',
                        ]
                    )->order(51);
                }

                $activityMenus = [
                    'pool' => [__('hms::lang.pool'), 52,
                        '<path d="M4 20c2-2 4 2 6 0s4 2 6 0 4 2 6 0M4 16c2-2 4 2 6 0s4 2 6 0 4 2 6 0M8 13V5a2 2 0 0 1 4 0M16 13V5a2 2 0 0 1 4 0M8 8h8M8 12h8"/>', [
                        [['hms.pool_view'], 'hms.pool.index', __('hms::lang.pool_dashboard'), ['hms.pool.index', 'hms.pool.show', 'hms.pool.receipt']],
                        [['hms.pool_view'], 'hms.pool.calendar', __('hms::lang.pool_calendar'), ['hms.pool.calendar']],
                        [['hms.pool_safety', 'hms.pool_incidents', 'hms.pool_release', 'hms.pool_closures', 'hms.pool_settings'], 'hms.pool.safety', 'Operations & Safety', ['hms.pool.safety*']],
                        [['hms.pool_reports'], 'hms.pool.reports', 'Pool Reports', ['hms.pool.reports*']],
                        [['hms.pool_reception'], 'hms.pool.reception', 'Reception & Check-in', ['hms.pool.reception']],
                        [['hms.pool_book'], 'hms.pool.create', __('hms::lang.pool_new'), ['hms.pool.create']],
                        [['hms.pool_settings'], 'hms.pool.settings', __('hms::lang.pool_settings'), ['hms.pool.settings*']],
                    ]],
                    'photography' => ['Photography & Video', 53,
                        '<path d="M8 5l2-2h4l2 2h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z"/><circle cx="12" cy="13" r="4"/>', [
                        [['hms.photography_view'], 'hms.photography.index', 'Dashboard & Bookings', ['hms.photography.index', 'hms.photography.show', 'hms.photography.amend*', 'hms.photography.receipt']],
                        [['hms.photography_view'], 'hms.photography.calendar', 'Venue Calendar', ['hms.photography.calendar']],
                        [['hms.photography_permit'], 'hms.photography.permits', 'Permits', ['hms.photography.permits', 'hms.photography.permit']],
                        [['hms.photography_verify'], 'hms.photography.verify', 'Verify Permit', ['hms.photography.verify']],
                        [['hms.photography_sessions'], 'hms.photography.sessions', 'Active Sessions', ['hms.photography.sessions']],
                        [['hms.photography_incidents'], 'hms.photography.incidents', 'Incidents', ['hms.photography.incidents*']],
                        [['hms.photography_reports'], 'hms.photography.reports', 'Reports', ['hms.photography.reports*']],
                        [['hms.photography_book'], 'hms.photography.create', 'New Booking', ['hms.photography.create']],
                        [['hms.photography_settings'], 'hms.photography.settings', 'Photography Settings', ['hms.photography.settings*']],
                    ]],
                ];
                foreach ($activityMenus as $module => [$title, $order, $icon, $links]) {
                    $links = array_filter($links, function ($link) use ($module) {
                        $actor = auth()->user();
                        $canEnter = $module === 'photography' && $link[1] === 'hms.photography.verify'
                            ? $actor->can('hms.photography_verify') : $actor->can('hms.'.$module.'_view');
                        return $canEnter && $actor->canAny($link[0]);
                    });
                    if (!$links) continue;
                    $menu->dropdown($title, function ($sub) use ($links) {
                        foreach ($links as [$permissions, $route, $label, $patterns]) {
                            $sub->url(route($route), $label, ['icon' => '', 'active' => request()->routeIs(...$patterns)]);
                        }
                    }, [
                        'icon' => '<svg xmlns="http://www.w3.org/2000/svg" class="tw-size-5 tw-shrink-0" width="24" height="24" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round">'.$icon.'</svg>',
                        'active' => request()->segment(1) === 'hms' && request()->segment(2) === $module,
                    ])->order($order);
                }
            });
        }

    }

    /**
     * Function to add essential module taxonomies
     *
     * @return array
     */
    public function addTaxonomies()
    {
        $module_util = new ModuleUtil();
        $business_id = request()->session()->get('user.business_id');

        $output = [
            'amenities' => [],
        ];

        if (auth()->user()->can('hms.manage_amenities')) {
            $output['amenities'] = [
                'taxonomy_label' => __('hms::lang.amenity'),
                'heading' => __('hms::lang.amenities'),
                'sub_heading' => __('hms::lang.amenities'),
                'enable_taxonomy_code' => false,
                'enable_sub_taxonomy' => false,
                'heading_tooltip' => __('hms::lang.amenity_help_text'),
                'navbar' => 'hms::layouts.nav',
            ];
        }
        return $output;
    }

    public function profitLossReportData($data)
    {
        $business_id = $data['business_id'];
        $location_id = !empty($data['location_id']) ? $data['location_id'] : null;
        $start_date = !empty($data['start_date']) ? $data['start_date'] : null;
        $end_date = !empty($data['end_date']) ? $data['end_date'] : null;
        $user_id = !empty($data['user_id']) ? $data['user_id'] : null;

        $final_total = $this->get_hms_total(
            $business_id,
            $start_date,
            $end_date,
            $location_id,
            $user_id
        );

        $report_data = [
            //left side data
            [],
            //right side data
            [
                [
                    'value' => $final_total,
                    'label' => __('hms::lang.hms_total'),
                    'add_to_net_profit' => true,
                ],
            ],
        ];

        return $report_data;
    }

/**
 * get gross project from
 * project
 *
 * @param $business_id, $start_date, $end_date,
 *  $location_id
 * @return decimal
 */
    public function grossProfit($data)
    {
        $business_id = $data['business_id'];
        $location_id = !empty($data['location_id']) ? $data['location_id'] : null;
        $start_date = !empty($data['start_date']) ? $data['start_date'] : null;
        $end_date = !empty($data['end_date']) ? $data['end_date'] : null;
        $user_id = !empty($data['user_id']) ? $data['user_id'] : null;

        $final_total = $this->get_hms_total(
            $business_id,
            $start_date,
            $end_date,
            $location_id,
            $user_id
        );

        $data = [
            'value' => $final_total,
            'label' => __('hms::lang.hms_total'),
        ];

        return $data;
    }

    /**
     * Calculates final total of hms booking
     *
     * @param  int  $business_id
     * @param  string  $start_date = null
     * @param  string  $end_date = null
     * @param  int  $location_id = null
     * @return array
     */

    public function get_hms_total($business_id, $start_date = null, $end_date = null, $location_id = null, $user_id = null)
    {

        $transaction = Transaction::where('business_id', $business_id)
            ->where('type', 'hms_booking')
            ->where('status', 'confirmed');

        if (!empty($start_date) && !empty($end_date)) {
            if ($start_date == $end_date) {
                $transaction->whereDate('hms_booking_arrival_date_time', $end_date);
            } else {
                $transaction->whereBetween(DB::raw('hms_booking_arrival_date_time'), [$start_date, $end_date]);
            }
        }

        // if(!empty($location_id)){
        //     $transaction->where('location_id', $location_id);
        // }

        if (!empty($user_id)) {
            $transaction->where('created_by', $user_id);
        }

        $transaction = $transaction->sum('final_total');

        return $transaction;
    }

    public function room_type_count($status, $date_to, $date_from, $business)
    {
        $business_id = $business->id;

        return HmsRoomType::select(
            'hms_room_types.type',
            DB::raw('(SELECT COUNT(DISTINCT transactions.id) FROM hms_booking_lines
                       LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                       WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                         AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?
                         AND transactions.status = "' . $status . '") as transactions_count'),
            DB::raw('(SELECT SUM(hms_booking_lines.total_price) FROM hms_booking_lines
                       LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                       WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                         AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?
                         AND transactions.status = "' . $status . '") as total_price'),
            DB::raw('(SELECT SUM( DATEDIFF(transactions.hms_booking_departure_date_time, transactions.hms_booking_arrival_date_time)) FROM hms_booking_lines
                       LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                       WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                         AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?
                         AND transactions.status = "' . $status . '") as total_days'),
            DB::raw('(SELECT SUM(hms_booking_lines.adults + hms_booking_lines.childrens) FROM hms_booking_lines
                       LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                       WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                         AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?
                         AND transactions.status = "' . $status . '") as no_of_guest'),
        )
            ->setBindings([$date_to, $date_from, $date_to, $date_from, $date_to, $date_from, $date_to, $date_from])
            ->where('hms_room_types.business_id', $business_id)
            ->get();
    }

    /**
     * Hms Report options
     *
     * @return array
     */
    public function CustomDashboardOptions()
    {
        return [
            [
                'name' => 'hms_reports',
                'label' => __('hms::lang.hms_report'),
                'size' => 100,
                'module_name' => __('hms::lang.hms_module'),
                'range' => true,
                'html_text' => false,
                'location' => false,
                'show_data' => false,
            ],
        ];
    }

    // hms report custom dashboard
    public function hms_reports($dashboard_detail){
        

        $business_id = session()->get('user.business_id');

        $business = Business::findOrFail($business_id);

        $dates = ['date_to' => $dashboard_detail->start_date, 'date_from' => $dashboard_detail->end_date];

        $pending_room_types = $this->room_type_count('pending', $dates['date_to'], $dates['date_from'], $business);

        $cancelled_room_types = $this->room_type_count('cancelled', $dates['date_to'], $dates['date_from'], $business);
        $confirmed_room_types = $this->room_type_count('confirmed', $dates['date_to'], $dates['date_from'], $business);

        $all_room_types = HmsRoomType::select(
            'hms_room_types.type',
            DB::raw('(SELECT COUNT(DISTINCT transactions.id) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as transactions_count'),
            DB::raw('(SELECT SUM(hms_booking_lines.total_price) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as total_price'),
            DB::raw('(SELECT SUM( DATEDIFF(transactions.hms_booking_departure_date_time, transactions.hms_booking_arrival_date_time)) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ? ) as total_days'),
            DB::raw('(SELECT SUM(hms_booking_lines.adults + hms_booking_lines.childrens) FROM hms_booking_lines
                        LEFT JOIN transactions ON hms_booking_lines.transaction_id = transactions.id
                        WHERE hms_booking_lines.hms_room_type_id = hms_room_types.id
                            AND transactions.hms_booking_arrival_date_time BETWEEN ? AND ?) as no_of_guest'),
        )
            ->setBindings([$dates['date_to'], $dates['date_from'], $dates['date_to'], $dates['date_from'], $dates['date_to'], $dates['date_from'], $dates['date_to'], $dates['date_from']])
            ->where('hms_room_types.business_id', $business_id)
            ->get();

        $transactionUtil = new TransactionUtil();

        return [
            'html' => view('hms::report.custom_dashboard_report', compact('pending_room_types', 'cancelled_room_types', 'confirmed_room_types', 'all_room_types', 'business', 'dates', 'dashboard_detail')),
        ];

    }
}
