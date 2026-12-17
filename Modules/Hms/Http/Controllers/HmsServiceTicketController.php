<?php

namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Hms\Services\HousekeepingService;
use Modules\Hms\Services\HmsServiceTicketService;

class HmsServiceTicketController extends Controller
{
    private function kind($routeKind) { return $routeKind === 'requests' ? 'request' : 'maintenance'; }

    public function index(Request $request, HmsServiceTicketService $service, string $kind)
    {
        $routeKind = $kind; $kind = $this->kind($kind); $business = $request->session()->get('user.business_id');
        $request->validate(['status' => ['nullable', Rule::in($service::STATUSES[$kind])], 'priority' => ['nullable', Rule::in(\Modules\Hms\Services\HousekeepingTaskService::PRIORITIES)], 'room' => 'nullable|string|max:100', 'assignee' => 'nullable|integer', 'booking_id' => 'nullable|integer', 'date' => 'nullable|date_format:Y-m-d', 'overdue' => 'nullable|in:1']);
        $query = $service->visible($request->user(), $business, $kind)->with(['room.roomType.floor', 'assignee']);
        foreach (['status', 'priority', 'booking_id'] as $field) if ($request->filled($field)) $query->where($field, $request->input($field));
        if ($request->filled('room')) $query->whereHas('room', fn ($q) => $q->where('room_number', 'like', '%'.$request->room.'%'));
        if ($request->filled('assignee')) $query->where('assignee_id', $request->assignee);
        if ($request->filled('date')) $query->whereDate('received_at', $request->date);
        if ($request->filled('overdue')) $query->where('due_at', '<', now())->whereNotIn('status', ['completed', 'cancelled', 'resolved', 'closed']);
        $tickets = $query->orderByDesc('id')->paginate(20)->withQueryString();
        $staff = $request->user()->can($service->permission($kind, 'all')) ? $service->staff($business, $kind) : collect();
        return response()->view('hms::housekeeping.tickets.index', compact('tickets', 'staff', 'kind', 'routeKind'))->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $request, HmsServiceTicketService $service, HousekeepingService $rooms, string $kind)
    {
        $routeKind = $kind; $kind = $this->kind($kind); $business = $request->session()->get('user.business_id');
        $service->authorize($request->user(), $business, $kind, 'create');
        $rooms = $rooms->rooms($business)->with('roomType')->orderBy('room_number')->get();
        $stays = DB::table('transactions as t')->where('t.business_id', $business)->where('t.type', 'hms_booking')->where('t.status', 'confirmed')->whereNotNull('t.check_in')->whereNull('t.check_out')->select('t.id', 't.ref_no')->orderByDesc('t.id')->get();
        $staff = $request->user()->can($service->permission($kind, 'assign')) && $request->user()->can($service->permission($kind, 'all')) ? $service->staff($business, $kind) : collect();
        $creationKey = (string)Str::uuid();
        return response()->view('hms::housekeeping.tickets.create', compact('rooms', 'stays', 'staff', 'kind', 'routeKind', 'creationKey'))->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, HmsServiceTicketService $service, string $kind)
    {
        $ticket = $service->create($request->user(), $request->session()->get('user.business_id'), $this->kind($kind), $request->all());
        return redirect()->route('hms.housekeeping.tickets.show', ['kind' => $kind, 'ticket' => $ticket->id])->with('status', ['success' => true, 'msg' => __('hms::lang.hk_ticket_saved')]);
    }

    public function show(Request $request, HmsServiceTicketService $service, string $kind, int $ticket)
    {
        $routeKind = $kind; $kind = $this->kind($kind); $business = $request->session()->get('user.business_id');
        $ticket = $service->visible($request->user(), $business, $kind)->with(['room.roomType.floor', 'assignee'])->findOrFail($ticket);
        $history = DB::table('hms_service_ticket_histories')->where('business_id', $business)->where('ticket_id', $ticket->id)->orderByDesc('id')->paginate(25);
        $photos = DB::table('hms_service_ticket_photos')->where('business_id', $business)->where('ticket_id', $ticket->id)->get();
        $block = $ticket->unavailable_id && !$ticket->block_released_at ? DB::table('hms_room_unavailables')->where('id', $ticket->unavailable_id)->where('hms_maintenance_ticket_id', $ticket->id)->first() : null;
        $staff = $request->user()->can($service->permission($kind, 'assign')) && $request->user()->can($service->permission($kind, 'all')) ? $service->staff($business, $kind) : collect();
        return response()->view('hms::housekeeping.tickets.show', compact('ticket', 'history', 'photos', 'block', 'staff', 'kind', 'routeKind'))->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, HmsServiceTicketService $service, string $kind, int $ticket)
    {
        $service->update($request->user(), $request->session()->get('user.business_id'), $this->kind($kind), $ticket, $request->all());
        return redirect()->route('hms.housekeeping.tickets.show', ['kind' => $kind, 'ticket' => $ticket])->with('status', ['success' => true, 'msg' => __('hms::lang.hk_ticket_saved')]);
    }

    public function photo(Request $request, HmsServiceTicketService $service, string $kind, int $ticket, int $photo)
    {
        $business = $request->session()->get('user.business_id');
        $ticket = $service->visible($request->user(), $business, $this->kind($kind))->findOrFail($ticket);
        $photo = DB::table('hms_service_ticket_photos')->where('business_id', $business)->where('ticket_id', $ticket->id)->where('id', $photo)->first();
        abort_unless($photo && Storage::disk('local')->exists($photo->path), 404);
        return response()->file(Storage::disk('local')->path($photo->path), ['Content-Type' => $photo->mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
