<?php

// CLI-only, local-only presentation tenant. No existing hotel records are edited.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\{DB,Schema,Hash,Auth};
use Illuminate\Support\Str;
use Carbon\CarbonImmutable as Clock;
use App\{Business,User,Contact,Product,InvoiceScheme,InvoiceLayout};
use App\Utils\{BusinessUtil,ModuleUtil};
use Spatie\Permission\Models\{Permission,Role};
use Modules\Hms\Services\{PoolService,PoolReception,PhotographySettings,PhotographyBooking,PhotographyWorkflow,HousekeepingOptions,HousekeepingService,HousekeepingInspectionService,HousekeepingTaskService};

$name='DEMO - Hotel Presentation';
$manifestPath=storage_path('app/hms-presentation-demo-manifest.json');
$credentialsPath=storage_path('app/hms-presentation-demo-credentials.json');
$stage='environment';$lock=false;$pendingCredentials=false;
try {
    $driver=DB::getDriverName();$host=config('database.connections.'.config('database.default').'.host');
    if (!app()->environment('local') || $driver!=='mysql' || !in_array($host,['127.0.0.1','localhost','::1'],true)) throw new RuntimeException('This script only supports the confirmed local MySQL environment.');
    if (app(ModuleUtil::class)->isSuperadminInstalled()) throw new RuntimeException('Subscription-managed installations need a separately approved demo business setup.');
    if (!in_array('--apply',$argv,true)) {
        echo "DRY RUN: create one isolated DEMO business, four demo users, fictional rooms/customers, Pool/Photo setup and sample bookings.\n";
        echo "No real safety readings, stock opening counts or existing hotel mutations. Use --apply to create.\n";exit(0);
    }
    $lock=(bool)DB::selectOne('SELECT GET_LOCK(?,0) AS acquired',['hms_presentation_demo_v1'])->acquired;
    if (!$lock) throw new RuntimeException('Another demo setup is running.');
    if (is_file($manifestPath)) {
        $saved=json_decode(file_get_contents($manifestPath),true,512,JSON_THROW_ON_ERROR);
        if (!Business::whereKey($saved['business_id'])->where('name',$name)->exists() || !is_file($credentialsPath)) throw new RuntimeException('Existing demo manifest needs review; no records were changed.');
        echo json_encode(['status'=>'already_created','business_id'=>$saved['business_id'],'manifest'=>$manifestPath,'credentials'=>$credentialsPath],JSON_PRETTY_PRINT).PHP_EOL;exit(0);
    }
    if (Business::where('name',$name)->exists() || User::where('username','like','demo.hotel.%')->exists() || is_file($credentialsPath)) throw new RuntimeException('Demo identity already exists without a completed manifest; review before retrying.');
    $source=Business::findOrFail(1);$today=Clock::now($source->time_zone);$date=$today->addDay()->toDateString();
    $existingIds=Business::pluck('id')->all();
    $snapshot=function()use($existingIds){
        $result=[];
        foreach(Schema::getAllTables() as $table){
            $table=(array)$table;$table=(string)array_values($table)[0];
            if(Schema::hasColumn($table,'business_id') && Schema::hasColumn($table,'id'))
                $result[$table]=hash('sha256',json_encode(DB::table($table)->whereIn('business_id',$existingIds)->orderBy('id')->get()));
        }
        $result['business']=hash('sha256',json_encode(DB::table('business')->whereIn('id',$existingIds)->orderBy('id')->get()));
        return $result;
    };
    $before=$snapshot();$credentials=[];$reason='DEMO ONLY - fictional presentation data, not hotel operating configuration';
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $stage='begin transaction';DB::beginTransaction();
    $makeUser=function($username,$label,$business=null)use(&$credentials){
        $password=bin2hex(random_bytes(10)).'Aa!';
        $user=User::create(['first_name'=>$label,'last_name'=>'DEMO','username'=>$username,'email'=>$username.'@example.invalid',
            'password'=>Hash::make($password),'language'=>'en','business_id'=>$business,'status'=>'active','allow_login'=>1,'user_type'=>'user','selected_contacts'=>0]);
        $credentials[]=['username'=>$username,'password'=>$password,'role'=>$label];return $user;
    };
    $stage='demo business';$manager=$makeUser('demo.hotel.manager','Presentation Manager');
    $business=app(BusinessUtil::class)->createNewBusiness(['name'=>$name,'owner_id'=>$manager->id,'currency_id'=>$source->currency_id,
        'time_zone'=>$source->time_zone,'start_date'=>$today->toDateString(),'fy_start_month'=>1,'accounting_method'=>'fifo',
        'stop_selling_before'=>0,'weighing_scale_setting'=>[],'enabled_modules'=>['purchases','add_sale','pos_sale','stock_transfers','stock_adjustment','expenses'],
        'date_format'=>'d/m/Y','time_format'=>'24','currency_precision'=>2,'quantity_precision'=>2,'is_active'=>1,
        'email_settings'=>[],'sms_settings'=>[],'common_settings'=>[],'created_by'=>$manager->id]);
    $bid=(int)$business->id;$manager->business_id=$bid;$manager->save();
    foreach(['sell.view','sell.create','sell.update','sell.delete','sell.payments','access_all_locations','view_cash_register','close_cash_register'] as $p)Permission::findOrCreate($p,'web');
    app(BusinessUtil::class)->newBusinessDefaultResources($bid,$manager->id);
    InvoiceScheme::where('business_id',$bid)->update(['name'=>'DEMO invoices','prefix'=>'DEMO-','number_type'=>'sequential','total_digits'=>5]);
    InvoiceLayout::where('business_id',$bid)->update(['name'=>'DEMO presentation receipts','header_text'=>'DEMO ONLY - no real payment or admission','footer_text'=>'Fictional presentation business. Not a live hotel receipt.']);
    $manager=$manager->fresh();Auth::setUser($manager);
    session(['user'=>['id'=>$manager->id,'business_id'=>$bid],'business'=>$business,'currency'=>['id'=>$source->currency_id,'code'=>$source->currency->code,'symbol'=>$source->currency->symbol,'decimal_separator'=>'.','thousand_separator'=>',']]);
    request()->setLaravelSession(app('session.store'));request()->setUserResolver(fn()=>Auth::user());
    config(['app.timezone'=>$source->time_zone]);date_default_timezone_set($source->time_zone);
    $stage='location and products';
    $location=app(BusinessUtil::class)->addLocation($bid,['name'=>'DEMO Presentation Location','landmark'=>'Fictional presentation venue','city'=>'Demo City','state'=>'Demo State','zip_code'=>'DEMO','country'=>'Nigeria']);
    $location->default_payment_accounts=json_encode(['cash'=>['is_enabled'=>1,'account'=>null]]);$location->save();
    Permission::findOrCreate('location.'.$location->id,'web');
    $unit=DB::table('units')->where('business_id',$bid)->value('id');
    $service=function($label,$sku)use($bid,$manager,$unit,$location){
        $p=Product::create(['name'=>$label,'business_id'=>$bid,'type'=>'single','unit_id'=>$unit,'enable_stock'=>0,'sku'=>$sku,'barcode_type'=>'C128','tax_type'=>'exclusive','created_by'=>$manager->id,'is_inactive'=>0,'not_for_selling'=>0]);
        $pv=$p->product_variations()->create(['name'=>'DUMMY','is_dummy'=>1]);
        $v=$pv->variations()->create(['name'=>'DUMMY','product_id'=>$p->id,'sub_sku'=>$sku,'default_purchase_price'=>0,'dpp_inc_tax'=>0,'profit_percent'=>0,'default_sell_price'=>0,'sell_price_inc_tax'=>0]);
        $p->product_locations()->attach($location->id);return $v;
    };
    $poolProduct=$service('DEMO Pool Admission Service','DEMO-POOL-'.$bid);
    $photoProduct=$service('DEMO Photography Service','DEMO-PHOTO-'.$bid);
    $stage='demo staff roles';
    $cleaner=$makeUser('demo.hotel.cleaner','Housekeeper',$bid);$cashier=$makeUser('demo.hotel.cashier','Reception and Cashier',$bid);$security=$makeUser('demo.hotel.security','Permit Verification',$bid);
    $grant=function($user,$label,$permissions)use($bid){
        foreach($permissions as $p)Permission::findOrCreate($p,'web');
        $role=Role::create(['name'=>'DEMO '.$label.'#'.$bid,'guard_name'=>'web','business_id'=>$bid]);$role->syncPermissions($permissions);$user->assignRole($role);$user->unsetRelation('roles');$user->unsetRelation('permissions');
    };
    $grant($cleaner,'Housekeeper',['access_all_locations','hms.housekeeping_tasks_own','hms.housekeeping_tasks_update_own']);
    $grant($cashier,'Reception Cashier',['access_all_locations','customer.view','sell.view','sell.create','sell.payments',
        'hms.pool_view','hms.pool_book','hms.pool_reception','hms.pool_collect','hms.pool_reports',
        'hms.photography_view','hms.photography_book','hms.photography_collect','hms.photography_permit','hms.photography_sessions','hms.photography_reports','hms.photography_financial_reports']);
    $grant($security,'Security',['hms.photography_verify']);
    $stage='demo customers';$customers=[];
    foreach(['DEMO Alex Visitor','DEMO Family Visitor','DEMO Studio Team'] as $i=>$label)$customers[]=Contact::create(['business_id'=>$bid,'type'=>'customer','name'=>$label,'contact_id'=>'DEMO-C'.($i+1),'created_by'=>$manager->id,'contact_status'=>'active','is_default'=>0]);
    $stage='demo housekeeping';
    $building=\Modules\Hms\Entities\HmsBuilding::create(['business_id'=>$bid,'name'=>'DEMO Wing','location'=>'Presentation only; not an accounting mapping']);
    $floor=\Modules\Hms\Entities\HmsFloor::create(['business_id'=>$bid,'hms_building_id'=>$building->id,'name'=>'DEMO First Floor']);
    $type=\Modules\Hms\Entities\HmsRoomType::create(['business_id'=>$bid,'type'=>'DEMO Executive','no_of_adult'=>2,'no_of_child'=>1,'max_occupancy'=>3,'hms_floor_id'=>$floor->id,'created_by'=>$manager->id,'description'=>'Fictional room type for presentation']);
    $rooms=[];foreach(['DEMO-101','DEMO-102','DEMO-103'] as $number)$rooms[]=\Modules\Hms\Entities\HmsRoom::create(['hms_room_type_id'=>$type->id,'room_number'=>$number]);
    app(HousekeepingOptions::class)->save($manager,$bid,['version'=>0,'task_types'=>HousekeepingTaskService::TYPES,'priorities'=>HousekeepingTaskService::PRIORITIES,'default_due_minutes'=>30,'expected_minutes'=>20,'notifications_enabled'=>false,'qr_enabled'=>false,'reason'=>$reason]);
    app(HousekeepingInspectionService::class)->savePolicy($manager,$bid,['version'=>0,'allow_self_inspection'=>false,'require_ready_checkin'=>true,'checkout_due_minutes'=>0,'reason'=>$reason]);
    app(HousekeepingInspectionService::class)->saveChecklist($manager,$bid,['name'=>'DEMO room inspection','room_type_id'=>$type->id,'items'=>"DEMO bedding review\nDEMO bathroom review\nDEMO amenities review",'active'=>true,'reason'=>$reason]);
    app(HousekeepingService::class)->transition($manager,$bid,$rooms[0]->id,['action'=>'release','version'=>0,'notes'=>$reason,'reason'=>$reason]);
    $tasks=[];
    foreach([1,2] as $i){
        $task=app(HousekeepingTaskService::class)->create($manager,$bid,['rooms'=>[$rooms[$i]->id],'creation_key'=>(string)Str::uuid(),'type'=>'stayover','priority'=>$i===1?'normal':'high','due_at'=>$today->addHours(1)->format('Y-m-d\TH:i'),'expected_minutes'=>20,'instructions'=>$reason,'assignee_id'=>$cleaner->id])->first();
        if($i===2){foreach(['accept','start','complete'] as $action){app(HousekeepingTaskService::class)->transition($cleaner,$bid,$task->id,['action'=>$action,'version'=>$task->fresh()->version,'notes'=>$reason]);}}
        $tasks[]=$task->fresh()->only(['id','status','hms_room_id']);
    }
    $stage='pool setup';$pool=app(PoolService::class);
    $facility=$pool->saveFacility($manager,$bid,['version'=>0,'name'=>'DEMO Leisure Pool','location_id'=>$location->id,'capacity'=>20,'slot_capacity'=>10,
        'opens'=>'08:00','closes'=>'22:00','weekdays'=>[1,2,3,4,5,6,7],'visitor_types'=>['external','in_house'],'slot_minutes'=>60,'buffer_minutes'=>15,
        'active'=>true,'service_variation_id'=>$poolProduct->id,'allow_walkins'=>false,'notifications_enabled'=>false,'session_warning_minutes'=>null,'reason'=>$reason]);
    $poolRates=[];
    foreach(['external'=>['5000','2500'],'in_house'=>['3000','1500']] as $visitor=>$prices)$poolRates[$visitor]=$pool->addRate($manager,$bid,$facility->id,[
        'name'=>'DEMO '.$visitor.' per person','visitor_type'=>$visitor,'mode'=>'per_person','adult_price'=>$prices[0],'child_price'=>$prices[1],'group_price'=>'0','min_people'=>1,'max_people'=>10,
        'effective_from'=>$today->toDateString(),'effective_to'=>$today->addYear()->toDateString(),'tax_id'=>null,'service_percent'=>'0','complimentary'=>false,'complimentary_reason'=>null,'reason'=>$reason]);
    $poolBookings=[];$slots=$pool->slots($facility,$date);
    foreach([[0,2,1],[1,1,0]] as $i=>[$slotIndex,$adults,$children]){
        $input=['facility_id'=>$facility->id,'rate_id'=>$poolRates['external']->id,'operating_date'=>$date,'slot'=>$slots[$slotIndex]['key'],'contact_id'=>$customers[$i]->id,'visitor_type'=>'external','adults'=>$adults,'children'=>$children];
        $quote=$pool->quote($manager,$bid,$input);
        $booking=$pool->reserve($manager,$bid,$input+['creation_key'=>(string)Str::uuid(),'quote_token'=>$quote['token'],'source'=>'DEMO presentation','notes'=>$reason,'policy_ack'=>1]);
        if($i===1)app(PoolReception::class)->run($manager,$bid,$booking->id,['action'=>'collect','operation_id'=>(string)Str::uuid(),'version'=>$booking->fresh()->version,'reason'=>$reason,'amount'=>$booking->total,'method'=>'cash']);
        $poolBookings[]=$booking->fresh()->only(['id','operating_date','starts_at','ends_at','adults','children','total','status','payment_status']);
    }
    $stage='photography setup';$settings=app(PhotographySettings::class);$photo=app(PhotographyBooking::class);
    $common=['version'=>0,'active'=>true,'sort_order'=>0,'reason'=>$reason];$categories=[];
    foreach(['mobile'=>'DEMO Mobile Phone','professional'=>'DEMO Professional Shoot','video'=>'DEMO Video'] as $code=>$label)$categories[$code]=$settings->save($manager,$bid,'category',$common+['name'=>$label,'code'=>$code]);
    $venues=[];
    foreach(['garden'=>['DEMO Garden',false,12],'terrace'=>['DEMO Terrace',true,8]] as $key=>[$label,$approval,$capacity])$venues[$key]=$settings->save($manager,$bid,'venue',$common+[
        'name'=>$label,'location_id'=>$location->id,'service_variation_id'=>$photoProduct->id,'building_id'=>$building->id,'floor_id'=>$floor->id,'state'=>$approval?'restricted':'allowed','approval_required'=>$approval,
        'capacity'=>$capacity,'exclusive'=>true,'opens'=>'08:00','closes'=>'22:00','weekdays'=>[1,2,3,4,5,6,7],'category_ids'=>array_values(array_map(fn($c)=>$c->id,$categories)),
        'equipment'=>['Camera','Tripod','Light'],'blocked_dates'=>[],'buffer_minutes'=>15,'rules'=>'DEMO ONLY: fictional presentation venue. Booking holds participants plus crew; keep within reserved times.']);
    $photoRates=[];
    foreach($venues as $venue)foreach($categories as $code=>$category)foreach(['external','in_house'] as $visitor){
        $price=['mobile'=>'2000','professional'=>'15000','video'=>'20000'][$code];
        $row=$settings->save($manager,$bid,'rate',$common+['name'=>'DEMO '.$venue->name.' '.$code.' '.$visitor,
            'venue_id'=>$venue->id,'category_id'=>$category->id,'effective_from'=>$today->toDateString(),'effective_to'=>$today->addYear()->toDateString(),
            'min_minutes'=>15,'max_minutes'=>240,'priority'=>0,'visitor_type'=>$visitor,'mode'=>$code==='mobile'?'fixed':'hourly','price'=>$price,
            'included_people'=>4,'extra_person_price'=>'1000','included_equipment'=>2,'equipment_price'=>'500','service_percent'=>'0','tax_id'=>null,'deposit'=>'0',
            'weekdays'=>[1,2,3,4,5,6,7],'special_dates'=>[],'grace_minutes'=>10,'overtime_hour_price'=>$code==='mobile'?'2000':'6000']);
        $photoRates[]=['id'=>$row->id,'venue'=>$venue->name,'category'=>$category->name,'visitor_type'=>$visitor,'config'=>$row->config];
    }
    $exemption=$settings->save($manager,$bid,'exemption',$common+['name'=>'DEMO active guest mobile inclusion','venue_id'=>$venues['garden']->id,'category_id'=>$categories['mobile']->id,
        'effective_from'=>$today->toDateString(),'effective_to'=>$today->addYear()->toDateString(),'min_minutes'=>15,'max_minutes'=>60,'priority'=>0,'waiver_percent'=>'100','approval_required'=>true,
        'eligibility'=>'DEMO only: active checked-in in-house guest mobile session, subject to authorised full exemption clearance.']);
    $stage='photography sample bookings';$photoBookings=[];
    foreach([['garden','mobile',10],['terrace','professional',12],['garden','video',15]] as $i=>[$venueKey,$code,$hour]){
        $start=Clock::parse($date.' '.$hour.':00:00',$source->time_zone);
        $input=['category_id'=>$categories[$code]->id,'venue_ids'=>[$venues[$venueKey]->id],'contact_id'=>$customers[$i]->id,'stay_id'=>null,'visitor_type'=>'external',
            'starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->addHour()->format('Y-m-d\TH:i'),'people'=>2,'crew'=>$code==='mobile'?0:1,'equipment'=>[['name'=>'Camera','quantity'=>1]]];
        $quote=$photo->quote($manager,$bid,$input);
        $booking=$photo->reserve($manager,$bid,$input+['creation_key'=>(string)Str::uuid(),'quote_token'=>$quote['token'],'activity'=>'DEMO client presentation - '.$code,'notes'=>$reason,'policy_ack'=>1]);
        if($i===2){
            foreach(['collect','issue'] as $action)app(PhotographyWorkflow::class)->run($manager,$bid,$booking->id,['action'=>$action,'operation_id'=>(string)Str::uuid(),'version'=>$booking->fresh()->version,'reason'=>$reason,'amount'=>$booking->total,'method'=>'cash']);
        }
        $photoBookings[]=$booking->fresh()->only(['id','operating_date','starts_at','ends_at','total','status','payment_status','sale_id']);
    }
    $stage='isolation verification';
    if($before!==$snapshot())throw new RuntimeException('Existing hotel data changed during setup; demo transaction will roll back.');
    if(DB::table('hms_pool_attendances')->where('business_id',$bid)->exists() || DB::table('hms_pool_safety_logs')->where('business_id',$bid)->exists())throw new RuntimeException('Demo must not fabricate Pool admission or actual safety checks.');
    foreach($credentials as $entry){$user=User::where('username',$entry['username'])->firstOrFail();if(!Hash::check($entry['password'],$user->password) || (int)$user->business_id!==$bid)throw new RuntimeException('Demo account verification failed.');}
    if(!$security->fresh()->can('hms.photography_verify') || $security->fresh()->can('hms.photography_settings'))throw new RuntimeException('Security role verification failed.');
    $manifest=['created_at_utc'=>gmdate('c'),'business_id'=>$bid,'business_name'=>$name,'login_url'=>rtrim(config('app.url'),'/').'/login','currency'=>$source->currency->code,'timezone'=>$source->time_zone,
        'presentation_date'=>$date,'location'=>['id'=>$location->id,'name'=>$location->name],'users'=>array_map(fn($c)=>array_diff_key($c,['password'=>true]),$credentials),
        'customers'=>array_map(fn($c)=>$c->only(['id','name','contact_id']),$customers),'room_numbers'=>array_map(fn($r)=>$r->room_number,$rooms),'tasks'=>$tasks,
        'pool_facility'=>$facility->toArray(),'pool_rates'=>array_map(fn($r)=>$r->toArray(),$poolRates),'pool_bookings'=>$poolBookings,
        'photo_categories'=>array_map(fn($r)=>$r->toArray(),$categories),'photo_venues'=>array_map(fn($r)=>$r->toArray(),$venues),'photo_rates'=>$photoRates,'photo_exemption'=>$exemption->toArray(),'photo_bookings'=>$photoBookings,
        'pool_safety'=>'Not configured; no invented safety limits/readings/attendance. Admission remains blocked until approved setup and valid opening check.',
        'limitations'=>['Fictional local demo tenant only; not production setup or operational acceptance.','Money records are simulated cash entries in the separate demo business, no real money movement.','No stock opening/consumption posted.','No in-house stay seeded: full exemption configuration can be shown; eligibility still requires an actual demo checked-in stay.','Notifications and QR disabled. Timed permits are upcoming until their saved session window.'],
        'existing_hotels_unchanged'=>true];
    $stage='private credentials';
    if(file_put_contents($credentialsPath,json_encode(['business_id'=>$bid,'business_name'=>$name,'accounts'=>$credentials],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('Could not write private credentials.');
    $pendingCredentials=true;
    $stage='commit';DB::commit();$pendingCredentials=false;
    if(file_put_contents($manifestPath,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('Demo committed; manifest write needs recovery.');
    echo json_encode(['status'=>'created','business_id'=>$bid,'business_name'=>$name,'presentation_date'=>$date,'manifest'=>$manifestPath,'credentials'=>$credentialsPath,'existing_hotels_unchanged'=>true],JSON_PRETTY_PRINT).PHP_EOL;
} catch(Throwable $e) {
    if(DB::transactionLevel())DB::rollBack();
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    if($pendingCredentials && is_file($credentialsPath))unlink($credentialsPath);
    file_put_contents(storage_path('app/hms-presentation-demo-error.txt'),$stage.PHP_EOL.(string)$e);
    fwrite(STDERR,'Stopped at '.$stage.'. See private storage/app/hms-presentation-demo-error.txt; review transaction status before retry.'.PHP_EOL);exit(1);
} finally {
    if($lock)DB::select('SELECT RELEASE_LOCK(?)',['hms_presentation_demo_v1']);
}
