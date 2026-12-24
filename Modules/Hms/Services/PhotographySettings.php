<?php
namespace Modules\Hms\Services;

use Illuminate\Support\Facades\{DB, Validator};
use Modules\Hms\Entities\HmsPhotographySetting as Setting;
use Carbon\CarbonImmutable as Clock;

class PhotographySettings extends PhotographyAccess
{
    private function rules(string $kind): array
    {
        $scope = ['venue_id'=>'required|integer|min:1', 'category_id'=>'required|integer|min:1',
            'effective_from'=>'required|date_format:Y-m-d', 'effective_to'=>'required|date_format:Y-m-d|after_or_equal:effective_from',
            'min_minutes'=>'required|integer|between:1,1440', 'max_minutes'=>'required|integer|gte:min_minutes|max:1440',
            'priority'=>'required|integer|between:0,1000'];
        $money = 'required|numeric|min:0|max:10000000|regex:/^\d+(\.\d{1,4})?$/';
        switch ($kind) {
            case 'category': return ['code'=>'required|in:mobile,personal,professional,video,pre_wedding,celebration,commercial,film_media,other'];
            case 'venue': return [
                'location_id'=>'required|integer|min:1', 'building_id'=>'nullable|integer|min:1', 'floor_id'=>'nullable|integer|min:1',
                'service_variation_id'=>'sometimes|nullable|integer|min:1',
                'state'=>'required|in:allowed,restricted,prohibited', 'approval_required'=>'required|boolean',
                'capacity'=>'required|integer|between:1,10000', 'exclusive'=>'required|boolean',
                'opens'=>'required|date_format:H:i', 'closes'=>'required|date_format:H:i|different:opens',
                'weekdays'=>'required|array|min:1|max:7', 'weekdays.*'=>'integer|between:1,7|distinct',
                'category_ids'=>'required|array|min:1|max:100', 'category_ids.*'=>'integer|distinct',
                'equipment'=>'present|array|max:30', 'equipment.*'=>'required|string|max:60|distinct',
                'blocked_dates'=>'present|array|max:366', 'blocked_dates.*'=>'date_format:Y-m-d|distinct',
                'buffer_minutes'=>'required|integer|between:0,240', 'rules'=>'required|string|max:4000',
            ];
            case 'rate': return $scope + [
                'visitor_type'=>'required|in:external,in_house', 'mode'=>'required|in:fixed,hourly,person,package',
                'price'=>$money, 'extra_person_price'=>$money, 'equipment_price'=>$money, 'deposit'=>$money,
                'included_people'=>'required|integer|between:0,10000', 'included_equipment'=>'required|integer|between:0,10000',
                'service_percent'=>'required|numeric|between:0,100|regex:/^\d+(\.\d{1,4})?$/', 'tax_id'=>'nullable|integer|min:1',
                'weekdays'=>'required|array|min:1|max:7', 'weekdays.*'=>'integer|between:1,7|distinct',
                'special_dates'=>'present|array|max:366', 'special_dates.*'=>'date_format:Y-m-d|distinct',
                'grace_minutes'=>'required|integer|between:0,1440', 'overtime_hour_price'=>$money,
            ];
            case 'exemption': return $scope + ['waiver_percent'=>'required|numeric|gt:0|max:100|regex:/^\d+(\.\d{1,4})?$/',
                'approval_required'=>'required|boolean', 'eligibility'=>'required|string|max:1000'];
        }
        abort(404);
    }

    public function save($actor, $business, string $kind, array $input): Setting
    {
        $this->authorize($actor, $business, 'hms.photography_settings');
        $rules = $this->rules($kind);
        $v = Validator::make($input, ['id'=>'nullable|integer|min:1','version'=>'required|integer|min:0',
            'name'=>'required|string|max:150','active'=>'required|boolean','sort_order'=>'required|integer|between:0,10000',
            'reason'=>'required|string|max:1000'] + $rules)->validate();
        abort_if(trim($v['name'])==='' || trim($v['reason'])==='',422,'Name and change reason must not be blank.');
        return DB::transaction(function () use ($actor, $business, $kind, $v, $rules) {
            // Consistent order: category then venues, also used by reservations.
            $category = null; $venue = null;
            if (in_array($kind, ['rate','exemption'])) {
                $category = $this->settings($actor,$business,'category')->lockForUpdate()->findOrFail($v['category_id']);
                $venue = $this->settings($actor,$business,'venue')->lockForUpdate()->findOrFail($v['venue_id']);
                abort_unless($category->active && in_array((int)$category->id,$venue->config['category_ids'],true),422,'Category is not enabled for this venue.');
            }
            $row = empty($v['id']) ? new Setting(['business_id'=>$business,'kind'=>$kind,'version'=>0])
                : $this->settings($actor,$business,$kind)->lockForUpdate()->findOrFail($v['id']);
            abort_unless($row->version === (int)$v['version'],409,'Settings changed. Reload before saving.');
            abort_if($row->exists && in_array($kind,['rate','exemption']),422,'Create a new rate or exemption revision; disable the previous rule separately.');
            $config = array_intersect_key($v,$rules); $location = $venue ? $venue->location_id : null;
            $serviceVariation=array_key_exists('service_variation_id',$v) ? $v['service_variation_id'] : $row->service_variation_id;
            unset($config['service_variation_id']);
            foreach(['location_id','venue_id','category_id','building_id','floor_id','capacity','buffer_minutes','min_minutes','max_minutes','priority','included_people','included_equipment','grace_minutes','tax_id'] as $key)
                if(array_key_exists($key,$config))$config[$key]=$config[$key]===null ? null : (int)$config[$key];
            foreach(['approval_required','exclusive'] as $key)if(array_key_exists($key,$config))$config[$key]=(bool)$config[$key];
            if ($kind === 'category') {
                abort_if($row->exists && $row->config['code'] !== $config['code'],422,'Category type cannot change; create another category.');
            }
            if ($kind === 'venue') {
                $location = $config['location_id']; unset($config['location_id']);
                $this->locations($actor,$business)->findOrFail($location);
                if($serviceVariation)app(PhotographyBilling::class)->service($business,$serviceVariation,$location);
                foreach ($config['category_ids'] as $id) $this->settings($actor,$business,'category')->findOrFail($id);
                $config['category_ids'] = array_map('intval',$config['category_ids']);
                $config['weekdays'] = array_map('intval',$config['weekdays']);
                $config['equipment'] = array_map('trim',$config['equipment']);
                abort_if(count(array_unique($config['equipment'])) !== count($config['equipment']) || in_array('', $config['equipment'],true),422,'Equipment names must be unique and nonblank.');
                if (!empty($config['building_id'])) \Modules\Hms\Entities\HmsBuilding::where('business_id',$business)->findOrFail($config['building_id']);
                if (!empty($config['floor_id'])) {
                    abort_if(empty($config['building_id']),422,'Choose the floor building.');
                    \Modules\Hms\Entities\HmsFloor::where('business_id',$business)->where('hms_building_id',$config['building_id'])->findOrFail($config['floor_id']);
                }
                if ($row->exists) {
                    abort_if((int)$row->location_id !== (int)$location && DB::table('hms_photography_booking_venues')->where('venue_id',$row->id)->exists(),422,'Accounting location cannot change after bookings exist.');
                    // MySQL binary JSON reorders object keys. Compare configuration
                    // values, so an unchanged form can still rename an occupied venue.
                    $structural = $row->config != $config || !$v['active'];
                    if($structural)abort_if(DB::table('hms_photography_sessions as s')->join('hms_photography_booking_venues as pv','pv.booking_id','=','s.booking_id')->where('pv.venue_id',$row->id)->whereNull('s.ended_at')->lockForUpdate()->first(),422,'Record the actual session exit before changing venue operating rules.');
                    if ($structural) abort_if(DB::table('hms_photography_booking_venues as pv')->join('hms_photography_bookings as b','b.id','=','pv.booking_id')
                        ->where('pv.venue_id',$row->id)->whereIn('b.status',['reserved','pending_approval','in_progress'])
                        ->where('pv.buffered_end','>',Clock::now('UTC')->format('Y-m-d H:i:s'))->lockForUpdate()->first(),422,'Future bookings exist. Keep venue operating rules unchanged until they are resolved.');
                }
            }
            if ($kind === 'rate') {
                abort_unless(app(PhotographyBooking::class)->units($config['price']) > 0,422,'Configure a positive rate. Free use requires an explicit guest exemption.');
                $config['weekdays'] = array_map('intval',$config['weekdays']);
                if (!empty($config['tax_id'])) \App\TaxRate::where('business_id',$business)->findOrFail($config['tax_id']);
            }
            $before = $row->exists ? $row->toArray() : null;
            $row->fill(['name'=>trim($v['name']),'active'=>$v['active'],'sort_order'=>$v['sort_order'],
                'location_id'=>$location,'config'=>$config,'version'=>$row->version+1]); $row->save();
            if($kind==='venue' && array_key_exists('service_variation_id',$v)){
                $row->service_variation_id=$v['service_variation_id'] ?: null;$row->save();
            }
            $this->audit($actor,$business,$kind.'_saved',['before'=>$before,'after'=>$row->toArray(),'reason'=>$v['reason']],$row->id);
            return $row;
        },3);
    }

    public function disable($actor, $business, string $kind, $id, array $input): void
    {
        $this->authorize($actor,$business,'hms.photography_settings');
        abort_unless(in_array($kind,['rate','exemption']),404);
        $v = Validator::make($input,['version'=>'required|integer|min:1','reason'=>'required|string|max:1000'])->validate();
        DB::transaction(function () use ($actor,$business,$kind,$id,$v) {
            $row = $this->settings($actor,$business,$kind)->lockForUpdate()->findOrFail($id);
            abort_unless($row->version === (int)$v['version'] && $row->active,409,'Rule changed. Reload settings.');
            $before=$row->toArray(); $row->active=false; $row->version++; $row->save();
            $this->audit($actor,$business,$kind.'_disabled',['before'=>$before,'after'=>$row->toArray(),'reason'=>$v['reason']],$row->id);
        });
    }
}
