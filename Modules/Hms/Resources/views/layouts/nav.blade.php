<section class="no-print">
    <nav
        class="navbar-default tw-transition-all tw-duration-5000 tw-shrink-0 tw-rounded-2xl tw-m-[16px] tw-border-2 !tw-bg-white">
        <div class="container-fluid">
            <!-- Brand and toggle get grouped for better mobile display -->
            <div class="navbar-header">
                <button type="button" class="navbar-toggle collapsed" data-toggle="collapse"
                    data-target="#bs-example-navbar-collapse-1" aria-expanded="false"
                    style="margin-top: 3px; margin-right: 3px;">
                    <span class="sr-only">Toggle navigation</span>
                    <span class="icon-bar"></span>
                    <span class="icon-bar"></span>
                    <span class="icon-bar"></span>
                </button>
                <a class="navbar-brand"
                    href="{{action([\Modules\Hms\Http\Controllers\HmsController::class, 'index'])}}"><i
                        class="fas fa-hotel"></i>@lang('hms::lang.hms')</a>
            </div>

            <!-- Collect the nav links, forms, and other content for toggling -->
            <div class="collapse navbar-collapse" id="bs-example-navbar-collapse-1">
                @can('hms.pool_view')
                <ul class="nav navbar-nav"><li class="dropdown {{ request()->segment(2) === 'pool' ? 'active' : '' }}">
                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">@lang('hms::lang.pool') <span class="caret"></span></a>
                    <ul class="dropdown-menu">
                        <li><a href="{{ route('hms.pool.index') }}">@lang('hms::lang.pool_dashboard')</a></li>
                        <li><a href="{{ route('hms.pool.calendar') }}">@lang('hms::lang.pool_calendar')</a></li>
                        @canany(['hms.pool_safety','hms.pool_incidents','hms.pool_release','hms.pool_closures','hms.pool_settings'])<li><a href="{{ route('hms.pool.safety') }}">Operations &amp; Safety</a></li>@endcanany
                        @can('hms.pool_reports')<li><a href="{{ route('hms.pool.reports') }}">Pool Reports</a></li>@endcan
                        @can('hms.pool_reception')<li><a href="{{ route('hms.pool.reception') }}">Pool Reception &amp; Check-in</a></li>@endcan
                        @can('hms.pool_book')<li><a href="{{ route('hms.pool.create') }}">@lang('hms::lang.pool_new')</a></li>@endcan
                        @can('hms.pool_settings')<li><a href="{{ route('hms.pool.settings') }}">@lang('hms::lang.pool_settings')</a></li>@endcan
                    </ul>
                </li></ul>
                @endcan
                @can('hms.photography_view')
                <ul class="nav navbar-nav"><li class="dropdown {{ request()->segment(2) === 'photography' ? 'active' : '' }}">
                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">Photography &amp; Video <span class="caret"></span></a>
                    <ul class="dropdown-menu">
                        <li><a href="{{ route('hms.photography.index') }}">Dashboard &amp; Bookings</a></li>
                        <li><a href="{{ route('hms.photography.calendar') }}">Venue Calendar</a></li>
                        @can('hms.photography_book')<li><a href="{{ route('hms.photography.create') }}">New Booking</a></li>@endcan
                        @can('hms.photography_settings')<li><a href="{{ route('hms.photography.settings') }}">Photography Settings</a></li>@endcan
                    </ul>
                </li></ul>
                @endcan
                @canany(['hms.housekeeping_view', 'hms.housekeeping_tasks_all', 'hms.housekeeping_tasks_own', 'hms.housekeeping_inspect', 'hms.housekeeping_settings', 'hms.requests_view', 'hms.requests_all', 'hms.maintenance_view', 'hms.maintenance_all', 'hms.supplies_view', 'hms.lost_found_view','hms.housekeeping_reports','hms.housekeeping_qr_manage'])
                <ul class="nav navbar-nav">
                    <li class="dropdown {{ request()->segment(2) === 'housekeeping' ? 'active' : '' }}">
                        <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">@lang('hms::lang.housekeeping') <span class="caret"></span></a>
                        <ul class="dropdown-menu">
                            @can('hms.housekeeping_view')<li><a href="{{ route('hms.housekeeping.dashboard') }}">@lang('hms::lang.ho_dashboard')</a></li>@endcan
                            @can('hms.housekeeping_view')<li><a href="{{ route('hms.housekeeping.board') }}">@lang('hms::lang.hk_board')</a></li>@endcan
                            @can('hms.housekeeping_tasks_all')<li><a href="{{ route('hms.housekeeping.tasks.index') }}">@lang('hms::lang.hk_tasks')</a></li>@endcan
                            @can('hms.housekeeping_tasks_own')<li><a href="{{ route('hms.housekeeping.tasks.mine') }}">@lang('hms::lang.hk_my_tasks')</a></li>@endcan
                            @can('hms.housekeeping_inspect')<li><a href="{{ route('hms.housekeeping.inspections.index') }}">@lang('hms::lang.hk_inspections')</a></li>@endcan
                            @can('hms.housekeeping_settings')<li><a href="{{ route('hms.housekeeping.settings') }}">@lang('hms::lang.hk_settings')</a></li>@endcan
                            @canany(['hms.requests_view', 'hms.requests_all'])<li><a href="{{ route('hms.housekeeping.tickets.index', ['kind' => 'requests']) }}">@lang('hms::lang.hk_requests')</a></li>@endcanany
                            @canany(['hms.maintenance_view', 'hms.maintenance_all'])<li><a href="{{ route('hms.housekeeping.tickets.index', ['kind' => 'maintenance']) }}">@lang('hms::lang.hk_maintenance')</a></li>@endcanany
                            @can('hms.supplies_view')<li><a href="{{ route('hms.housekeeping.stock.index') }}">@lang('hms::lang.hs_title')</a></li>@endcan
                            @can('hms.lost_found_view')<li><a href="{{ route('hms.housekeeping.lost.index') }}">@lang('hms::lang.hl_title')</a></li>@endcan
                            @can('hms.housekeeping_reports')<li><a href="{{ route('hms.housekeeping.reports') }}">@lang('hms::lang.hr_title')</a></li>@endcan
                            @can('hms.housekeeping_qr_manage')<li><a href="{{ route('hms.housekeeping.qr.labels') }}">@lang('hms::lang.ho_labels')</a></li>@endcan
                        </ul>
                    </li>
                </ul>
                @endcanany
                @can('hms.manage_rooms')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'buildings') class="active" @endif>
                        <a href="{{ route('hms.buildings.index') }}">@lang('hms::lang.buildings')</a>
                    </li>
                </ul>
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'floors') class="active" @endif>
                        <a href="{{ route('hms.floors.index') }}">@lang('hms::lang.floors')</a>
                    </li>
                </ul>
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'rooms') class="active" @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\RoomController::class, 'index'])}}">@lang('hms::lang.rooms')</a>
                    </li>
                </ul>
                @endcan
                @can('hms.room_status')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'room_status') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\RoomController::class, 'room_status'])}}">@lang('hms::lang.room_status')</a>
                    </li>
                </ul>
                @endcan
                @can('hms.manage_price')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'room' && request()->segment(3)
                        == 'pricing') class="active" @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\RoomController::class, 'pricing'])}}">@lang('hms::lang.prices')</a>
                    </li>
                </ul>
                @endcan
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'bookings') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\HmsBookingController::class, 'index'])}}">@lang('hms::lang.bookings')</a>
                    </li>
                </ul>
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'calendar') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\HmsBookingController::class, 'calendar'])}}">@lang('hms::lang.calendar')</a>
                    </li>
                </ul>
                @can('hms.manage_extra')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'extras') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\ExtraController::class, 'index'])}}">@lang('hms::lang.extras')</a>
                    </li>
                </ul>
                @endcan
                @can('hms.manage_unavailable')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'unavailables') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\UnavailableController::class, 'index'])}}">@lang('hms::lang.unavailable')</a>
                    </li>
                </ul>
                @endcan
                @can('hms.manage_coupon')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'coupons') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\HmsCouponController::class, 'index'])}}">@lang('hms::lang.coupons')</a>
                    </li>
                </ul>
                @endcan
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'reports') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\HmsReportController::class, 'index'])}}">@lang('hms::lang.reports')</a>
                    </li>
                </ul>
                <ul class="nav navbar-nav">
                    <li @if(request()->routeIs('hms.reports.general_guest')) class="active" @endif>
                        <a href="{{ route('hms.reports.general_guest') }}">
                            <i class="fa fa-users"></i>
                            @lang('hms::lang.general_guest_report')
                        </a>
                    </li>
                </ul>
                @can('hms.manage_amenities')
                <ul class="nav navbar-nav">
                    <li @if(request()->get('type') == 'amenities') class="active" @endif><a
                            href="{{action([\App\Http\Controllers\TaxonomyController::class, 'index']) . '?type=amenities'}}">@lang('hms::lang.amenities')</a>
                    </li>
                </ul>
                @endcan
                @can('hms.manage_settings')
                <ul class="nav navbar-nav">
                    <li @if(request()->segment(1) == 'hms' && request()->segment(2) == 'settings') class="active"
                        @endif><a
                            href="{{action([Modules\Hms\Http\Controllers\HmsSettingController::class, 'index'])}}">@lang('messages.settings')</a>
                    </li>
                </ul>
                @endcan
            </div><!-- /.navbar-collapse -->
        </div><!-- /.container-fluid -->
    </nav>
</section>
