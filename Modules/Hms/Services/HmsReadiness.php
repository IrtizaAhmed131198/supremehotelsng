<?php

namespace Modules\Hms\Services;

use Illuminate\Support\Facades\{DB, Schema};

/** Read-only configuration inventory. This never certifies operational readiness. */
class HmsReadiness
{
    public function inspect(int $business): array
    {
        $hotel = DB::table('business')->where('id', $business)->first(['id', 'time_zone', 'currency_id']);
        abort_unless($hotel, 404, 'Business not found.');
        $checks = [];
        $check = function ($key, $ok, $detail) use (&$checks) {
            $checks[] = ['key'=>$key, 'status'=>$ok ? 'verified' : 'admin_required', 'detail'=>$detail];
        };
        $installed = \App\System::getProperty('hms_version');
        $check('module_version', (string)$installed === (string)config('hms.module_version'), ['installed'=>$installed, 'code'=>config('hms.module_version')]);
        $applied = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
        $missing = [];
        foreach (glob(module_path('Hms', 'Database/Migrations/*.php')) as $file) {
            $name = basename($file, '.php');
            if (!in_array($name, $applied, true)) $missing[] = $name;
        }
        $check('migrations', !$missing, ['missing'=>$missing]);
        $check('timezone_currency', in_array($hotel->time_zone, timezone_identifiers_list(), true) && DB::table('currencies')->where('id', $hotel->currency_id)->exists(), ['timezone'=>$hotel->time_zone, 'currency_id'=>$hotel->currency_id]);
        $count = function ($table, $active = false) use ($business) {
            if (!Schema::hasTable($table)) return 0;
            $q = DB::table($table)->where('business_id', $business);
            return ($active ? $q->where('active', true) : $q)->count();
        };
        $policy = Schema::hasTable('hms_housekeeping_policies') ? DB::table('hms_housekeeping_policies')->where('business_id', $business)->first() : null;
        $check('housekeeping_policy', $policy && !$policy->allow_self_inspection && $policy->require_ready_checkin && (int)$policy->checkout_due_minutes === 0,
            $policy ? ['allow_self_inspection'=>(bool)$policy->allow_self_inspection,'require_ready_checkin'=>(bool)$policy->require_ready_checkin,'checkout_due_minutes'=>(int)$policy->checkout_due_minutes,'version'=>$policy->version] : ['configured'=>false]);
        $check('housekeeping_checklists', $count('hms_housekeeping_checklists', true)>0, ['active'=>$count('hms_housekeeping_checklists', true), 'acceptance'=>'Supervisor must check room-type coverage and real checklist content.']);
        $facilities = Schema::hasTable('hms_pool_facilities') ? DB::table('hms_pool_facilities')->where('business_id',$business)->where('active',true)->get() : collect();
        $check('pool_facilities', $facilities->isNotEmpty(), ['active'=>$facilities->count()]);
        $today = \Carbon\CarbonImmutable::now($hotel->time_zone)->toDateString();
        foreach ($facilities as $facility) {
            $prefix='pool_facility_'.$facility->id;
            $check($prefix.'_capacity', $facility->capacity>0 && $facility->slot_capacity>0 && $facility->slot_capacity<=$facility->capacity, ['capacity'=>$facility->capacity,'slot_capacity'=>$facility->slot_capacity]);
            $rates=Schema::hasTable('hms_pool_rates') ? DB::table('hms_pool_rates')->where('business_id',$business)->where('facility_id',$facility->id)->where('active',true)->where('effective_from','<=',$today)->where('effective_to','>=',$today)->count() : 0;
            $check($prefix.'_rates', $rates>0, ['currently_effective'=>$rates,'acceptance'=>'Admin must confirm prices, taxes and visitor coverage.']);
            foreach (['opening','inspection'] as $kind) {
                $exists=Schema::hasTable('hms_pool_checklists') && DB::table('hms_pool_checklists')->where('business_id',$business)->where('facility_id',$facility->id)->where('kind',$kind)->exists();
                $check($prefix.'_'.$kind.'_checklist', $exists, ['acceptance'=>'Admin must approve actual safety readings, limits and validity.']);
            }
            $check($prefix.'_billing', !empty($facility->service_variation_id) && $this->serviceMapped($business,$facility->location_id,$facility->service_variation_id), ['location_id'=>$facility->location_id,'service_variation_id'=>$facility->service_variation_id ?? null]);
        }
        foreach (['category','venue','rate'] as $kind) {
            $n=Schema::hasTable('hms_photography_settings') ? DB::table('hms_photography_settings')->where('business_id',$business)->where('kind',$kind)->where('active',true)->count() : 0;
            $check('photography_'.$kind, $n>0, ['active'=>$n,'acceptance'=>'Admin must confirm valid dates, capacity, prices and category/venue coverage.']);
        }
        if (Schema::hasColumn('hms_photography_settings','service_variation_id')) {
            foreach (DB::table('hms_photography_settings')->where('business_id',$business)->where('kind','venue')->where('active',true)->get() as $venue) {
                $check('photography_venue_'.$venue->id.'_billing', !empty($venue->service_variation_id) && $this->serviceMapped($business,$venue->location_id,$venue->service_variation_id), ['location_id'=>$venue->location_id,'service_variation_id'=>$venue->service_variation_id]);
            }
        }
        $permissionCounts=[];
        foreach (\App\User::where('business_id',$business)->where('status','active')->get() as $user) {
            foreach ($user->getAllPermissions() as $permission) {
                if (str_starts_with($permission->name,'hms.')) $permissionCounts[$permission->name]=($permissionCounts[$permission->name] ?? 0)+1;
            }
        }
        ksort($permissionCounts);
        return ['business_id'=>$business,'checked_at_utc'=>gmdate('c'),'status'=>'manual_acceptance_required',
            'configuration_gaps'=>count(array_filter($checks,fn($c)=>$c['status']==='admin_required')),
            'checks'=>$checks,'active_user_permission_counts'=>$permissionCounts,
            'manual_acceptance'=>['Approved staff-role/customer/location mapping; counts do not certify role suitability.',
                'Physical phone, QR, printer and security desk workflows.', 'Real scheduler, notification delivery and retry.',
                'Native invoice/account/tax reconciliation and approved refund exercise.',
                'Linen opening balances remain deferred by instruction.', 'Staff training and signed cross-module acceptance.',
                'Backup, separately authorised deployment and post-deployment checks.']];
    }

    private function serviceMapped($business,$location,$variation): bool
    {
        return \App\BusinessLocation::where('business_id',$business)->whereKey($location)->exists() &&
            \App\Variation::whereKey($variation)->whereHas('product',fn($q)=>$q->where('business_id',$business)->where('enable_stock',0)->where('is_inactive',0)
                ->whereIn('type',['single','variable'])->whereHas('product_locations',fn($q)=>$q->where('business_locations.id',$location)))->exists();
    }
}
