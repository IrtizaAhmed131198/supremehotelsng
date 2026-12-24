@extends('layouts.app')
@section('title','Photography Settings')
@section('content')
@include('hms::layouts.nav')
<section class="content hms-photography">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Photography Settings</h1>
    @include('hms::photography.toolbar')
    <nav class="photo-setup-tabs" aria-label="Photography setup">@foreach(['category'=>'Categories','venue'=>'Venues','rate'=>'Rates','exemption'=>'Guest Exemptions'] as $key=>$label)<a class="tw-dw-btn {{ $kind===$key ? 'tw-dw-btn-primary' : 'tw-dw-btn-outline tw-dw-btn-primary' }} tw-rounded-full" href="{{ route('hms.photography.settings',['kind'=>$key]) }}">{{ $label }}</a>@endforeach</nav>
    @component('components.widget',['title'=>($edit ? 'Edit ' : 'Add ').ucfirst($kind)])
    <p>Enter the hotel’s approved configuration. Times use {{ $zone }}. Rates and exemptions are retained as revisions; disable old rules when replacing them.</p>
    <form method="post" action="{{ route('hms.photography.settings.save',$kind) }}">@csrf
        <input type="hidden" name="id" value="{{ $edit->id ?? '' }}"><input type="hidden" name="version" value="{{ $edit->version ?? 0 }}">
        @php
            $cfg=$edit ? $edit->config : [];
            $fields=['name'=>['Name','text',$edit->name ?? ''],'active'=>['Enabled','boolean',$edit ? (int)$edit->active : 1],'sort_order'=>['Display order','number',$edit->sort_order ?? 0]];
            if($kind==='category')$fields['code']=['Category type','select','',['mobile'=>'Mobile Phone','personal'=>'Personal Camera','professional'=>'Professional Shoot','video'=>'Video','pre_wedding'=>'Pre-wedding','celebration'=>'Celebration','commercial'=>'Commercial','film_media'=>'Film / Media','other'=>'Other']];
            if($kind==='venue')$fields += [
                'location_id'=>['Accounting location','select',$edit->location_id ?? '',$locations->pluck('name','id')->all()],
                'service_variation_id'=>['Non-stock service product for billing','optional-select',$edit->service_variation_id ?? '',$services->mapWithKeys(fn($v)=>[$v->id=>$v->product->name.' / '.$v->sub_sku])->all()],
                'building_id'=>['Building (optional)','optional-select','',$buildings->pluck('name','id')->all()],
                'floor_id'=>['Floor (optional; choose matching building)','optional-select','',$floors->mapWithKeys(fn($f)=>[$f->id=>($buildings->firstWhere('id',$f->hms_building_id)->name ?? '').' / '.$f->name])->all()],
                'state'=>['Activity policy','select','',['allowed'=>'Allowed','restricted'=>'Restricted — approval required','prohibited'=>'Prohibited']],
                'approval_required'=>['Booking approval required','boolean',1], 'capacity'=>['Total capacity (participants + crew)','number',''],
                'exclusive'=>['Exclusive bookings','boolean',1], 'opens'=>['Opening time','time',''],'closes'=>['Closing time (next day if earlier)','time',''],
                'weekdays'=>['Opening weekdays','weekdays',[]], 'category_ids'=>['Allowed categories','multiple',[],$categories->where('active',true)->pluck('name','id')->all()],
                'equipment'=>['Permitted equipment names (one per line; blank = none)','optional-textarea',''],
                'blocked_dates'=>['Blocked dates (YYYY-MM-DD, one per line)','optional-textarea',''],
                'buffer_minutes'=>['Buffer after each booking (minutes)','number',0], 'rules'=>['Venue rules and permitted activities','textarea',''],
            ];
            if(in_array($kind,['rate','exemption']))$fields += [
                'venue_id'=>['Venue','select','',$venues->where('active',true)->pluck('name','id')->all()],
                'category_id'=>['Category','select','',$categories->where('active',true)->pluck('name','id')->all()],
                'effective_from'=>['Effective from','date',''],'effective_to'=>['Effective through','date',''],
                'min_minutes'=>['Minimum booking minutes','number',''],'max_minutes'=>['Maximum booking minutes','number',''],
                'priority'=>['Priority (higher wins; matching ties blocked)','number',0],
            ];
            if($kind==='rate')$fields += [
                'visitor_type'=>['Guest type','select','',['external'=>'External visitor','in_house'=>'Active hotel guest']],
                'mode'=>['Pricing basis','select','',['fixed'=>'Fixed fee','hourly'=>'Each started hour','person'=>'Per person (participants + crew)','package'=>'Package within duration band']],
                'price'=>['Base price','money',''], 'included_people'=>['People included before extras','number',0],
                'extra_person_price'=>['Extra price per person','money',0], 'included_equipment'=>['Equipment units included','number',0],
                'equipment_price'=>['Extra price per equipment unit','money',0], 'service_percent'=>['Service charge %','money',0],
                'tax_id'=>['Tax (optional; applied after service)','optional-select','',$taxes->mapWithKeys(fn($t)=>[$t->id=>$t->name.' ('.$t->amount.'%)'])->all()],
                'deposit'=>['Deposit within total (capped at quoted total)','money',0],
                'weekdays'=>['Applicable weekdays','weekdays',[]], 'special_dates'=>['Only these special dates (YYYY-MM-DD; blank = all)','optional-textarea',''],
                'grace_minutes'=>['Overtime grace minutes','number',0], 'overtime_hour_price'=>['Overtime hourly price','money',0],
            ];
            if($kind==='exemption')$fields += ['waiver_percent'=>['Guest waiver % (base + extras, before service/tax)','money',''],
                'approval_required'=>['Supervisor approval required','boolean',1],
                'eligibility'=>['Reason / description (applies to active in-house guests only)','textarea','']];
        @endphp
        <div class="row">
        @foreach($fields as $field=>$spec)
            @php [$label,$type,$default]=$spec; $value=old($field,$cfg[$field] ?? $default); $options=$spec[3] ?? []; if($type==='weekdays')$options=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday']; @endphp
            <div class="{{ str_contains($type,'textarea') || in_array($type,['multiple','weekdays']) ? 'col-sm-12' : 'col-sm-6' }} form-group">
                <label for="setup_{{ $field }}">{{ $label }}</label>
                @if($type==='boolean')<select class="form-control" id="setup_{{ $field }}" name="{{ $field }}" required><option value="1" @selected((string)$value==='1')>Yes</option><option value="0" @selected((string)$value==='0')>No</option></select>
                @elseif(in_array($type,['select','optional-select','multiple','weekdays']))
                    <select class="form-control" id="setup_{{ $field }}" name="{{ $field }}{{ in_array($type,['multiple','weekdays']) ? '[]' : '' }}" @if(in_array($type,['multiple','weekdays'])) multiple size="{{ min(7,max(3,count($options))) }}" @endif @if($type!=='optional-select') required @endif>
                        @if(!in_array($type,['multiple','weekdays']))<option value="">{{ $type==='optional-select' ? 'None' : 'Choose an option' }}</option>@endif
                        @foreach($options as $id=>$text)<option value="{{ $id }}" @selected(is_array($value) ? in_array($id,$value) : (string)$value===(string)$id)>{{ $text }}</option>@endforeach
                    </select>
                @elseif(str_contains($type,'textarea'))<textarea class="form-control" id="setup_{{ $field }}" name="{{ $field }}" rows="3" @if($type==='textarea') required @endif>{{ is_array($value) ? implode("\n",$value) : $value }}</textarea>
                @else<input class="form-control" id="setup_{{ $field }}" name="{{ $field }}" type="{{ $type==='money' ? 'number' : $type }}" value="{{ $value }}" required @if(in_array($type,['money','number'])) min="0" step="{{ $type==='money' ? '0.0001' : '1' }}" @endif @if($field==='name') maxlength="150" @endif>
                @endif
            </div>
        @endforeach
        </div>
        @if($kind==='exemption')<p>Exemptions require a valid matching paid-rate configuration and a linked active checked-in stay covering the full photography period. A full waiver does not bypass venue restrictions or required approval.</p>@endif
        @if($kind==='rate')<p>Configure a positive base price. For weekends or special dates, add a matching higher-priority rule. Hourly fees round up; each selected venue is priced separately. Use guest exemptions for approved free use.</p>@endif
        <div class="form-group"><label for="reason">Reason for change</label><input class="form-control" id="reason" name="reason" required maxlength="1000" value="{{ old('reason') }}"></div>
        <button class="tw-dw-btn tw-dw-btn-primary tw-rounded-full">Save {{ ucfirst($kind) }}</button>
        @if($edit)<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.settings',['kind'=>$kind]) }}">Cancel Edit</a>@endif
    </form>
    @endcomponent
    @component('components.widget',['title'=>'Configured '.ucfirst($kind).' Rules'])
        <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Name</th><th>Configuration</th><th>Status / revision</th><th>Actions</th></tr></thead><tbody>
        @forelse($records as $row)<tr><td>{{ $row->name }}</td><td>@if($row->location_id)<div>Location: {{ $locations->firstWhere('id',$row->location_id)->name ?? 'Unavailable' }}</div>@endif<details><summary>View configuration</summary><dl>@foreach($row->config as $key=>$value)<dt>{{ ucwords(str_replace('_',' ',$key)) }}</dt><dd>@if($key==='venue_id'){{ $venues->firstWhere('id',$value)->name ?? '#'.$value }}@elseif($key==='category_id'){{ $categories->firstWhere('id',$value)->name ?? '#'.$value }}@elseif(is_array($value)){{ implode(', ',$value) ?: 'None' }}@elseif(is_bool($value)){{ $value ? 'Yes' : 'No' }}@else{{ $value ?? 'None' }}@endif</dd>@endforeach</dl></details></td><td>{{ $row->active ? 'Enabled' : 'Disabled' }} &middot; v{{ $row->version }}</td><td>
        @if(in_array($kind,['category','venue']))<a class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full" href="{{ route('hms.photography.settings',['kind'=>$kind,'edit'=>$row->id]) }}">Edit</a>
        @elseif($row->active)<form method="post" action="{{ route('hms.photography.settings.disable',[$kind,$row->id]) }}">@csrf<input type="hidden" name="version" value="{{ $row->version }}"><label for="disable_{{ $row->id }}">Disable reason</label><input class="form-control" name="reason" id="disable_{{ $row->id }}" required maxlength="1000"><button class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-primary tw-rounded-full">Disable Rule</button></form>@endif</td></tr>
        @empty<tr><td colspan="4">No configuration saved yet.</td></tr>@endforelse
        </tbody></table></div>{{ $records->links() }}
    @endcomponent
    @component('components.widget',['title'=>'Recent configuration history'])<ul>@forelse($history as $event)@php $detail=json_decode($event->details,true); @endphp<li>{{ $event->created_at }} &middot; Staff #{{ $event->actor_id }} &middot; {{ ucwords(str_replace('_',' ',$event->action)) }} &middot; {{ $detail['reason'] ?? '' }}</li>@empty<li>No changes recorded.</li>@endforelse</ul>@endcomponent
</section>
@endsection
