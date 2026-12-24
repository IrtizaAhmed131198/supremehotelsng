<?php
namespace Modules\Hms\Services;

use App\{Business, BusinessLocation, Contact};
use App\Utils\ModuleUtil;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Entities\{HmsPhotographySetting as Setting, HmsPhotographyBooking as Booking};

class PhotographyAccess
{
    public function authorize($actor, $business, $permission = 'hms.photography_view'): void
    {
        abort_unless($actor && (int)$actor->business_id === (int)$business && $actor->can($permission), 403);
        abort_unless($actor->can('superadmin') || app(ModuleUtil::class)->hasThePermissionInSubscription($business, 'hms_module'), 403);
    }

    public function timezone($business): string { return Business::whereKey($business)->value('time_zone') ?: config('app.timezone'); }
    public function locations($actor, $business)
    {
        $this->authorize($actor, $business);
        $q = BusinessLocation::where('business_id', $business)->active();
        $ids = $actor->permitted_locations($business);
        return $ids === 'all' ? $q : $q->whereIn('id', $ids);
    }

    public function settings($actor, $business, string $kind)
    {
        $this->authorize($actor, $business);
        $q = Setting::where('business_id', $business)->where('kind', $kind);
        if ($kind !== 'category') $q->whereIn('location_id', $this->locations($actor, $business)->select('id'));
        return $q;
    }

    public function contacts($actor, $business)
    {
        $this->authorize($actor, $business);
        abort_unless($actor->can('customer.view') || $actor->can('customer.view_own'), 403, 'Customer access is required.');
        $q = Contact::where('contacts.business_id', $business)->whereIn('contacts.type', ['customer','both']);
        if (!$actor->can('customer.view')) $q->where(function ($q) use ($actor) {
            $q->where('contacts.created_by', $actor->id)->orWhereHas('userHavingAccess', fn($q) => $q->where('users.id', $actor->id));
        });
        if ($actor->selected_contacts) $q->whereHas('userHavingAccess', fn($q) => $q->where('users.id', $actor->id));
        return $q;
    }

    public function stays($business, $contact)
    {
        return DB::table('transactions')->where('business_id', $business)->where('contact_id', $contact)
            ->where('type', 'hms_booking')->where('status', 'confirmed')->whereNotNull('check_in')->whereNull('check_out');
    }

    public function bookings($actor, $business)
    {
        $this->authorize($actor, $business);
        // A multi-venue booking is visible only when *all* venues remain accessible.
        $allowed = Setting::where('business_id',$business)->where('kind','venue');
        $locations=$actor->permitted_locations($business);if($locations!=='all')$allowed->whereIn('location_id',$locations);$allowed->select('id');
        return Booking::where('business_id', $business)->whereIn('contact_id', $this->contacts($actor, $business)->select('contacts.id'))
            ->whereNotExists(function ($q) use ($allowed) {
                $q->selectRaw('1')->from('hms_photography_booking_venues as pv')
                    ->whereColumn('pv.booking_id', 'hms_photography_bookings.id')->whereNotIn('pv.venue_id', $allowed);
            });
    }

    public function audit($actor, $business, $action, array $details, $setting = null, $booking = null): void
    {
        DB::table('hms_photography_audits')->insert(['business_id'=>$business, 'actor_id'=>$actor->id,
            'setting_id'=>$setting, 'booking_id'=>$booking, 'action'=>$action, 'details'=>json_encode($details), 'created_at'=>now()]);
    }
}
