<?php
namespace Tests\Feature;

use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Modules\Hms\Services\PoolService;
use Modules\Hms\Entities\{HmsPoolFacility as Facility, HmsPoolBooking as Booking};
use Modules\Hms\Http\Controllers\PoolController;
use Tests\TestCase;

class PoolReservationsTest extends TestCase
{
    use \Tests\Support\PoolReceptionCases;
    use \Tests\Support\PoolSafetyCases;
    private $actor; private $s; private $layout; private $mysqlDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        $connection=['driver'=>'sqlite','database'=>':memory:','prefix'=>''];
        if (getenv('HMS_POOL_MYSQL')==='1') {
            $this->mysqlDatabase='hms_pool_test_'.bin2hex(random_bytes(8));
            DB::connection('mysql')->statement('CREATE DATABASE `'.$this->mysqlDatabase.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $connection=array_replace(config('database.connections.mysql'),['database'=>$this->mysqlDatabase,'prefix'=>'']);
        }
        config(['database.default'=>'pool_test', 'database.connections.pool_test'=>$connection]); DB::purge('pool_test');
        Schema::create('business',function(Blueprint $t){$t->id();$t->string('time_zone');$t->integer('currency_id')->default(1);});
        Schema::create('currencies',function(Blueprint $t){$t->id();$t->string('code');$t->string('symbol');});
        DB::table('currencies')->insert(['id'=>1,'code'=>'NGN','symbol'=>'₦']);
        DB::table('business')->insert([['id'=>1,'time_zone'=>'Asia/Karachi'],['id'=>2,'time_zone'=>'UTC']]);
        Schema::create('business_locations',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->boolean('is_active');});
        DB::table('business_locations')->insert([['id'=>1,'business_id'=>1,'name'=>'Main','is_active'=>1],['id'=>2,'business_id'=>1,'name'=>'Annex','is_active'=>1],['id'=>3,'business_id'=>2,'name'=>'Other','is_active'=>1]]);
        Schema::create('users',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('username');$t->string('first_name');$t->string('last_name')->nullable();$t->boolean('selected_contacts')->default(false);$t->string('user_type')->default('user');$t->string('status')->default('active');$t->boolean('allow_login')->default(true);$t->softDeletes();$t->timestamps();});
        foreach(['roles','permissions'] as $table)Schema::create($table,function(Blueprint $t){$t->id();$t->string('name');$t->string('guard_name');$t->timestamps();});
        Schema::create('model_has_roles',function(Blueprint $t){$t->integer('role_id');$t->integer('model_id');$t->string('model_type');});Schema::create('model_has_permissions',function(Blueprint $t){$t->integer('permission_id');$t->integer('model_id');$t->string('model_type');});Schema::create('role_has_permissions',function(Blueprint $t){$t->integer('role_id');$t->integer('permission_id');});
        Schema::create('contacts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->string('contact_id');$t->string('type');$t->integer('created_by');$t->softDeletes();});
        DB::table('contacts')->insert([['id'=>1,'business_id'=>1,'name'=>'Test Guest','contact_id'=>'C1','type'=>'customer','created_by'=>10],['id'=>2,'business_id'=>1,'name'=>'Other Guest','contact_id'=>'C2','type'=>'customer','created_by'=>11],['id'=>3,'business_id'=>2,'name'=>'Foreign Guest','contact_id'=>'C3','type'=>'customer','created_by'=>11]]);
        Schema::create('user_contact_access',function(Blueprint $t){$t->integer('contact_id');$t->integer('user_id');});
        Schema::create('tax_rates',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->decimal('amount',7,4);$t->softDeletes();});
        DB::table('tax_rates')->insert(['id'=>1,'business_id'=>1,'name'=>'Test VAT','amount'=>10]);
        Schema::create('transactions',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('contact_id');$t->string('ref_no')->default('');$t->string('type');$t->string('status');$t->dateTime('check_in')->nullable();$t->dateTime('check_out')->nullable();});
        DB::table('transactions')->insert(['id'=>1,'business_id'=>1,'contact_id'=>1,'ref_no'=>'STAY-1','type'=>'hms_booking','status'=>'confirmed','check_in'=>now(),'check_out'=>null]);
        (require base_path('Modules/Hms/Database/Migrations/2026_12_19_000001_create_hms_pool_reservations.php'))->up();
        (require base_path('Modules/Hms/Database/Migrations/2026_12_19_000002_create_hms_pool_reception.php'))->up();
        (require base_path('Modules/Hms/Database/Migrations/2026_12_19_000003_create_hms_pool_operations.php'))->up();
        Schema::create('notifications',function(Blueprint $t){$t->uuid('id')->primary();$t->string('type');$t->string('notifiable_type');$t->integer('notifiable_id');$t->text('data');$t->timestamp('read_at')->nullable();$t->timestamps();});
        \Tests\Support\PoolFinancialFixture::install();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        foreach(['hms.pool_view','hms.pool_book','hms.pool_settings','hms.pool_closures','access_all_locations','location.1','customer.view','customer.view_own'] as $p)\Spatie\Permission\Models\Permission::create(['name'=>$p,'guard_name'=>'web']);
        $this->actor=new User();$this->actor->forceFill(['id'=>10,'business_id'=>1,'username'=>'pooltester','first_name'=>'Pool tester'])->save();
        $this->actor=$this->actor->fresh();
        $this->actor->givePermissionTo(['hms.pool_view','hms.pool_book','hms.pool_settings','hms.pool_closures','access_all_locations','customer.view']);
        $module=\Mockery::mock(\App\Utils\ModuleUtil::class);$module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);$module->shouldReceive('isModuleEnabled')->with('account',\Mockery::any())->andReturn(true);app()->instance(\App\Utils\ModuleUtil::class,$module);
        $this->actingAs($this->actor);$this->withSession(['user'=>['business_id'=>1,'id'=>10]]);request()->setLaravelSession(app('session.store'));request()->setUserResolver(fn()=>$this->actor);
        $this->s=app(PoolService::class);
        app('view')->share('errors', new \Illuminate\Support\ViewErrorBag());
    }
    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();\Carbon\CarbonImmutable::setTestNow();
        if($this->layout)unlink($this->layout);
        if($this->mysqlDatabase && preg_match('/^hms_pool_test_[a-f0-9]{16}$/D',$this->mysqlDatabase)) {
            DB::disconnect('pool_test');DB::connection('mysql')->statement('DROP DATABASE `'.$this->mysqlDatabase.'`');
        }
        parent::tearDown();
    }
    private function facility(array $input=[]){return $this->s->saveFacility($this->actor,1,array_replace(['version'=>0,'name'=>'Test Pool','location_id'=>1,'capacity'=>10,'slot_capacity'=>10,'slot_minutes'=>60,'buffer_minutes'=>15,'opens'=>'09:00','closes'=>'18:00','weekdays'=>[1,2,3,4,5,6,7],'visitor_types'=>['external','in_house'],'active'=>1,'reason'=>'Fixture setup'],$input));}
    private function rate($f,array $input=[]){return $this->s->addRate($this->actor,1,$f->id,array_replace(['name'=>'Test rate','visitor_type'=>'external','mode'=>'per_person','adult_price'=>'100','child_price'=>'50','group_price'=>'0','min_people'=>1,'max_people'=>10,'effective_from'=>now()->subDay()->format('Y-m-d'),'effective_to'=>now()->addYear()->format('Y-m-d'),'tax_id'=>1,'service_percent'=>'5','complimentary'=>0],$input));}
    private function input($f,$r,array $input=[]){$date=now()->addDay()->format('Y-m-d');return array_replace(['facility_id'=>$f->id,'rate_id'=>$r->id,'operating_date'=>$date,'slot'=>$this->s->slots($f,$date)[0]['key'],'contact_id'=>1,'stay_id'=>null,'visitor_type'=>'external','adults'=>2,'children'=>1],$input);}
    private function reserve($input,array $extra=[]){$q=$this->s->quote($this->actor,1,$input);$payload=$input+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'source'=>'Test reception','policy_ack'=>1];return [$this->s->reserve($this->actor,1,array_replace($payload,$extra)),$payload];}
    private function denied(callable $fn,int $status){try{$fn();$this->fail('Expected denial');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame($status,$e->getStatusCode());}}
    public function test_server_price_tax_service_snapshot_and_idempotent_reservation()
    {
        $f=$this->facility();$r=$this->rate($f);$i=$this->input($f,$r);[$b,$payload]=$this->reserve($i,['total'=>'1']);
        $this->assertSame('288.7500',$b->snapshot['total']);$this->assertSame('250.0000',$b->snapshot['base']);$this->assertSame('pending',$b->payment_status);$this->assertSame('reserved',$b->status);
        $this->assertSame($b->id,$this->s->reserve($this->actor,1,$payload)->id);$this->assertSame(1,Booking::count());
        $this->denied(fn()=>$this->s->reserve($this->actor,1,array_replace($payload,['adults'=>3])),409);
        $this->assertSame(1,DB::table('transactions')->count());
        $this->assertSame(1,DB::table('hms_pool_audits')->where('action','reserved')->count());
    }
    public function test_capacity_is_rechecked_after_another_reservation_consumes_last_places()
    {
        $f=$this->facility();$r=$this->rate($f);$i=$this->input($f,$r,['adults'=>6,'children'=>0]);$q=$this->s->quote($this->actor,1,$i);
        $this->reserve($i);$this->denied(fn()=>$this->s->reserve($this->actor,1,$i+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'source'=>'Reception','policy_ack'=>1]),422);
        $this->assertSame(1,Booking::count());$slot=$this->s->slots($f,$i['operating_date'])[1];
        $this->assertSame(10,$this->s->availability($f,$slot)['remaining']);
    }
    public function test_fractional_percentages_and_maximum_party_prices_round_exactly()
    {
        $f=$this->facility(['capacity'=>10000,'slot_capacity'=>10000]);DB::table('tax_rates')->where('id',1)->update(['amount'=>'7.5000']);
        $r=$this->rate($f,['adult_price'=>'100.0001','service_percent'=>'5.1250']);
        $q=$this->s->quote($this->actor,1,$this->input($f,$r,['adults'=>1,'children'=>0]));$this->assertSame('113.0095',$q['snapshot']['total']);
        DB::table('tax_rates')->where('id',1)->update(['amount'=>'100']);$r=$this->rate($f,['adult_price'=>'100000000','service_percent'=>'100','max_people'=>10000]);
        $q=$this->s->quote($this->actor,1,$this->input($f,$r,['adults'=>10000,'children'=>0]));$this->assertSame('4000000000000.0000',$q['snapshot']['total']);
    }
    public function test_peak_overlap_does_not_sum_disjoint_reservations_and_buffers_are_half_open()
    {
        $f=$this->facility();$r=$this->rate($f);[$b]=$this->reserve($this->input($f,$r,['adults'=>4,'children'=>0]));
        $copy=$b->replicate();$copy->creation_key=(string)Str::uuid();$copy->starts_at=$b->buffered_end;$copy->ends_at=\Carbon\Carbon::parse($b->buffered_end)->addMinutes(30)->format('Y-m-d H:i:s');$copy->buffered_end=$copy->ends_at;$copy->save();
        $a=$this->s->availability($f,['start'=>$b->starts_at,'buffered_end'=>$copy->buffered_end]);$this->assertSame(4,$a['reserved']);$this->assertSame(6,$a['remaining']);
        $a=$this->s->availability($f,['start'=>\Carbon\Carbon::parse($b->ends_at)->addMinute()->format('Y-m-d H:i:s'),'buffered_end'=>$b->buffered_end]);$this->assertSame(4,$a['reserved']);
    }
    public function test_stale_quote_cannot_save_and_saved_prices_survive_native_tax_changes()
    {
        $f=$this->facility();$r=$this->rate($f);$i=$this->input($f,$r);$q=$this->s->quote($this->actor,1,$i);
        DB::table('tax_rates')->where('id',1)->update(['amount'=>20]);
        $this->denied(fn()=>$this->s->reserve($this->actor,1,$i+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'source'=>'Test','policy_ack'=>1]),409);
        [$b]=$this->reserve($i);DB::table('tax_rates')->where('id',1)->update(['amount'=>30]);$this->assertSame('315.0000',$b->fresh()->snapshot['total']);
    }
    public function test_in_house_requires_matching_active_stay_and_never_creates_a_guest()
    {
        $f=$this->facility();$r=$this->rate($f,['visitor_type'=>'in_house']);$i=$this->input($f,$r,['visitor_type'=>'in_house']);
        $this->denied(fn()=>$this->s->quote($this->actor,1,$i),422);
        $this->denied(fn()=>$this->s->quote($this->actor,1,array_replace($i,['stay_id'=>1,'contact_id'=>2])),422);
        [$b]=$this->reserve(array_replace($i,['stay_id'=>1]));$this->assertEquals(1,$b->stay_id);
        DB::table('transactions')->where('id',1)->update(['check_out'=>now()]);$this->denied(fn()=>$this->s->quote($this->actor,1,array_replace($i,['stay_id'=>1])),422);
        $this->assertSame(3,DB::table('contacts')->count());
    }
    public function test_location_business_and_native_customer_permissions_are_enforced()
    {
        $f=$this->facility();$r=$this->rate($f);$this->actor->revokePermissionTo('access_all_locations');$this->actor->givePermissionTo('location.1');
        $this->assertSame(1,$this->s->facilities($this->actor,1)->count());
        $this->expectModelDenied(fn()=>$this->facility(['location_id'=>2]));
        $this->denied(fn()=>$this->s->facilities($this->actor,2),403);
        $this->actor->revokePermissionTo('customer.view');$this->denied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r)),403);
        $this->actor->givePermissionTo('customer.view_own');$this->assertSame([1],$this->s->contacts($this->actor,1)->pluck('contacts.id')->all());
        $this->expectModelDenied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r,['contact_id'=>2])));
        $this->actor->selected_contacts=1;$this->actor->save();$this->assertSame(0,$this->s->contacts($this->actor,1)->count());
        DB::table('user_contact_access')->insert(['user_id'=>10,'contact_id'=>1]);$this->assertSame(1,$this->s->contacts($this->actor,1)->count());
    }
    private function expectModelDenied(callable $fn){try{$fn();$this->fail('Expected inaccessible record');}catch(\Illuminate\Database\Eloquent\ModelNotFoundException $e){$this->assertNotEmpty($e->getModel());}}
    public function test_flat_group_and_complimentary_rules_are_explicit()
    {
        $f=$this->facility();$r=$this->rate($f,['mode'=>'group','group_price'=>'500','min_people'=>4,'max_people'=>8,'tax_id'=>null,'service_percent'=>0]);
        $this->denied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r)),422);
        $q=$this->s->quote($this->actor,1,$this->input($f,$r,['adults'=>4,'children'=>0]));$this->assertSame('500.0000',$q['snapshot']['total']);
        $this->denied(fn()=>$this->rate($f,['adult_price'=>0]),422);
        $free=$this->rate($f,['adult_price'=>0,'child_price'=>0,'complimentary'=>1,'complimentary_reason'=>'Approved test inclusion']);
        [$b]=$this->reserve($this->input($f,$free));$this->assertSame('0.0000',$b->snapshot['total']);$this->assertSame('pending',$b->payment_status);
    }
    public function test_overnight_operating_date_timezone_and_weekday_slots()
    {
        $f=$this->facility(['opens'=>'22:00','closes'=>'02:00','slot_minutes'=>60,'buffer_minutes'=>0]);
        $slots=$this->s->slots($f,'2030-01-07');$this->assertCount(4,$slots);$this->assertSame('2030-01-07 17:00:00',$slots[0]['start']);$this->assertStringContainsString('08 Jan 01:00',$slots[3]['label']);
        $f->weekdays=[2];$this->assertSame([],$this->s->slots($f,'2030-01-07'));
        $this->denied(fn()=>$this->facility(['opens'=>'09:00','closes'=>'09:30','slot_minutes'=>60]),422);
    }
    public function test_closures_reject_bookings_and_cannot_silently_displace_existing_guests()
    {
        $f=$this->facility();$r=$this->rate($f);$i=$this->input($f,$r);
        $closure=['starts_at'=>$i['operating_date'].'T09:00','ends_at'=>$i['operating_date'].'T10:00','reason'=>'Test cleaning'];
        $this->s->close($this->actor,1,$f->id,$closure);$this->denied(fn()=>$this->s->quote($this->actor,1,$i),422);
        $i['slot']=$this->s->slots($f,$i['operating_date'])[1]['key'];$this->reserve($i);
        $closure['ends_at']=$i['operating_date'].'T11:00';$this->denied(fn()=>$this->s->close($this->actor,1,$f->id,$closure),422);$this->assertSame(1,DB::table('hms_pool_closures')->count());
    }
    public function test_future_bookings_protect_schedule_and_rate_disable_keeps_snapshots()
    {
        $f=$this->facility();$r=$this->rate($f);[$b]=$this->reserve($this->input($f,$r));
        $this->denied(fn()=>$this->facility(['id'=>$f->id,'version'=>1,'capacity'=>9,'slot_capacity'=>9]),422);
        $renamed=$this->facility(['id'=>$f->id,'version'=>1,'name'=>'Renamed']);$this->assertSame(2,$renamed->version);
        $this->denied(fn()=>$this->facility(['id'=>$f->id,'version'=>1,'name'=>'Stale']),409);
        $this->s->disableRate($this->actor,1,$f->id,['rate_id'=>$r->id,'version'=>1,'reason'=>'Replace package']);
        $this->expectModelDenied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r)));
        $this->assertSame('Test Pool',$b->fresh()->snapshot['facility']['name']);
        Booking::whereKey($b->id)->update(['status'=>'cancelled']);
        $this->denied(fn()=>$this->facility(['id'=>$f->id,'version'=>2,'name'=>'Renamed','location_id'=>2]),422);
    }
    public function test_audit_failure_rolls_back_capacity_reservation()
    {
        $f=$this->facility();$r=$this->rate($f);Schema::drop('hms_pool_audits');
        try{$this->reserve($this->input($f,$r));$this->fail('Expected audit failure');}catch(\Illuminate\Database\QueryException $e){$this->assertSame(0,Booking::count());}
    }
    public function test_mysql_two_processes_compete_for_last_capacity_without_overbooking()
    {
        if (!$this->mysqlDatabase) $this->markTestSkipped('Run with HMS_POOL_MYSQL=1 for isolated MySQL contention.');
        $this->actor->revokePermissionTo('access_all_locations');$this->actor->givePermissionTo('location.1');
        $f=$this->facility();$r=$this->rate($f);$i=$this->input($f,$r,['adults'=>6,'children'=>0]);$q=$this->s->quote($this->actor,1,$i);
        // Parent holds the exact production facility lock so both child requests queue together.
        DB::beginTransaction();Facility::where('id',$f->id)->lockForUpdate()->firstOrFail();
        $processes=[];
        try {
            foreach([1,2] as $n){
                $pipes=[];$process=proc_open([PHP_BINARY,base_path('tests/Support/pool-reservation-worker.php'),$this->mysqlDatabase],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());
                $this->assertIsResource($process);
                fwrite($pipes[0],json_encode($i+['creation_key'=>(string)Str::uuid(),'quote_token'=>$q['token'],'source'=>'Race test','policy_ack'=>1]));fclose($pipes[0]);
                stream_set_timeout($pipes[1],20);$this->assertSame("READY\n",fgets($pipes[1]));$processes[]=[$process,$pipes];
            }
            DB::commit();$outcomes=[];
            foreach($processes as [$process,$pipes]){$outcomes[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$this->assertSame(0,proc_close($process),$error);}
            $processes=[];sort($outcomes);$this->assertSame(['422','reserved'],$outcomes);$this->assertSame(1,Booking::count());$this->assertEquals(6,Booking::sum('people'));
        } finally {
            if(DB::transactionLevel())DB::rollBack();foreach($processes as [$process,$pipes]){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
        }
    }
    public function test_routes_controller_views_and_online_only_headers()
    {
        $f=$this->facility();$r=$this->rate($f);[$b]=$this->reserve($this->input($f,$r));
        $this->layout=tempnam(sys_get_temp_dir(),'pool-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $c=new PoolController();
        foreach(['index','settings','create','show'] as $method){
            $request=\Illuminate\Http\Request::create('/hms/pool','GET',['facility_id'=>$f->id,'date'=>$b->operating_date]);$request->setLaravelSession(app('session.store'));$request->setUserResolver(fn()=>$this->actor);app()->instance('request',$request);
            $response=$method==='show'?$c->show($request,$this->s,$b->id):$c->$method($request,$this->s);
            $html=$response->getContent();$this->assertStringContainsString('tw-rounded-full',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('hms::lang.pool_',$html);
            if(getenv('HMS_BROWSER_FIXTURES')==='1'){$dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);$html=str_replace([asset('js/hms-pool.js'),asset('css/hms-pool.css')],['/js/hms-pool.js','/css/hms-pool.css'],$html);file_put_contents($dir.'/pool-'.$method.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-bg-gray-100">'.$html.'</body></html>');}
        }
        $this->assertSame(['POST'],app('router')->getRoutes()->getByName('hms.pool.store')->methods());
        $this->assertContains('auth',app('router')->getRoutes()->getByName('hms.pool.store')->gatherMiddleware());
        $worker=file_get_contents(public_path('serviceworker.js'));$this->assertStringContainsString("relativePath.startsWith('hms/pool/')",$worker);
    }
}
