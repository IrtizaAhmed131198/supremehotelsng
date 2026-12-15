<?php

namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Hms\Entities\HmsBuilding;
use Modules\Hms\Entities\HmsFloor;
use Modules\Hms\Services\HousekeepingService;

class HousekeepingController extends Controller
{
    public function index(Request $request, HousekeepingService $service)
    {
        $businessId = $request->session()->get('user.business_id');
        $service->authorize($request->user(), $businessId);
        $request->validate([
            'status' => ['nullable', Rule::in(HousekeepingService::STATUSES)],
            'occupancy' => ['nullable', Rule::in(['occupied', 'vacant'])],
            'building' => 'nullable|integer', 'floor' => 'nullable|integer', 'room' => 'nullable|string|max:100',
        ]);
        $query = $service->rooms($businessId)->with(['roomType.floor', 'housekeepingState'])
            ->whereHas('roomType', function ($q) use ($request, $businessId) {
                if ($request->filled('floor')) $q->whereHas('floor', fn ($f) => $f->where('business_id', $businessId)->where('id', $request->floor));
                if ($request->filled('building')) $q->whereHas('floor', fn ($f) => $f->where('business_id', $businessId)->where('hms_building_id', $request->building));
            });
        if (\Illuminate\Support\Facades\Schema::hasTable('hms_housekeeping_tasks')) $query->with('latestHousekeepingTask.assignee');
        if ($request->filled('room')) $query->where('room_number', 'like', '%'.$request->room.'%');
        if ($request->filled('status')) {
            $query->where(function ($q) use ($request, $businessId) {
                $q->whereHas('housekeepingState', fn ($s) => $s->where('business_id', $businessId)->where('status', $request->status));
                if ($request->status === 'unverified') $q->orWhereDoesntHave('housekeepingState');
            });
        }
        if ($request->filled('occupancy')) {
            $query->whereExists(function ($q) use ($businessId) {
                $q->selectRaw('1')->from('hms_booking_lines as lines')->join('transactions as t', 't.id', '=', 'lines.transaction_id')
                    ->whereColumn('lines.hms_room_id', 'hms_rooms.id')->where('t.business_id', $businessId)
                    ->where('t.type', 'hms_booking')->where('t.status', 'confirmed')->whereNotNull('t.check_in')->whereNull('t.check_out');
            }, 'and', $request->occupancy === 'vacant');
        }
        $rooms = $query->orderBy('room_number')->paginate(24)->withQueryString();
        foreach ($rooms as $room) {
            $room->occupied = $service->occupied($businessId, $room->id);
            $room->blocked = $service->blocked($room->id);
            $room->reserved = $service->bookings($businessId, $room->id)->whereNull('transactions.check_in')
                ->where('transactions.hms_booking_arrival_date_time', '<=', now())
                ->where('transactions.hms_booking_departure_date_time', '>', now())->exists();
        }
        $buildings = HmsBuilding::where('business_id', $businessId)->get();
        $floors = HmsFloor::where('business_id', $businessId)->get();
        return response()->view('hms::housekeeping.board', compact('rooms', 'buildings', 'floors'))->header('Cache-Control', 'no-store, private');
    }

    public function history(Request $request, HousekeepingService $service, int $room)
    {
        $businessId = $request->session()->get('user.business_id');
        $service->authorize($request->user(), $businessId);
        $room = $service->rooms($businessId)->findOrFail($room);
        $history = DB::table('hms_housekeeping_histories')->where('business_id', $businessId)->where('hms_room_id', $room->id)->orderByDesc('id')->paginate(30);
        return response()->view('hms::housekeeping.history', compact('room', 'history'))->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, HousekeepingService $service, int $room)
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['dirty', 'release', 'dnd_on', 'dnd_off'])],
            'version' => 'required|integer|min:0', 'reason' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
        ]);
        $service->transition($request->user(), $request->session()->get('user.business_id'), $room, $input);
        return redirect()->route('hms.housekeeping.board')->with('status', ['success' => true, 'msg' => __('hms::lang.hk_saved')]);
    }
}
