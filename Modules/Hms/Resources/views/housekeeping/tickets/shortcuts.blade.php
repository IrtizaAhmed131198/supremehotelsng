@php($ticketContext = ['room' => $ticketRoomId, 'booking_id' => $ticketBookingId ?? null, 'task_id' => $ticketTaskId ?? null])
<div class="tw-flex tw-flex-wrap tw-gap-2.5 tw-my-4">
@can('hms.lost_found_create')<a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.lost.create', $ticketContext) }}"><i class="fa fa-box" aria-hidden="true"></i> @lang('hms::lang.hl_found')</a>@endcan
@can('hms.requests_create')<a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tickets.create', ['kind' => 'requests'] + $ticketContext) }}"><i class="fa fa-broom" aria-hidden="true"></i> @lang('hms::lang.hk_ticket_create_request')</a>@endcan
@can('hms.maintenance_create')<a class="tw-dw-btn tw-dw-btn-sm tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.housekeeping.tickets.create', ['kind' => 'maintenance'] + $ticketContext) }}"><i class="fa fa-tools" aria-hidden="true"></i> @lang('hms::lang.hk_ticket_create_maintenance')</a>@endcan
</div>
