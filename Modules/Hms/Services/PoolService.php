<?php

namespace Modules\Hms\Services;

use App\{Business, BusinessLocation, Contact, TaxRate};
use App\Utils\ModuleUtil;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\{DB, Validator};
use Modules\Hms\Entities\{HmsPoolFacility as Facility, HmsPoolRate as Rate, HmsPoolBooking as Booking};

class PoolService
{
    public function authorize($actor, $business, $permission = 'hms.pool_view'): void
    {
        abort_unless((int)$actor->business_id === (int)$business && $actor->can($permission), 403);
        abort_unless($actor->can('superadmin') || app(ModuleUtil::class)->hasThePermissionInSubscription($business, 'hms_module'), 403);
    }

    public function facilities($actor, $business)
    {
        $this->authorize($actor, $business);
        $q = Facility::where('business_id', $business);
        $locations = $actor->permitted_locations($business);
        return $locations === 'all' ? $q : $q->whereIn('location_id', $locations);
    }

    public function locations($actor, $business)
    {
        $q = BusinessLocation::where('business_id', $business)->active();
        $locations = $actor->permitted_locations($business);
        return $locations === 'all' ? $q : $q->whereIn('id', $locations);
    }

    public function timezone($business): string
    {
        return Business::where('id', $business)->value('time_zone') ?: config('app.timezone');
    }

    public function contacts($actor, $business)
    {
        $this->authorize($actor, $business);
        abort_unless($actor->can('customer.view') || $actor->can('customer.view_own'), 403, 'Customer access is required.');
        $q = Contact::where('contacts.business_id', $business)->whereIn('contacts.type', ['customer', 'both']);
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

    private function audit($actor, $business, $facility, $action, array $details): void
    {
        DB::table('hms_pool_audits')->insert(['business_id'=>$business, 'facility_id'=>$facility, 'actor_id'=>$actor->id,
            'action'=>$action, 'details'=>json_encode($details), 'created_at'=>now()]);
    }

    public function saveFacility($actor, $business, array $input): Facility
    {
        $this->authorize($actor, $business, 'hms.pool_settings');
        $v = Validator::make($input, [
            'id'=>'nullable|integer|min:1', 'version'=>'required|integer|min:0', 'name'=>'required|string|max:150',
            'location_id'=>'required|integer', 'capacity'=>'required|integer|min:1|max:10000',
            'slot_capacity'=>'required|integer|min:1|lte:capacity', 'opens'=>'required|date_format:H:i',
            'closes'=>'required|date_format:H:i|different:opens', 'weekdays'=>'required|array|min:1|max:7',
            'weekdays.*'=>'required|integer|between:1,7|distinct', 'visitor_types'=>'required|array|min:1|max:2',
            'visitor_types.*'=>'required|in:in_house,external|distinct', 'slot_minutes'=>'required|integer|between:5,1440',
            'buffer_minutes'=>'required|integer|between:0,1440', 'active'=>'required|boolean', 'reason'=>'required|string|max:1000',
            'service_variation_id'=>'nullable|integer|min:1', 'allow_walkins'=>'sometimes|boolean',
            'notifications_enabled'=>'sometimes|boolean','session_warning_minutes'=>'nullable|integer|between:1,1440',
        ])->validate();
        $this->locations($actor, $business)->findOrFail($v['location_id']);
        if (!empty($v['service_variation_id'])) app(PoolNativeBilling::class)->service($business,$v['service_variation_id'],$v['location_id']);
        return DB::transaction(function () use ($actor, $business, $v) {
            $f = empty($v['id']) ? new Facility(['business_id'=>$business, 'version'=>0]) : $this->facilities($actor, $business)->lockForUpdate()->findOrFail($v['id']);
            abort_unless($f->version === (int)$v['version'], 409, 'Settings changed. Reload before saving.');
            $before = $f->toArray();
            unset($v['id'], $v['version']); $reason = $v['reason']; unset($v['reason']);
            $v['weekdays'] = array_map('intval', $v['weekdays']); sort($v['weekdays']); sort($v['visitor_types']);
            $f->fill($v);
            // Existing reservations retain their capacity and schedule contract.
            $structural = array_diff(array_keys($v), ['name','service_variation_id','allow_walkins','notifications_enabled','session_warning_minutes']);
            abort_if($f->exists && $f->isDirty('location_id') && Booking::where('facility_id',$f->id)->lockForUpdate()->first(),422,'Accounting location cannot change after reservations exist. Configure a separate facility for another accounting location.');
            if($f->exists && $f->isDirty($structural) && \Illuminate\Support\Facades\Schema::hasTable('hms_pool_attendances'))
                abort_if(DB::table('hms_pool_attendances')->where('facility_id',$f->id)->whereRaw('adults + children > exited_adults + exited_children')->lockForUpdate()->first(),422,'Record actual exits before changing facility operating settings.');
            abort_if($f->exists && $f->isDirty($structural) && Booking::where('facility_id', $f->id)->where('status', 'reserved')
                ->where('buffered_end', '>', Clock::now('UTC')->format('Y-m-d H:i:s'))->lockForUpdate()->first(), 422,
                'Future reservations exist. Keep their facility schedule, location and capacity unchanged.');
            $sample = $this->slots($f, '2030-01-07', false);
            // Check duration even when the sample weekday is not enabled.
            abort_if(empty($sample), 422, 'Session duration must fit inside operating hours.');
            $f->version++; $f->save();
            $this->audit($actor, $business, $f->id, 'facility_saved', ['before'=>$before, 'after'=>$f->toArray(), 'reason'=>$reason]);
            return $f;
        });
    }

    public function addRate($actor, $business, $facility, array $input): Rate
    {
        $this->authorize($actor, $business, 'hms.pool_settings');
        $v = Validator::make($input, [
            'name'=>'required|string|max:150', 'visitor_type'=>'required|in:in_house,external', 'mode'=>'required|in:per_person,group',
            'adult_price'=>'required|numeric|min:0|max:100000000|regex:/^\d+(\.\d{1,4})?$/',
            'child_price'=>'required|numeric|min:0|max:100000000|regex:/^\d+(\.\d{1,4})?$/',
            'group_price'=>'required|numeric|min:0|max:100000000|regex:/^\d+(\.\d{1,4})?$/',
            'min_people'=>'required|integer|min:1|max:10000', 'max_people'=>'required|integer|gte:min_people|max:10000',
            'effective_from'=>'required|date_format:Y-m-d', 'effective_to'=>'required|date_format:Y-m-d|after_or_equal:effective_from',
            'tax_id'=>'nullable|integer', 'service_percent'=>'required|numeric|between:0,100|regex:/^\d+(\.\d{1,4})?$/',
            'complimentary'=>'required|boolean', 'complimentary_reason'=>'nullable|required_if:complimentary,1|string|max:255',
        ])->validate();
        return DB::transaction(function () use ($actor, $business, $facility, $v) {
            $f = $this->facilities($actor, $business)->lockForUpdate()->findOrFail($facility);
            abort_unless(in_array($v['visitor_type'], $f->visitor_types), 422, 'Visitor type is not enabled.');
            abort_if($v['max_people'] > $f->slot_capacity, 422, 'Rate group exceeds slot capacity.');
            if (!empty($v['tax_id'])) TaxRate::where('business_id', $business)->findOrFail($v['tax_id']);
            if ($v['mode'] === 'per_person') $v['group_price'] = 0;
            else $v['adult_price'] = $v['child_price'] = 0;
            $zero = $v['mode'] === 'group' ? $this->units($v['group_price']) === 0 : min($this->units($v['adult_price']), $this->units($v['child_price'])) === 0;
            abort_if($zero && (!$v['complimentary'] || empty(trim($v['complimentary_reason'] ?? ''))), 422, 'Zero charges require an explicit complimentary rule and reason.');
            $r = Rate::create($v + ['facility_id'=>$f->id, 'business_id'=>$business]);
            $this->audit($actor, $business, $f->id, 'rate_created', $r->toArray()); return $r;
        });
    }

    public function disableRate($actor, $business, $facility, array $input): void
    {
        $this->authorize($actor, $business, 'hms.pool_settings');
        $v = Validator::make($input, ['rate_id'=>'required|integer', 'version'=>'required|integer|min:1', 'reason'=>'required|string|max:1000'])->validate();
        DB::transaction(function () use ($actor, $business, $facility, $v) {
            $f = $this->facilities($actor, $business)->lockForUpdate()->findOrFail($facility);
            $r = Rate::where('facility_id', $f->id)->lockForUpdate()->findOrFail($v['rate_id']);
            abort_unless($r->version === (int)$v['version'], 409); abort_unless($r->active, 422);
            $r->active = false; $r->version++; $r->save();
            $this->audit($actor, $business, $f->id, 'rate_disabled', $v);
        });
    }

    public function slots(Facility $f, string $date, bool $checkWeekday = true, ?string $timezone = null): array
    {
        $zone = $timezone ?: $this->timezone($f->business_id);
        $open = Clock::createFromFormat('!Y-m-d H:i', $date.' '.$f->opens, $zone);
        if ($checkWeekday && !in_array($open->isoWeekday(), $f->weekdays)) return [];
        $close = Clock::createFromFormat('!Y-m-d H:i', $date.' '.$f->closes, $zone);
        if ($close <= $open) $close = $close->addDay();
        $slots = [];
        for ($start = $open; $start->addMinutes($f->slot_minutes) <= $close; $start = $start->addMinutes($f->slot_minutes + $f->buffer_minutes)) {
            $end = $start->addMinutes($f->slot_minutes);
            $slots[] = ['key'=>$start->utc()->format('Y-m-d H:i:s'), 'start'=>$start->utc()->format('Y-m-d H:i:s'),
                'end'=>$end->utc()->format('Y-m-d H:i:s'), 'buffered_end'=>$end->addMinutes($f->buffer_minutes)->utc()->format('Y-m-d H:i:s'),
                'label'=>$start->format('d M H:i').' – '.$end->format('d M H:i')];
        }
        return $slots;
    }

    public function availability(Facility $f, array $slot, bool $locked = false, ?int $excludeBooking = null): array
    {
        $closures = DB::table('hms_pool_closures')->where('facility_id', $f->id)->where('starts_at', '<', $slot['buffered_end'])->where('ends_at', '>', $slot['start']);
        if(\Illuminate\Support\Facades\Schema::hasTable('hms_pool_holds'))$closures->whereNull('released_at');
        $bookings = Booking::where('facility_id', $f->id)->where('status', 'reserved')->where('starts_at', '<', $slot['buffered_end'])->where('buffered_end', '>', $slot['start']);
        if ($excludeBooking) $bookings->where('id','!=',$excludeBooking);
        // Current reads are essential under InnoDB REPEATABLE READ: permission/location
        // queries can establish a snapshot before this transaction waits on the facility.
        if ($locked) { $closures->lockForUpdate(); $bookings->lockForUpdate(); }
        $closed = (bool)$closures->first(); $rows = $bookings->get();
        if(\Illuminate\Support\Facades\Schema::hasTable('hms_pool_holds'))$closed=$closed || (bool)app(PoolSafety::class)->holds($f->id,$locked)->first();
        // Peak simultaneous party size, with half-open intervals. End events precede starts.
        $events = [];
        foreach ($rows as $b) { $events[] = [max($b->starts_at, $slot['start']), (int)$b->people]; $events[] = [min($b->buffered_end, $slot['buffered_end']), -(int)$b->people]; }
        usort($events, fn($a,$b) => strcmp($a[0], $b[0]) ?: $a[1] <=> $b[1]);
        $peak = $count = 0; foreach ($events as $event) { $count += $event[1]; $peak = max($peak, $count); }
        return ['closed'=>$closed, 'reserved'=>$peak, 'remaining'=>$closed ? 0 : max(0, min($f->capacity, $f->slot_capacity) - $peak)];
    }

    private function units($decimal): int
    {
        $p = explode('.', (string)$decimal, 2);
        return ((int)$p[0] * 10000) + (int)str_pad($p[1] ?? '', 4, '0');
    }

    private function decimal(int $units): string { return sprintf('%d.%04d', intdiv($units, 10000), $units % 10000); }

    private function percentage(int $amount, $percent): int
    {
        $rate = $this->units($percent);
        // Split before multiplying to retain exact four-place rounding without
        // overflowing integers for the maximum permitted party and price.
        return intdiv($amount, 1000000) * $rate + intdiv(($amount % 1000000) * $rate + 500000, 1000000);
    }

    public function quote($actor, $business, array $input, bool $locked = false): array
    {
        $this->authorize($actor, $business, 'hms.pool_book');
        $v = Validator::make($input, [
            'facility_id'=>'required|integer', 'rate_id'=>'required|integer', 'operating_date'=>'required|date_format:Y-m-d',
            'slot'=>'required|string|max:30', 'contact_id'=>'required|integer', 'stay_id'=>'nullable|integer',
            'visitor_type'=>'required|in:in_house,external', 'adults'=>'required|integer|between:0,10000', 'children'=>'required|integer|between:0,10000',
            'walkin'=>'sometimes|boolean',
        ])->validate();
        $facilities = $this->facilities($actor, $business);
        if ($locked) $facilities->lockForUpdate();
        $f = $facilities->findOrFail($v['facility_id']);
        app(PoolSafety::class)->assertNoHold($f->id,$locked);
        abort_unless($f->active && $this->locations($actor, $business)->where('id', $f->location_id)->exists(), 422, 'Facility/location is inactive.');
        $contacts = $this->contacts($actor, $business)->where('contacts.id', $v['contact_id']);
        if ($locked) $contacts->lockForUpdate();
        $contacts->firstOrFail();
        abort_unless(in_array($v['visitor_type'], $f->visitor_types), 422, 'Visitor type is not enabled.');
        if ($v['visitor_type'] === 'in_house') {
            $stays = $this->stays($business, $v['contact_id'])->where('id', $v['stay_id'] ?? 0);
            if ($locked) $stays->lockForUpdate();
            abort_unless(!empty($v['stay_id']) && $stays->first(), 422, 'Select an active checked-in stay for this guest.');
        } else abort_if(!empty($v['stay_id']), 422, 'External reservations cannot link an in-house stay.');
        $localNow = Clock::now($this->timezone($business));
        abort_if($v['operating_date'] < $localNow->subDay()->toDateString() || $v['operating_date'] > $localNow->addYear()->toDateString(), 422, 'Choose an operating date within the next year.');
        $slot = collect($this->slots($f, $v['operating_date']))->firstWhere('key', $v['slot']);
        $walkin=!empty($v['walkin']);$utcNow=Clock::now('UTC')->format('Y-m-d H:i:s');
        if($walkin)$this->authorize($actor,$business,'hms.pool_reception');
        abort_unless($slot && ($walkin ? ($f->allow_walkins && $slot['start']<=$utcNow && $utcNow<$slot['end']) : $slot['start']>$utcNow),422,'Choose a future session, or an enabled walk-in session currently open.');
        $rates = Rate::where('business_id', $business)->where('facility_id', $f->id)->where('active', true);
        if ($locked) $rates->lockForUpdate();
        $r = $rates->findOrFail($v['rate_id']);
        $people = (int)$v['adults'] + (int)$v['children'];
        abort_unless($people >= $r->min_people && $people <= $r->max_people && $r->visitor_type === $v['visitor_type'] &&
            $r->effective_from <= $v['operating_date'] && $r->effective_to >= $v['operating_date'], 422, 'Rate does not apply to this date, visitor type or party size.');
        $available = $this->availability($f, $slot, $locked);
        abort_if($available['closed'] || $available['remaining'] < $people, 422, 'Session is closed or has insufficient remaining capacity.');
        if($walkin){
            $visits=DB::table('hms_pool_attendances as visits')->join('hms_pool_bookings as bookings','bookings.id','=','visits.booking_id')->where('visits.facility_id',$f->id)->where('bookings.buffered_end','<=',$utcNow);
            if($locked)$visits->lockForUpdate();$overdue=$visits->get(['visits.adults','visits.children','visits.exited_adults','visits.exited_children'])->sum(fn($a)=>$a->adults+$a->children-$a->exited_adults-$a->exited_children);
            abort_if($available['reserved']+$people+$overdue>$f->capacity,422,'Actual overdue occupancy leaves insufficient walk-in capacity.');
        }
        $base = $r->mode === 'group' ? $this->units($r->group_price) : $this->units($r->adult_price) * (int)$v['adults'] + $this->units($r->child_price) * (int)$v['children'];
        $service = $this->percentage($base, $r->service_percent);
        $taxes = TaxRate::where('business_id', $business);
        if ($locked) $taxes->lockForUpdate();
        $tax = empty($r->tax_id) ? null : $taxes->findOrFail($r->tax_id);
        abort_if($tax && ($tax->amount < 0 || $tax->amount > 100), 422, 'Tax percentage must be between 0 and 100.');
        $taxAmount = $this->percentage($base + $service, $tax->amount ?? 0);
        $currency = DB::table('business')->join('currencies', 'currencies.id', '=', 'business.currency_id')->where('business.id', $business)->first(['currencies.id','currencies.code','currencies.symbol']);
        abort_unless($currency, 422, 'Configure the business currency first.');
        $snapshot = ['facility'=>$f->toArray(), 'rate'=>$r->toArray(), 'timezone'=>$this->timezone($business),
            'currency'=>(array)$currency,
            'tax'=>$tax ? ['id'=>$tax->id, 'name'=>$tax->name, 'percent'=>(string)$tax->amount] : null,
            'base'=>$this->decimal($base), 'service'=>$this->decimal($service), 'tax_amount'=>$this->decimal($taxAmount),
            'total'=>$this->decimal($base+$service+$taxAmount), 'tax_basis'=>'Exclusive tax on base plus service charge',
            'operations_policy'=>PoolReception::POLICY,
            'policy'=>'Reservation holds capacity. Payment pending; admission and collection handled separately.'];
        foreach ($v as $key=>$value) $v[$key] = (string)($value ?? '');
        $token = hash('sha256', json_encode([$snapshot, $slot, $v]));
        return compact('snapshot', 'token', 'slot', 'available', 'people');
    }

    public function reserve($actor, $business, array $input): Booking
    {
        $this->authorize($actor, $business, 'hms.pool_book');
        $v = Validator::make($input, [
            'facility_id'=>'required|integer', 'creation_key'=>'required|uuid', 'quote_token'=>'required|string|size:64',
            'source'=>'required|string|max:80', 'notes'=>'nullable|string|max:3000', 'policy_ack'=>'required|accepted',
        ])->validate();
        // Normalize only the accepted request fields, independent of form ordering/CSRF tokens.
        $keys = ['facility_id','rate_id','operating_date','slot','contact_id','stay_id','visitor_type','adults','children','source','notes','quote_token','walkin'];
        $payload = []; foreach ($keys as $k) $payload[$k] = (string)($input[$k] ?? '');
        $fingerprint = hash('sha256', json_encode($payload));
        return DB::transaction(function () use ($actor, $business, $input, $v, $fingerprint) {
            $f = $this->facilities($actor, $business)->lockForUpdate()->findOrFail($v['facility_id']);
            $existing = Booking::where('business_id', $business)->where('creation_key', $v['creation_key'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->fingerprint === $fingerprint && (int)$existing->created_by === (int)$actor->id, 409, 'Creation key was already used.');
                $this->contacts($actor, $business)->where('contacts.id', $existing->contact_id)->firstOrFail();
                return $existing;
            }
            // Share the native stay lock with checkout so an in-house reservation cannot race checkout.
            if (!empty($input['stay_id'])) DB::table('transactions')->where('business_id', $business)->where('id', $input['stay_id'])->lockForUpdate()->first();
            $q = $this->quote($actor, $business, $input, true);
            abort_unless(hash_equals($q['token'], $v['quote_token']), 409, 'Price or setup changed. Check the quote again.');
            $b = Booking::create([
                'business_id'=>$business, 'facility_id'=>$f->id, 'contact_id'=>$input['contact_id'], 'stay_id'=>($input['stay_id'] ?? null) ?: null,
                'rate_id'=>$input['rate_id'], 'visitor_type'=>$input['visitor_type'], 'operating_date'=>$input['operating_date'],
                'starts_at'=>$q['slot']['start'], 'ends_at'=>$q['slot']['end'], 'buffered_end'=>$q['slot']['buffered_end'],
                'adults'=>$input['adults'], 'children'=>$input['children'], 'people'=>$q['people'], 'total'=>$q['snapshot']['total'],
                'status'=>'reserved', 'payment_status'=>'pending', 'snapshot'=>$q['snapshot'], 'source'=>$v['source'], 'notes'=>$v['notes'] ?? null,
                'walkin'=>!empty($input['walkin']),
                'version'=>1,
                'creation_key'=>$v['creation_key'], 'fingerprint'=>$fingerprint, 'created_by'=>$actor->id, 'policy_ack_at'=>Clock::now('UTC')->format('Y-m-d H:i:s'),
            ]);
            $this->audit($actor, $business, $f->id, 'reserved', ['booking_id'=>$b->id, 'people'=>$b->people, 'total'=>$b->total]);
            app(PoolAlerts::class)->record($business,$f->id,'booking',$b->id,$b->version,'reserved',$b->reference);
            return $b;
        }, 3);
    }

    public function close($actor, $business, $facility, array $input): int
    {
        $this->authorize($actor, $business, 'hms.pool_closures');
        $v = Validator::make($input, ['starts_at'=>'required|date_format:Y-m-d\TH:i', 'ends_at'=>'required|date_format:Y-m-d\TH:i|after:starts_at', 'reason'=>'required|string|max:1000'])->validate();
        return DB::transaction(function () use ($actor, $business, $facility, $v) {
            $f = $this->facilities($actor, $business)->lockForUpdate()->findOrFail($facility);
            $start = Clock::parse($v['starts_at'], $this->timezone($business))->utc()->format('Y-m-d H:i:s');
            $end = Clock::parse($v['ends_at'], $this->timezone($business))->utc()->format('Y-m-d H:i:s');
            abort_if(Booking::where('facility_id', $f->id)->where('status', 'reserved')->where('starts_at', '<', $end)->where('buffered_end', '>', $start)->lockForUpdate()->first(), 422, 'Closure overlaps reservations. Resolve affected reservations before closing.');
            $extra=[];if(\Illuminate\Support\Facades\Schema::hasTable('hms_pool_safety_logs'))$extra['inspection_after_id']=DB::table('hms_pool_safety_logs')->where('facility_id',$f->id)->where('kind','inspection')->orderByDesc('id')->lockForUpdate()->value('id')??0;
            $id = DB::table('hms_pool_closures')->insertGetId($extra+['business_id'=>$business, 'facility_id'=>$f->id, 'starts_at'=>$start, 'ends_at'=>$end, 'reason'=>$v['reason'], 'created_by'=>$actor->id, 'created_at'=>Clock::now('UTC')->format('Y-m-d H:i:s'), 'updated_at'=>Clock::now('UTC')->format('Y-m-d H:i:s')]);
            $this->audit($actor, $business, $f->id, 'closure_created', ['closure_id'=>$id] + $v);
            return $id;
        });
    }
}
