<?php
namespace Modules\Hms\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use App\{BusinessLocation, Variation, User, PurchaseLine};
use Modules\Hms\Services\{HmsSupplyService, HmsLostFoundService, HousekeepingService};

class HousekeepingStoresController extends Controller
{
    public function stock(Request $r, HmsSupplyService $s)
    {
        $business = $r->session()->get('user.business_id'); $s->authorize($r->user(), $business);
        $r->validate(['location' => 'nullable|integer']);
        $query = $s->items($business)->with(['variation.product.unit', 'location', 'balances']);
        if ($r->filled('location')) $query->where('location_id', $r->location);
        $items = $query->orderByDesc('id')->paginate(20)->withQueryString();
        foreach ($items as $item) $item->native_quantity = $s->nativeQuantity($item);
        $locations = BusinessLocation::where('business_id', $business)->active()->get();
        $variations = $r->user()->can('hms.supplies_manage') ? Variation::whereHas('product', fn ($q) => $q->where('business_id', $business)->where('enable_stock',1)->where('is_inactive',0))->with('product.unit')->get() : collect();
        return response()->view('hms::housekeeping.stores.stock', compact('items','locations','variations'))->header('Cache-Control','no-store, private');
    }
    public function setup(Request $r, HmsSupplyService $s)
    {
        $item = $s->setup($r->user(), $r->session()->get('user.business_id'), $r->all());
        return redirect()->route('hms.housekeeping.stock.show', $item->id)->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function item(Request $r, HmsSupplyService $s, int $item)
    {
        $business = $r->session()->get('user.business_id'); $s->authorize($r->user(),$business);
        $item = $s->items($business)->with(['variation.product.unit','location','balances'])->findOrFail($item);
        $native = $s->nativeQuantity($item);
        $history = DB::table('hms_supply_movements')->where('business_id',$business)->where('item_id',$item->id)->orderByDesc('id')->paginate(25);
        $staff = User::where('business_id',$business)->where('user_type','user')->where('status','active')->get();
        $rooms = app(HousekeepingService::class)->rooms($business)->orderBy('room_number')->get();
        $lots = PurchaseLine::where('variation_id',$item->variation_id)->whereHas('transaction',fn($q)=>$q->where('business_id',$business)->where('location_id',$item->location_id)->where('status','received')->whereIn('type',['purchase','opening_stock','purchase_transfer','production_purchase']))->get();
        return response()->view('hms::housekeeping.stores.item', compact('item','native','history','staff','rooms','lots'))->header('Cache-Control','no-store, private');
    }
    public function move(Request $r, HmsSupplyService $s, int $item)
    {
        $s->move($r->user(),$r->session()->get('user.business_id'),$item,$r->all());
        return redirect()->route('hms.housekeeping.stock.show',$item)->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function lost(Request $r, HmsLostFoundService $s)
    {
        $business = $r->session()->get('user.business_id');
        $r->validate(['status'=>'nullable|in:found,stored,returned,disposed','room'=>'nullable|integer']);
        $query = $s->visible($r->user(),$business)->with(['room','finder']);
        if ($r->filled('status')) $query->where('status',$r->status);
        if ($r->filled('room')) $query->where('room_id',$r->room);
        $items = $query->orderByDesc('id')->paginate(20)->withQueryString();
        return response()->view('hms::housekeeping.lost.index', compact('items'))->header('Cache-Control','no-store, private');
    }
    public function found(Request $r, HmsLostFoundService $s)
    {
        $business = $r->session()->get('user.business_id'); $s->authorize($r->user(),$business,'create');
        $rooms = app(HousekeepingService::class)->rooms($business)->orderBy('room_number')->get();
        $staff = User::where('business_id',$business)->where('user_type','user')->where('status','active')->get();
        $guests = $r->user()->can('hms.lost_found_guest') ? $s->guests($r->user(),$business)->orderBy('name')->get(['contacts.id','contacts.name']) : collect();
        return response()->view('hms::housekeeping.lost.create',compact('rooms','staff','guests'))->header('Cache-Control','no-store, private');
    }
    public function storeFound(Request $r, HmsLostFoundService $s)
    {
        $item = $s->create($r->user(),$r->session()->get('user.business_id'),$r->all());
        return redirect()->route('hms.housekeeping.lost.show',$item->id)->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function lostItem(Request $r, HmsLostFoundService $s, int $item)
    {
        $business = $r->session()->get('user.business_id'); $item = $s->visible($r->user(),$business)->with(['room','finder'])->findOrFail($item);
        $history = DB::table('hms_lost_item_histories')->where('business_id',$business)->where('item_id',$item->id)->orderByDesc('id')->paginate(25);
        $guest = $r->user()->can('hms.lost_found_guest') && $item->guest_id ? $s->guests($r->user(),$business)->where('contacts.id',$item->guest_id)->first(['contacts.id','contacts.name']) : null;
        return response()->view('hms::housekeeping.lost.show',compact('item','history','guest'))->header('Cache-Control','no-store, private');
    }
    public function updateLost(Request $r, HmsLostFoundService $s, int $item)
    {
        $s->update($r->user(),$r->session()->get('user.business_id'),$item,$r->all());
        return redirect()->route('hms.housekeeping.lost.show',$item)->with('status',['success'=>true,'msg'=>__('hms::lang.hk_saved')]);
    }
    public function photo(Request $r, HmsLostFoundService $s, int $item)
    {
        $item = $s->visible($r->user(),$r->session()->get('user.business_id'))->findOrFail($item);
        abort_unless($item->photo_path && Storage::disk('local')->exists($item->photo_path),404);
        return response()->file(Storage::disk('local')->path($item->photo_path),['Content-Type'=>$item->photo_mime,'Cache-Control'=>'no-store, private','X-Content-Type-Options'=>'nosniff']);
    }
}
