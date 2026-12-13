<?php

namespace Modules\Hms\Http\Controllers;

use App\Services\GuestFolio;
use App\Utils\ModuleUtil;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class GuestFolioController extends Controller
{
    public function stays(Request $request, GuestFolio $folios)
    {
        $folios->authorize($request->user());
        abort_unless(GuestFolio::installed(), 503, 'Run the guest billing migration first.');
        $input = $request->validate(['q' => 'nullable|string|max:100', 'contact_id' => 'nullable|integer|min:1']);
        $query = DB::table('transactions as bookings')->join('contacts', 'contacts.id', '=', 'bookings.contact_id')
            ->join('hms_booking_lines as lines', 'lines.transaction_id', '=', 'bookings.id')
            ->join('hms_rooms as rooms', 'rooms.id', '=', 'lines.hms_room_id')
            ->where('bookings.business_id', $request->user()->business_id)->where('contacts.business_id', $request->user()->business_id)
            ->where('bookings.type', 'hms_booking')->where('bookings.status', 'confirmed')
            ->whereNotNull('bookings.check_in')->whereNull('bookings.check_out');
        if (!empty($input['contact_id'])) $query->where('bookings.contact_id', $input['contact_id']);
        if (!empty($input['q'])) $query->where(function ($query) use ($input) {
            $query->where('contacts.name', 'like', '%'.$input['q'].'%')->orWhere('rooms.room_number', 'like', '%'.$input['q'].'%')
                ->orWhere('bookings.ref_no', 'like', '%'.$input['q'].'%');
        });
        $rows = $query->select('bookings.id as booking_id', 'bookings.ref_no', 'contacts.id as contact_id', 'contacts.name',
            'rooms.id as room_id', 'rooms.room_number')->distinct()->orderBy('contacts.name')->limit(50)->get();
        return response()->json(['results' => $rows->map(fn ($row) => [
            'id' => $row->booking_id.':'.$row->room_id, 'text' => $row->name.' — Room '.$row->room_number.' — '.$row->ref_no,
            'booking_id' => $row->booking_id, 'room_id' => $row->room_id, 'contact_id' => $row->contact_id,
            'name' => $row->name, 'folio_url' => route('hms.guest-folio.show', $row->booking_id),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, GuestFolio $folios, $id)
    {
        $folios->authorize($request->user());
        abort_unless(GuestFolio::installed(), 503, 'Run the guest billing migration first.');
        $booking = $folios->booking($request->user(), (int) $id);
        $booking->load('contact');
        $folio = $folios->summary($booking);
        $payment_types = $folios->methods($folio);
        $accounts = app(ModuleUtil::class)->accountsDropdown($request->user()->business_id, true, false, true);
        $rooms = DB::table('hms_booking_lines')->join('hms_rooms', 'hms_rooms.id', '=', 'hms_booking_lines.hms_room_id')
            ->where('transaction_id', $booking->id)->pluck('room_number')->implode(', ');
        return response()->view('hms::guest_folio.show', compact('folio', 'booking', 'rooms', 'payment_types', 'accounts'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function pay(Request $request, GuestFolio $folios, $id)
    {
        $input = $request->validate(['operation_id' => 'required|uuid', 'version' => 'required|string|size:64',
            'amount' => 'required|numeric|min:0|max:999999999', 'method' => 'required|string|max:30',
            'account_id' => 'nullable|integer|min:1', 'note' => 'nullable|string|max:1000']);
        $result = $folios->settle($request->user(), (int) $id, $input);
        return redirect()->route('hms.guest-folio.show', $id)->with('status', $result);
    }
}
