<?php
namespace Tests\Feature;

use App\User;
use Carbon\CarbonImmutable as Clock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Modules\Hms\Entities\{HmsPhotographySetting as Setting, HmsPhotographyBooking as Booking};
use Modules\Hms\Services\{PhotographySettings, PhotographyBooking};
use Modules\Hms\Http\Controllers\PhotographyController;
use Tests\TestCase;

class PhotographyBookingsTest extends TestCase
{
    use \Tests\Support\PhotographyPermitCases;
    use \Tests\Support\PhotographyCompletionCases;
    use \Tests\Support\HmsAcceptanceCases;
    private $actor; private $settings; private $service; private $category; private $layout; private $mysqlDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        $connection=['driver'=>'sqlite','database'=>':memory:','prefix'=>''];
        if(getenv('HMS_PHOTO_MYSQL')==='1'){
            $this->mysqlDatabase='hms_photo_test_'.bin2hex(random_bytes(8));
            DB::connection('mysql')->statement('CREATE DATABASE `'.$this->mysqlDatabase.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $connection=array_replace(config('database.connections.mysql'),['database'=>$this->mysqlDatabase,'prefix'=>'']);
        }
        config(['database.default'=>'photo_test','database.connections.photo_test'=>$connection]);DB::purge('photo_test');
        Schema::create('system',function(Blueprint $t){$t->id();$t->string('key');$t->text('value')->nullable();});
        Clock::setTestNow(Clock::parse('2026-12-20 08:00','Asia/Karachi'));
        \Carbon\Carbon::setTestNow(Clock::now('Asia/Karachi'));
        Schema::create('business',function(Blueprint $t){$t->id();$t->string('time_zone');$t->integer('currency_id');});
        DB::table('business')->insert([['id'=>1,'time_zone'=>'Asia/Karachi','currency_id'=>1],['id'=>2,'time_zone'=>'UTC','currency_id'=>1]]);
        Schema::create('currencies',function(Blueprint $t){$t->id();$t->string('code');});DB::table('currencies')->insert(['id'=>1,'code'=>'NGN']);
        Schema::create('business_locations',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->boolean('is_active');});
        DB::table('business_locations')->insert([['id'=>1,'business_id'=>1,'name'=>'Main','is_active'=>1],['id'=>2,'business_id'=>1,'name'=>'Annex','is_active'=>1],['id'=>3,'business_id'=>2,'name'=>'Other','is_active'=>1]]);
        Schema::create('users',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('username');$t->string('first_name');$t->boolean('selected_contacts')->default(false);$t->softDeletes();$t->timestamps();});
        foreach(['roles','permissions'] as $table)Schema::create($table,function(Blueprint $t){$t->id();$t->string('name');$t->string('guard_name');$t->timestamps();});
        Schema::create('model_has_roles',function(Blueprint $t){$t->integer('role_id');$t->integer('model_id');$t->string('model_type');});
        Schema::create('model_has_permissions',function(Blueprint $t){$t->integer('permission_id');$t->integer('model_id');$t->string('model_type');});
        Schema::create('role_has_permissions',function(Blueprint $t){$t->integer('role_id');$t->integer('permission_id');});
        Schema::create('contacts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->string('contact_id');$t->string('type');$t->integer('created_by');$t->softDeletes();});
        DB::table('contacts')->insert([['id'=>1,'business_id'=>1,'name'=>'Test Guest','contact_id'=>'C1','type'=>'customer','created_by'=>10],['id'=>2,'business_id'=>1,'name'=>'Other Guest','contact_id'=>'C2','type'=>'customer','created_by'=>11],['id'=>3,'business_id'=>2,'name'=>'Foreign Guest','contact_id'=>'C3','type'=>'customer','created_by'=>11]]);
        Schema::create('user_contact_access',function(Blueprint $t){$t->integer('contact_id');$t->integer('user_id');});
        Schema::create('tax_rates',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->decimal('amount',7,4);$t->softDeletes();});
        DB::table('tax_rates')->insert(['id'=>1,'business_id'=>1,'name'=>'Test VAT','amount'=>'10']);
        Schema::create('transactions',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('contact_id');$t->string('ref_no')->default('');$t->string('type');$t->string('status');$t->dateTime('check_in')->nullable();$t->dateTime('check_out')->nullable();$t->dateTime('hms_booking_arrival_date_time')->nullable();$t->dateTime('hms_booking_departure_date_time')->nullable();});
        DB::table('transactions')->insert(['id'=>1,'business_id'=>1,'contact_id'=>1,'ref_no'=>'STAY-1','type'=>'hms_booking','status'=>'confirmed','check_in'=>'2026-12-19 10:00:00','hms_booking_arrival_date_time'=>'2026-12-19 10:00:00','hms_booking_departure_date_time'=>'2026-12-24 10:00:00']);
        Schema::create('hms_buildings',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->string('location');});
        Schema::create('hms_floors',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('hms_building_id');$t->string('name');});
        DB::table('hms_buildings')->insert(['id'=>1,'business_id'=>1,'name'=>'North Wing','location'=>'Description, not an accounting location']);
        DB::table('hms_floors')->insert(['id'=>1,'business_id'=>1,'hms_building_id'=>1,'name'=>'Ground']);
        (require base_path('Modules/Hms/Database/Migrations/2026_12_20_000001_create_hms_photography_bookings.php'))->up();
        (require base_path('Modules/Hms/Database/Migrations/2026_12_23_000001_create_hms_photography_permits.php'))->up();
        (require base_path('Modules/Hms/Database/Migrations/2026_12_23_000002_create_hms_photography_sessions.php'))->up();
        \Tests\Support\PoolFinancialFixture::install();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        foreach(['hms.photography_view','hms.photography_book','hms.photography_settings','access_all_locations','location.1','customer.view','customer.view_own'] as $p)\Spatie\Permission\Models\Permission::create(['name'=>$p,'guard_name'=>'web']);
        $this->actor=new User();$this->actor->forceFill(['id'=>10,'business_id'=>1,'username'=>'phototester','first_name'=>'Photography tester'])->save();$this->actor=$this->actor->fresh();
        $this->actor->givePermissionTo(['hms.photography_view','hms.photography_book','hms.photography_settings','access_all_locations','customer.view']);
        $module=\Mockery::mock(\App\Utils\ModuleUtil::class);$module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);$module->shouldReceive('isModuleEnabled')->with('account',\Mockery::any())->andReturn(true);app()->instance(\App\Utils\ModuleUtil::class,$module);
        $this->actingAs($this->actor);$this->withSession(['user'=>['business_id'=>1,'id'=>10]]);request()->setLaravelSession(app('session.store'));request()->setUserResolver(fn()=>$this->actor);
        app('view')->share('errors',new \Illuminate\Support\ViewErrorBag());
        $this->settings=app(PhotographySettings::class);$this->service=app(PhotographyBooking::class);
        $this->category=$this->settings->save($this->actor,1,'category',['version'=>0,'name'=>'Mobile Phone','code'=>'mobile','active'=>1,'sort_order'=>0,'reason'=>'Fixture setup']);
    }
    protected function tearDown(): void
    {
        Clock::setTestNow();\Carbon\Carbon::setTestNow();
        if($this->layout)unlink($this->layout);
        if($this->mysqlDatabase && preg_match('/^hms_photo_test_[a-f0-9]{16}$/D',$this->mysqlDatabase)){
            DB::disconnect('photo_test');DB::connection('mysql')->statement('DROP DATABASE `'.$this->mysqlDatabase.'`');
        }
        parent::tearDown();
    }
    private function venue(array $replace=[]){return $this->settings->save($this->actor,1,'venue',array_replace(['version'=>0,'name'=>'Garden','active'=>1,'sort_order'=>0,'reason'=>'Fixture setup','location_id'=>1,'building_id'=>1,'floor_id'=>1,'state'=>'allowed','approval_required'=>0,'capacity'=>10,'exclusive'=>0,'opens'=>'09:00','closes'=>'20:00','weekdays'=>[1,2,3,4,5,6,7],'category_ids'=>[$this->category->id],'equipment'=>['Camera','Tripod'],'blocked_dates'=>[],'buffer_minutes'=>15,'rules'=>'Stay within the reserved garden area.'],$replace));}
    private function rate($venue,array $replace=[]){return $this->settings->save($this->actor,1,'rate',array_replace(['version'=>0,'name'=>'Standard mobile rate','active'=>1,'sort_order'=>0,'reason'=>'Fixture setup','venue_id'=>$venue->id,'category_id'=>$this->category->id,'effective_from'=>'2026-12-20','effective_to'=>'2027-12-20','min_minutes'=>1,'max_minutes'=>180,'priority'=>0,'visitor_type'=>'external','mode'=>'fixed','price'=>'100','extra_person_price'=>'10','included_people'=>2,'included_equipment'=>1,'equipment_price'=>'20','deposit'=>'50','service_percent'=>'5','tax_id'=>1,'weekdays'=>[1,2,3,4,5,6,7],'special_dates'=>[],'grace_minutes'=>5,'overtime_hour_price'=>'100'],$replace));}
    private function exemption($venue,array $replace=[]){return $this->settings->save($this->actor,1,'exemption',array_replace(['version'=>0,'name'=>'Guest inclusion','active'=>1,'sort_order'=>0,'reason'=>'Fixture setup','venue_id'=>$venue->id,'category_id'=>$this->category->id,'effective_from'=>'2026-12-20','effective_to'=>'2027-12-20','min_minutes'=>1,'max_minutes'=>180,'priority'=>0,'waiver_percent'=>'100','approval_required'=>0,'eligibility'=>'Active checked-in guest inclusion'],$replace));}
    private function input($venue,array $replace=[]){return array_replace(['category_id'=>$this->category->id,'venue_ids'=>[$venue->id],'contact_id'=>1,'stay_id'=>null,'visitor_type'=>'external','starts_at'=>'2026-12-21T10:00','ends_at'=>'2026-12-21T11:00','people'=>2,'crew'=>1,'equipment'=>[['name'=>'Tripod','quantity'=>2]]],$replace);}
    private function reserve(array $input){$q=$this->service->quote($this->actor,1,$input);$payload=$input+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'activity'=>'Family photographs','notes'=>null,'policy_ack'=>1];return [$this->service->reserve($this->actor,1,$payload),$payload];}
    private function denied(callable $fn,int $status=422){try{$fn();$this->fail('Expected denial');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame($status,$e->getStatusCode());}}
    private function missing(callable $fn){try{$fn();$this->fail('Expected inaccessible record');}catch(\Illuminate\Database\Eloquent\ModelNotFoundException $e){$this->assertNotEmpty($e->getModel());}}

    public function test_mobile_price_extras_tax_snapshot_retry_and_no_financial_posts()
    {
        $v=$this->venue();$this->rate($v);[$b,$payload]=$this->reserve($this->input($v));
        $this->assertSame('150.1500',$b->snapshot['total']);$this->assertSame('130.0000',$this->sumBaseAndExtras($b));
        $this->assertSame('50.0000',$b->snapshot['deposit']);$this->assertSame('pending',$b->payment_status);$this->assertSame('reserved',$b->status);
        $this->assertSame('2026-12-21 05:00:00',$b->starts_at);$this->assertSame($b->id,$this->service->reserve($this->actor,1,$payload)->id);
        $this->denied(fn()=>$this->service->reserve($this->actor,1,array_replace($payload,['people'=>3])),409);
        $this->assertSame(1,Booking::count());$this->assertSame(1,DB::table('transactions')->count());
        $this->assertSame(1,DB::table('hms_photography_audits')->where('action','reserved')->count());
    }
    private function sumBaseAndExtras($b){return number_format((float)$b->snapshot['lines'][0]['base']+(float)$b->snapshot['lines'][0]['extras'],4,'.','');}
    public function test_missing_rate_never_implies_free_even_for_active_guest_with_exemption()
    {
        $v=$this->venue();$this->exemption($v);
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v)));
        $i=$this->input($v,['visitor_type'=>'in_house','stay_id'=>1]);$this->denied(fn()=>$this->service->quote($this->actor,1,$i));
        $this->rate($v,['visitor_type'=>'in_house']);[$b]=$this->reserve($i);$this->assertSame('0.0000',$b->snapshot['total']);
        $this->assertSame('configured_guest_exemption',$b->snapshot['payment_requirement']);$this->assertSame('pending',$b->payment_status);
        $this->denied(fn()=>$this->rate($v,['price'=>0]));
    }
    public function test_active_guest_is_charged_without_rule_and_partial_waiver_requires_approval()
    {
        $v=$this->venue();$this->rate($v,['visitor_type'=>'in_house']);$i=$this->input($v,['visitor_type'=>'in_house','stay_id'=>1]);
        $this->assertSame('150.1500',$this->service->quote($this->actor,1,$i)['snapshot']['total']);
        $this->exemption($v,['waiver_percent'=>'50','approval_required'=>1]);[$b]=$this->reserve($i);
        $this->assertSame('75.0750',$b->snapshot['total']);$this->assertSame('pending_approval',$b->status);
        $this->assertSame('65.0000',$b->snapshot['lines'][0]['waiver']);
        DB::table('transactions')->where('id',1)->update(['check_out'=>'2026-12-20 09:00:00']);$this->denied(fn()=>$this->service->quote($this->actor,1,$i));
    }
    public function test_stay_identity_dates_and_external_guests_cannot_claim_guest_waivers()
    {
        $v=$this->venue();$this->rate($v);$this->rate($v,['visitor_type'=>'in_house']);$this->exemption($v);
        $this->assertSame('150.1500',$this->service->quote($this->actor,1,$this->input($v))['snapshot']['total']);
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['visitor_type'=>'in_house'])));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['visitor_type'=>'in_house','stay_id'=>1,'contact_id'=>2])));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['visitor_type'=>'in_house','stay_id'=>1,'starts_at'=>'2026-12-25T10:00','ends_at'=>'2026-12-25T11:00'])));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['stay_id'=>1])));
    }
    public function test_restricted_prohibited_equipment_and_blocked_venues()
    {
        $v=$this->venue(['state'=>'restricted']);$this->rate($v);[$b]=$this->reserve($this->input($v));$this->assertSame('pending_approval',$b->status);
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['equipment'=>[['name'=>'Drone','quantity'=>1]]])));
        $v2=$this->venue(['state'=>'prohibited']);$this->rate($v2);$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v2)));
        $v3=$this->venue(['blocked_dates'=>['2026-12-21']]);$this->rate($v3);$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v3)));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-21T19:00','ends_at'=>'2026-12-21T20:00'])));
    }
    public function test_capacity_counts_pending_approvals_crew_and_buffer_and_rechecks_quotes()
    {
        $v=$this->venue(['capacity'=>6,'approval_required'=>1]);$this->rate($v);$i=$this->input($v,['people'=>4,'crew'=>1]);
        $quote=$this->service->quote($this->actor,1,$i);[$b,$payload]=$this->reserve($i);
        $this->denied(fn()=>$this->service->reserve($this->actor,1,array_replace($payload,['creation_key'=>(string)Str::uuid(),'quote_token'=>$quote['token']])));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-21T11:00','ends_at'=>'2026-12-21T12:00'])));
        $q=$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-21T11:15','ends_at'=>'2026-12-21T12:15']));$this->assertSame(6,$q['availability'][$v->id]['remaining']);
        $this->assertSame($b->id,$this->service->reserve($this->actor,1,$payload)->id);
    }
    public function test_multi_venue_is_atomic_and_exclusive_conflicts_block_other_parties()
    {
        $v=$this->venue();$v2=$this->venue(['name'=>'Terrace','exclusive'=>1]);$this->rate($v);$this->rate($v2);
        $this->reserve($this->input($v2));$this->denied(fn()=>$this->reserve($this->input($v,['venue_ids'=>[$v2->id,$v->id]])));
        $this->assertSame(1,Booking::count());$this->assertSame(0,DB::table('hms_photography_booking_venues')->where('venue_id',$v->id)->count());
        [$b]=$this->reserve($this->input($v,['starts_at'=>'2026-12-21T12:00','ends_at'=>'2026-12-21T13:00','venue_ids'=>[$v2->id,$v->id]]));
        $this->assertCount(2,$b->snapshot['lines']);$this->assertSame('300.3000',$b->snapshot['total']);
        $this->assertSame(3,DB::table('hms_photography_booking_venues')->count());
    }
    public function test_peak_capacity_does_not_add_non_simultaneous_bookings()
    {
        $v=$this->venue(['capacity'=>6,'buffer_minutes'=>0]);$this->rate($v);
        $this->reserve($this->input($v,['people'=>3,'crew'=>0,'starts_at'=>'2026-12-21T10:00','ends_at'=>'2026-12-21T11:00']));
        $this->reserve($this->input($v,['people'=>3,'crew'=>0,'starts_at'=>'2026-12-21T11:00','ends_at'=>'2026-12-21T12:00']));
        $q=$this->service->quote($this->actor,1,$this->input($v,['people'=>3,'crew'=>0,'starts_at'=>'2026-12-21T10:30','ends_at'=>'2026-12-21T11:30']));
        $this->assertSame(3,$q['availability'][$v->id]['reserved']);$this->assertSame(3,$q['availability'][$v->id]['remaining']);
    }
    public function test_hourly_person_package_weekend_and_special_date_rates()
    {
        foreach(['hourly'=>'200.0000','person'=>'300.0000','package'=>'100.0000'] as $mode=>$base){
            $v=$this->venue();$this->rate($v,['mode'=>$mode]);$q=$this->service->quote($this->actor,1,$this->input($v,['ends_at'=>'2026-12-21T11:01']));$this->assertSame($base,$q['snapshot']['lines'][0]['base']);
        }
        $v=$this->venue();$this->rate($v);$this->rate($v,['name'=>'Special day','special_dates'=>['2026-12-21'],'priority'=>10,'price'=>'200']);
        $this->assertSame('200.0000',$this->service->quote($this->actor,1,$this->input($v))['snapshot']['lines'][0]['base']);
        $this->rate($v,['name'=>'Weekend','weekdays'=>[6,7],'priority'=>20,'price'=>'300']);
        $this->assertSame('300.0000',$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-26T10:00','ends_at'=>'2026-12-26T11:00']))['snapshot']['lines'][0]['base']);
        $this->rate($v,['priority'=>10,'price'=>'400']);$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v)));
    }
    public function test_stale_quote_revision_audit_and_immutable_saved_contract()
    {
        $v=$this->venue();$rate=$this->rate($v);$i=$this->input($v);$q=$this->service->quote($this->actor,1,$i);
        DB::table('tax_rates')->where('id',1)->update(['amount'=>20]);
        $this->denied(fn()=>$this->service->reserve($this->actor,1,$i+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'activity'=>'Shoot','policy_ack'=>1]),409);
        [$b]=$this->reserve($i);$this->settings->disable($this->actor,1,'rate',$rate->id,['version'=>1,'reason'=>'New season']);
        $this->assertSame('163.8000',$b->fresh()->snapshot['total']);$this->assertFalse($rate->fresh()->active);
        $this->denied(fn()=>$this->service->quote($this->actor,1,$i));
        $this->denied(fn()=>$this->venue(['id'=>$v->id,'version'=>1,'capacity'=>8]));
        $renamed=$this->venue(['id'=>$v->id,'version'=>1,'name'=>'Garden renamed']);$this->assertSame(2,$renamed->version);
        $this->denied(fn()=>$this->venue(['id'=>$v->id,'version'=>1,'name'=>'Stale']),409);
        $audit=json_decode(DB::table('hms_photography_audits')->where('action','venue_saved')->orderByDesc('id')->value('details'),true);
        $this->assertSame(2,$audit['after']['version']);$this->assertSame('Fixture setup',$audit['reason']);
    }
    public function test_business_location_and_native_customer_scopes()
    {
        $v=$this->venue();$v2=$this->venue(['location_id'=>2]);$this->rate($v);$this->rate($v2);
        $this->denied(fn()=>$this->reserve($this->input($v,['venue_ids'=>[$v->id,$v2->id]])));
        $this->actor->revokePermissionTo('access_all_locations');$this->actor->givePermissionTo('location.1');
        $this->assertSame(1,$this->service->settings($this->actor,1,'venue')->count());$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v2)),404);
        $this->denied(fn()=>$this->service->settings($this->actor,2,'venue'),403);
        $this->actor->revokePermissionTo('customer.view');$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v)),403);
        $this->actor->givePermissionTo('customer.view_own');$this->assertSame([1],$this->service->contacts($this->actor,1)->pluck('contacts.id')->all());
        $this->missing(fn()=>$this->service->quote($this->actor,1,$this->input($v,['contact_id'=>2])));
        $this->actor->selected_contacts=true;$this->actor->save();$this->assertSame(0,$this->service->contacts($this->actor,1)->count());
        DB::table('user_contact_access')->insert(['user_id'=>10,'contact_id'=>1]);$this->assertSame(1,$this->service->contacts($this->actor,1)->count());
    }
    public function test_invalid_fields_permissions_and_configuration_are_rejected()
    {
        $this->actor->revokePermissionTo('hms.photography_settings');$this->denied(fn()=>$this->settings->save($this->actor,1,'rate',[]),403);
        $this->actor->givePermissionTo('hms.photography_settings');$v=$this->venue();$this->rate($v);
        $this->actor->revokePermissionTo('hms.photography_book');$this->denied(fn()=>$this->service->quote($this->actor,1,[]),403);
        $this->actor->givePermissionTo('hms.photography_book');
        try{$this->service->quote($this->actor,1,$this->input($v,['people'=>0]));$this->fail('Invalid person count');}catch(\Illuminate\Validation\ValidationException $e){$this->assertArrayHasKey('people',$e->errors());}
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-19T10:00','ends_at'=>'2026-12-19T11:00'])));
        $this->denied(fn()=>$this->venue(['building_id'=>null,'floor_id'=>1]));
    }
    public function test_overnight_venue_uses_opening_day_and_utc_boundaries()
    {
        $v=$this->venue(['opens'=>'22:00','closes'=>'03:00','weekdays'=>[1],'buffer_minutes'=>0]);$this->rate($v,['weekdays'=>[1]]);
        [$b]=$this->reserve($this->input($v,['starts_at'=>'2026-12-22T00:30','ends_at'=>'2026-12-22T01:30']));
        $this->assertSame('2026-12-21',$b->snapshot['lines'][0]['operating_date']);$this->assertSame('2026-12-21 19:30:00',$b->starts_at);
        $this->assertSame('2026-12-22',$b->operating_date);
    }
    public function test_fractional_rounding_deposit_cap_and_client_price_tampering()
    {
        $v=$this->venue();DB::table('tax_rates')->where('id',1)->update(['amount'=>'7.5000']);
        $this->rate($v,['price'=>'100.0001','included_people'=>10,'equipment_price'=>0,'service_percent'=>'5.1250','deposit'=>'999']);
        $i=$this->input($v,['total'=>'0.0000','waiver_percent'=>100]);[$b]=$this->reserve($i);
        $this->assertSame('113.0095',$b->snapshot['total']);$this->assertSame('113.0095',$b->snapshot['deposit']);
        $this->assertSame('0.0000',$b->snapshot['lines'][0]['waiver']);
        DB::table('tax_rates')->where('id',1)->update(['amount'=>'-5']);$this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v)));
    }
    public function test_web_settings_permission_reason_and_blank_equipment_handling()
    {
        $c=new PhotographyController();$this->actor->revokePermissionTo('hms.photography_settings');
        $this->denied(fn()=>$c->save($this->request(),$this->settings,'venue'),403);
        $this->actor->givePermissionTo('hms.photography_settings');
        $v=$this->venue();$payload=['id'=>$v->id,'version'=>1,'name'=>'Garden updated','active'=>1,'sort_order'=>0,'reason'=>'Updated equipment policy','location_id'=>1]+$v->config;
        $payload['equipment']=null;$payload['blocked_dates']=null;
        $response=$c->save($this->request($payload),$this->settings,'venue');$this->assertSame(302,$response->getStatusCode());
        $this->assertSame([],$v->fresh()->config['equipment']);$this->assertSame([],$v->fresh()->config['blocked_dates']);
        unset($payload['reason']);try{$this->settings->save($this->actor,1,'venue',$payload);$this->fail('Missing reason');}catch(\Illuminate\Validation\ValidationException $e){$this->assertArrayHasKey('reason',$e->errors());}
    }
    public function test_multi_venue_detail_requires_access_to_every_venue()
    {
        $v=$this->venue();$v2=$this->venue(['name'=>'Terrace']);$this->rate($v);$this->rate($v2);
        [$b]=$this->reserve($this->input($v,['venue_ids'=>[$v->id,$v2->id]]));
        $this->assertSame(1,$this->service->bookings($this->actor,1)->count());
        // A location move cannot be done in settings after booking; simulate a later
        // location restriction without changing the saved customer/booking contract.
        Setting::whereKey($v2->id)->update(['location_id'=>2]);
        $this->actor->revokePermissionTo('access_all_locations');$this->actor->givePermissionTo('location.1');
        $this->assertSame(0,$this->service->bookings($this->actor,1)->count());
        $this->missing(fn()=>$this->service->bookings($this->actor,1)->findOrFail($b->id));
    }
    private function request(array $input=[]){$r=\Illuminate\Http\Request::create('/hms/photography','GET',$input);$r->setLaravelSession(app('session.store'));$r->setUserResolver(fn()=>$this->actor);app()->instance('request',$r);return $r;}
    public function test_actual_views_routes_headers_and_mobile_fixture_generation()
    {
        $v=$this->venue();$this->rate($v);$this->rate($v,['visitor_type'=>'in_house']);$this->exemption($v);[$b]=$this->reserve($this->input($v));
        $this->layout=tempnam(sys_get_temp_dir(),'photo-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $controller=new PhotographyController();
        foreach(['index','calendar','create','show','settings-category','settings-venue','settings-rate','settings-exemption'] as $page){
            $r=$this->request(['date'=>'2026-12-21','kind'=>str_replace('settings-','',$page)]);
            $route=clone app('router')->getRoutes()->getByName('hms.photography.'.($page==='calendar' ? 'calendar' : 'index'));$route->bind($r);$r->setRouteResolver(fn()=>$route);
            if(str_starts_with($page,'settings-'))$response=$controller->settings($r,$this->settings);
            elseif($page==='show')$response=$controller->show($r,$this->service,$b->id);
            elseif($page==='calendar')$response=$controller->index($r,$this->service);
            else $response=$controller->$page($r,$this->service);
            $html=$response->getContent();$this->assertStringContainsString('tw-rounded-full',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('hms::lang.',$html);
            if(getenv('HMS_BROWSER_FIXTURES')==='1'){
                $dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);
                $html=str_replace([asset('js/hms-photography.js'),asset('css/hms-photography.css')],['/js/hms-photography.js','/css/hms-photography.css'],$html);
                file_put_contents($dir.'/photo-'.$page.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-bg-gray-100">'.$html.'</body></html>');
            }
        }
        $this->assertSame(['POST'],app('router')->getRoutes()->getByName('hms.photography.store')->methods());
        $this->assertContains('auth',app('router')->getRoutes()->getByName('hms.photography.store')->gatherMiddleware());
        $this->assertStringContainsString("relativePath.startsWith('hms/photography/')",file_get_contents(public_path('serviceworker.js')));
    }
    public function test_mysql_two_process_last_capacity_contention()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('Use HMS_PHOTO_MYSQL=1 for actual InnoDB contention.');
        $v=$this->venue(['capacity'=>6]);$this->rate($v);$i=$this->input($v,['people'=>5,'crew'=>0]);$q=$this->service->quote($this->actor,1,$i);
        $processes=[];
        try{
            DB::beginTransaction();Setting::whereKey($this->category->id)->lockForUpdate()->firstOrFail();
            for($n=0;$n<2;$n++){
                $process=proc_open([PHP_BINARY,base_path('tests/Support/photography-reservation-worker.php'),$this->mysqlDatabase],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());
                fwrite($pipes[0],json_encode($i+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'activity'=>'Race test','policy_ack'=>1]));fclose($pipes[0]);
                stream_set_timeout($pipes[1],20);$this->assertSame("READY\n",fgets($pipes[1]));$processes[]=[$process,$pipes];
            }
            DB::commit();$outcomes=[];
            foreach($processes as [$process,$pipes]){$outcomes[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$this->assertSame(0,proc_close($process),$error);}
            $processes=[];sort($outcomes);$this->assertSame(['422','reserved'],$outcomes);$this->assertSame(1,Booking::count());$this->assertEquals(5,Booking::sum('people'));
        }finally{if(DB::transactionLevel())DB::rollBack();foreach($processes as [$process,$pipes]){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}}
    }
}
