<?php
namespace Tests\Feature;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;
use Modules\Hms\Services\{HousekeepingReports,HousekeepingOptions,HousekeepingAlerts,HousekeepingTaskService};
use Modules\Hms\Entities\{HmsHousekeepingTask,HmsLostItem};
use Tests\TestCase;
class HousekeepingOperationsTest extends TestCase
{
    private $manager; private $worker;
    protected function setUp(): void
    {
        parent::setUp();config(['database.default'=>'hms_operations_test','database.connections.hms_operations_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);DB::purge('hms_operations_test');
        Schema::create('business',fn(Blueprint $t)=>$t->id());DB::table('business')->insert([['id'=>1],['id'=>2]]);
        Schema::create('users',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('username');$t->string('first_name');$t->string('last_name')->nullable();$t->string('user_type')->default('user');$t->string('status')->default('active');$t->boolean('allow_login')->default(true);$t->softDeletes();$t->timestamps();});
        foreach(['roles','permissions'] as $table)Schema::create($table,function(Blueprint $t){$t->id();$t->string('name');$t->string('guard_name');$t->timestamps();});
        Schema::create('model_has_roles',function(Blueprint $t){$t->integer('role_id');$t->integer('model_id');$t->string('model_type');});Schema::create('model_has_permissions',function(Blueprint $t){$t->integer('permission_id');$t->integer('model_id');$t->string('model_type');});Schema::create('role_has_permissions',function(Blueprint $t){$t->integer('role_id');$t->integer('permission_id');});
        Schema::create('hms_buildings',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');});Schema::create('hms_floors',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('hms_building_id');$t->string('name');});
        Schema::create('hms_room_types',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('hms_floor_id')->nullable();$t->string('type');$t->softDeletes();});Schema::create('hms_rooms',function(Blueprint $t){$t->id();$t->integer('hms_room_type_id');$t->string('room_number');$t->softDeletes();});
        Schema::create('transactions',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('type');$t->string('status');$t->dateTime('check_in')->nullable();$t->dateTime('check_out')->nullable();});Schema::create('hms_booking_lines',function(Blueprint $t){$t->id();$t->integer('transaction_id');$t->integer('hms_room_id');});Schema::create('hms_room_unavailables',function(Blueprint $t){$t->id();$t->integer('hms_rooms_id');$t->date('date_from');$t->date('date_to');});
        foreach(['2026_12_15_000001_create_hms_housekeeping_foundation','2026_12_15_000002_create_hms_housekeeping_tasks','2026_12_15_000003_create_hms_inspections','2026_12_17_000001_create_hms_service_tickets','2026_12_17_000002_create_hms_stores_and_lost_items','2026_12_17_000003_create_hms_housekeeping_operations'] as $file)(require base_path('Modules/Hms/Database/Migrations/'.$file.'.php'))->up();
        Schema::create('notifications',function(Blueprint $t){$t->uuid('id')->primary();$t->string('type');$t->string('notifiable_type');$t->integer('notifiable_id');$t->text('data');$t->timestamp('read_at')->nullable();$t->timestamps();});
        DB::table('hms_buildings')->insert([['id'=>1,'business_id'=>1,'name'=>'Main'],['id'=>2,'business_id'=>2,'name'=>'Other']]);DB::table('hms_floors')->insert([['id'=>1,'business_id'=>1,'hms_building_id'=>1,'name'=>'Ground'],['id'=>2,'business_id'=>2,'hms_building_id'=>2,'name'=>'Other']]);DB::table('hms_room_types')->insert([['id'=>1,'business_id'=>1,'hms_floor_id'=>1,'type'=>'Standard'],['id'=>2,'business_id'=>2,'hms_floor_id'=>2,'type'=>'Other']]);DB::table('hms_rooms')->insert([['id'=>1,'hms_room_type_id'=>1,'room_number'=>'101'],['id'=>2,'hms_room_type_id'=>2,'room_number'=>'201']]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        foreach(['hms.housekeeping_tasks_own','hms.housekeeping_tasks_update_own','hms.housekeeping_reports','hms.housekeeping_qr','access_all_locations','hms.lost_found_view'] as $p)\Spatie\Permission\Models\Permission::create(['name'=>$p,'guard_name'=>'web']);
        foreach([[10,1],[11,1],[21,2]] as [$id,$business]){$u=new User();$u->forceFill(['id'=>$id,'business_id'=>$business,'username'=>'staff'.$id,'first_name'=>'Staff '.$id])->save();}
        $this->manager=User::findOrFail(11);$this->manager->assignRole(\Spatie\Permission\Models\Role::create(['name'=>'Admin#1','guard_name'=>'web']));$this->worker=User::findOrFail(10);$this->worker->givePermissionTo(['hms.housekeeping_tasks_own','hms.housekeeping_tasks_update_own','hms.housekeeping_reports','hms.housekeeping_qr','access_all_locations','hms.lost_found_view']);
        $module=\Mockery::mock(\App\Utils\ModuleUtil::class);$module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);app()->instance(\App\Utils\ModuleUtil::class,$module);
        $this->actingAs($this->manager);$this->withSession(['user'=>['business_id'=>1,'id'=>11]]);request()->setLaravelSession(app('session.store'));request()->setUserResolver(fn()=>$this->manager);
        DB::table('hms_housekeeping_checklists')->insert(['business_id'=>1,'template_key'=>(string)Str::uuid(),'revision'=>1,'name'=>'Standard','items'=>json_encode(['Bed','Bathroom']),'active'=>true,'created_by'=>11,'created_at'=>now(),'updated_at'=>now()]);
    }
    private function task(array $replace=[]){return app(HousekeepingTaskService::class)->create($this->manager,1,array_replace(['rooms'=>[1],'creation_key'=>(string)Str::uuid(),'type'=>'stayover','priority'=>'normal','due_at'=>now()->addHour()->format('Y-m-d\TH:i'),'assignee_id'=>10],$replace))->first();}
    private function rejected(callable $fn,$code){try{$fn();$this->fail('Expected rejection');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame($code,$e->getStatusCode());}}
    private function operationalInput(array $replace=[]){return array_replace(['version'=>0,'task_types'=>HousekeepingTaskService::TYPES,'priorities'=>HousekeepingTaskService::PRIORITIES,'default_due_minutes'=>30,'expected_minutes'=>20,'notifications_enabled'=>true,'qr_enabled'=>true,'reason'=>'Hotel configuration'], $replace);}
    private function scopedRequest(array $input=[]){$r=\Illuminate\Http\Request::create('/hms/housekeeping/reports','GET',$input);$r->setLaravelSession(app('session.store'));app()->instance('request',$r);return $r;}
    private function browserFixture($name,$html): void
    {
        if(getenv('HMS_BROWSER_FIXTURES')!=='1')return;
        $html=str_replace([asset('css/hms-housekeeping-operations.css'),asset('js/hms-housekeeping-reports.js')],['/css/hms-housekeeping-operations.css','/js/hms-housekeeping-reports.js'],$html);
        $directory=storage_path('app/housekeeping-browser');if(!is_dir($directory))mkdir($directory,0777,true);
        file_put_contents($directory.'/'.$name.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-font-sans tw-antialiased tw-text-gray-900 tw-bg-gray-100">'.$html.'</body></html>');
    }
    public function test_outbox_delivers_only_after_commit_once_and_rolls_back_with_task()
    {
        DB::beginTransaction();$task=$this->task();$this->assertSame(0,DB::table('notifications')->count());DB::commit();
        $this->assertSame(2,DB::table('notifications')->count());$this->assertSame([10,11],DB::table('notifications')->orderBy('notifiable_id')->pluck('notifiable_id')->all());
        app(HousekeepingAlerts::class)->deliver();$this->assertSame(2,DB::table('notifications')->count());
        $before=DB::table('hms_housekeeping_outbox')->count();DB::beginTransaction();app(HousekeepingAlerts::class)->record(1,'task',$task->id,999,'start',$task->reference);DB::rollBack();$this->assertSame($before,DB::table('hms_housekeeping_outbox')->count());
        $event=DB::table('hms_housekeeping_outbox')->first();$this->assertNotNull(app(HousekeepingAlerts::class)->target($this->worker,$event));
        $this->worker->revokePermissionTo('hms.housekeeping_tasks_own');$this->assertNull(app(HousekeepingAlerts::class)->target($this->worker->fresh(),$event));
    }
    public function test_disabled_alerts_retry_and_native_bell_parsing_rechecks_permissions()
    {
        $options=app(HousekeepingOptions::class);$options->save($this->manager,1,$this->operationalInput(['notifications_enabled'=>false]));$task=$this->task();$this->assertSame(0,DB::table('notifications')->count());
        $options->save($this->manager,1,$this->operationalInput(['version'=>1,'notifications_enabled'=>true]));$this->assertSame(1,app(HousekeepingAlerts::class)->deliver(1));
        $parsed=app(\App\Utils\Util::class)->parseNotifications($this->manager->notifications()->get());$this->assertCount(1,$parsed);$this->assertStringContainsString($task->reference,$parsed[0]['msg']);$this->assertStringContainsString('/housekeeping/alerts/',$parsed[0]['link']);
        $this->assertSame(0,app(HousekeepingAlerts::class)->deliver(1));
    }
    public function test_report_filters_do_not_duplicate_multi_booking_occupancy_or_cross_business()
    {
        DB::table('hms_housekeeping_histories')->insert(['business_id'=>1,'hms_room_id'=>1,'actor_id'=>11,'action'=>'release','from_status'=>'unverified','to_status'=>'ready','from_dnd'=>false,'to_dnd'=>false,'version'=>1,'reason'=>'Verified','created_at'=>now()]);
        foreach([1,2]as$id){DB::table('transactions')->insert(['id'=>$id,'business_id'=>1,'type'=>'hms_booking','status'=>'confirmed','check_in'=>now()->subHour()]);DB::table('hms_booking_lines')->insert(['transaction_id'=>$id,'hms_room_id'=>1]);}
        $s=app(HousekeepingReports::class);$data=$s->data($this->manager,1,['report'=>'readiness']);$this->assertCount(1,$data['rows']);$this->assertSame('Yes',$data['rows'][0][5]);$this->assertSame(1,$data['metrics']['ready']);
        $this->assertSame([], $s->data($this->manager,1,['report'=>'readiness','building_id'=>2])['rows']);
        $this->rejected(fn()=>$s->data($this->manager,1,['report'=>'readiness','location_id'=>1]),422);
        $this->rejected(fn()=>$s->data($this->worker,1,['report'=>'readiness']),403);
    }
    public function test_task_performance_preserves_completed_cycle_and_lost_handover_privacy()
    {
        $task=$this->task();$service=app(HousekeepingTaskService::class);
        foreach(['accept','start','complete'] as $action)$service->transition($this->worker,1,$task->id,['action'=>$action,'version'=>$task->fresh()->version,'notes'=>'Work done']);
        $s=app(HousekeepingReports::class);$data=$s->data($this->worker,1,['report'=>'performance']);$this->assertCount(1,$data['rows']);$this->assertSame(1,$data['rows'][0][1]);
        $item=HmsLostItem::create(['business_id'=>1,'creation_key'=>(string)Str::uuid(),'fingerprint'=>str_repeat('x',64),'description'=>'Watch','found_place'=>'Lobby','found_at'=>now()->subDays(40),'finder_id'=>11,'storage_location'=>'Safe','status'=>'returned','recipient'=>'PRIVATE OWNER','handover_evidence'=>'PRIVATE RECEIPT','released_at'=>now(),'released_by'=>11,'version'=>1]);
        $private=$s->data($this->manager,1,['report'=>'handovers']);$public=$s->data($this->worker,1,['report'=>'handovers']);
        $this->assertCount(1,$public['rows']);$this->assertSame(8,count($public['headers']));$this->assertSame(10,count($private['headers']));$this->assertStringNotContainsString('PRIVATE OWNER',json_encode($public));
        $this->assertSame([], $s->data($this->manager,1,['report'=>'lost_found'])['rows']);
    }
    public function test_operational_settings_versions_manual_choices_and_qr_rotation_are_authorised()
    {
        $existing=$this->task();
        $s=app(HousekeepingOptions::class);$s->save($this->manager,1,$this->operationalInput(['task_types'=>['checkout','corrective']]));$this->rejected(fn()=>$this->task(),422);$this->rejected(fn()=>$s->save($this->manager,1,$this->operationalInput()),409);
        $replayed=app(HousekeepingTaskService::class)->create($this->manager,1,['rooms'=>[1],'creation_key'=>$existing->creation_key,'type'=>$existing->type,'priority'=>$existing->priority,'due_at'=>$existing->due_at->format('Y-m-d\TH:i'),'assignee_id'=>10]);$this->assertSame($existing->id,$replayed->first()->id);
        $c=new \Modules\Hms\Http\Controllers\HousekeepingOperationsController();$r=$this->scopedRequest(['reason'=>'Room labels']);$c->generate($r,app(\Modules\Hms\Services\HousekeepingService::class),$s);$label=DB::table('hms_housekeeping_room_qr')->first();$this->assertNotNull($label);
        $r=$this->scopedRequest(['room_id'=>1,'version'=>1,'reason'=>'Replace old label']);$c->generate($r,app(\Modules\Hms\Services\HousekeepingService::class),$s);$fresh=DB::table('hms_housekeeping_room_qr')->first();$this->assertNotSame($label->token,$fresh->token);$this->assertSame(2,(int)$fresh->version);
        $this->actingAs($this->worker);$r=$this->scopedRequest();
        $this->rejected(fn()=>$c->room($r,app(\Modules\Hms\Services\HousekeepingService::class),$s,app(HousekeepingTaskService::class),$label->token),404);
        $this->rejected(fn()=>$c->generate($this->scopedRequest(['reason'=>'Not allowed']),app(\Modules\Hms\Services\HousekeepingService::class),$s),403);
    }
    public function test_real_report_exports_and_themed_dashboard_labels_and_mobile_room_render()
    {
        $task=$this->task();app(HousekeepingOptions::class)->save($this->manager,1,$this->operationalInput());
        Schema::create('system',function(Blueprint $t){$t->string('key');$t->text('value')->nullable();});app('view')->share('errors',new \Illuminate\Support\ViewErrorBag());
        $layout=tempnam(sys_get_temp_dir(),'hk-operations-layout-');file_put_contents($layout,"@yield('content')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($layout));
        $c=new \Modules\Hms\Http\Controllers\HousekeepingOperationsController();$rooms=app(\Modules\Hms\Services\HousekeepingService::class);$options=app(HousekeepingOptions::class);$reports=app(HousekeepingReports::class);
        try{
            $r=$this->scopedRequest(['report'=>'tasks']);$html=$c->reports($r,$reports)->getContent();$this->assertStringContainsString($task->reference,$html);$this->assertStringContainsString('tw-from-indigo-600',$html);$this->browserFixture('reports',$html);
            $pdf=$c->export($r,$reports,'pdf');$this->assertStringStartsWith('%PDF',$pdf->getContent());
            $xlsx=$c->export($r,$reports,'xlsx');$this->assertFileExists($xlsx->getFile()->getPathname());
            $html=$c->dashboard($this->scopedRequest(),$rooms)->getContent();$this->assertStringContainsString('Assigned workload',$html);$this->browserFixture('dashboard',$html);
            $c->generate($this->scopedRequest(['reason'=>'Print labels']),$rooms,$options);$html=$c->labels($this->scopedRequest(),$rooms,$options)->getContent();$this->assertStringContainsString('data:image/png;base64,',$html);$this->browserFixture('labels',$html);
            $this->actingAs($this->worker);$token=DB::table('hms_housekeeping_room_qr')->value('token');$html=$c->room($this->scopedRequest(),$rooms,$options,app(HousekeepingTaskService::class),$token)->getContent();$this->assertStringContainsString('Accept Task',$html);$this->assertStringContainsString($task->reference,$html);$this->browserFixture('mobile-room',$html);
            $this->rejected(fn()=>$c->export($this->scopedRequest(['report'=>'tasks']),$reports,'xlsx'),403);
        }finally{unlink($layout);}
    }
    public function test_failed_notification_delivery_keeps_committed_task_and_retry_is_safe()
    {
        Schema::drop('notifications');Schema::create('notifications',fn(Blueprint $t)=>$t->uuid('id')->primary());
        $task=$this->task();$this->assertTrue(HmsHousekeepingTask::whereKey($task->id)->exists());$this->assertNull(DB::table('hms_housekeeping_outbox')->value('delivered_at'));$this->assertSame(0,DB::transactionLevel());
        Schema::drop('notifications');Schema::create('notifications',function(Blueprint $t){$t->uuid('id')->primary();$t->string('type');$t->string('notifiable_type');$t->integer('notifiable_id');$t->text('data');$t->timestamp('read_at')->nullable();$t->timestamps();});
        $this->assertSame(1,app(HousekeepingAlerts::class)->deliver(1));$this->assertSame(2,DB::table('notifications')->count());$this->assertSame(0,app(HousekeepingAlerts::class)->deliver(1));
    }
    public function test_overdue_alert_scan_deduplicates_and_no_longer_targets_rescheduled_task()
    {
        $task=$this->task(['due_at'=>now()->subHour()->format('Y-m-d\TH:i')]);$alerts=app(HousekeepingAlerts::class);$alerts->captureOverdue();$alerts->captureOverdue();
        $this->assertSame(1,DB::table('hms_housekeeping_outbox')->where('event','overdue')->count());$event=DB::table('hms_housekeeping_outbox')->where('event','overdue')->first();$this->assertNotNull($alerts->target($this->worker,$event));
        $task->due_at=now()->addHour();$task->save();$this->assertNull($alerts->target($this->worker,$event));
    }
    public function test_overdue_scan_uses_business_clock_and_excel_cells_do_not_execute_formulas()
    {
        Schema::table('business',fn(Blueprint $t)=>$t->string('time_zone')->nullable());DB::table('business')->where('id',1)->update(['time_zone'=>'Asia/Tokyo']);
        $task=$this->task(['due_at'=>now('Asia/Tokyo')->subHour()->format('Y-m-d\TH:i')]);$alerts=app(HousekeepingAlerts::class);$alerts->captureOverdue();
        $event=DB::table('hms_housekeeping_outbox')->where('event','overdue')->first();$this->assertNotNull($event);$this->assertNotNull($alerts->target($this->worker->fresh(),$event));
        $export=new \Modules\Hms\Exports\HousekeepingReportExport(['headers'=>['Category'],'rows'=>[['=HYPERLINK("https://example.invalid")']]]);$sheet=new \PhpOffice\PhpSpreadsheet\Spreadsheet();$cell=$sheet->getActiveSheet()->getCell('A1');$export->bindValue($cell,$export->array()[0][0]);$this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING,$cell->getDataType());
    }
    public function test_inspection_request_maintenance_and_supply_reports_count_source_rows_once()
    {
        foreach(['approved','rejected'] as $index=>$decision)DB::table('hms_housekeeping_inspections')->insert(['business_id'=>1,'task_id'=>100,'hms_room_id'=>1,'task_version'=>$index+1,'inspector_id'=>11,'checklist'=>json_encode(['revision'=>1]),'results'=>'[]','policy_snapshot'=>'{}','decision'=>$decision,'comments'=>'Checked','created_at'=>now()]);
        foreach(['request','maintenance'] as $kind)\Modules\Hms\Entities\HmsServiceTicket::create(['business_id'=>1,'kind'=>$kind,'hms_room_id'=>1,'creation_key'=>(string)Str::uuid(),'fingerprint'=>str_repeat('x',64),'category'=>'Towels / Light','description'=>'Check room','priority'=>'normal','source_department'=>'Front Office','reporter_id'=>11,'status'=>$kind==='request'?'new':'open','received_at'=>now()]);
        $item=\Modules\Hms\Entities\HmsSupplyItem::create(['business_id'=>1,'location_id'=>3,'variation_id'=>4,'unit_id'=>1,'mode'=>'consumable','created_by'=>11]);
        DB::table('hms_supply_movements')->insert(['business_id'=>1,'item_id'=>$item->id,'operation_key'=>(string)Str::uuid(),'fingerprint'=>str_repeat('x',64),'action'=>'consume','quantity'=>2,'actor_id'=>11,'reason'=>'Used','snapshot'=>'{}','created_at'=>now()]);
        $s=app(HousekeepingReports::class);$data=$s->data($this->manager,1,['report'=>'inspections']);$this->assertCount(2,$data['rows']);$this->assertSame(50.0,$data['metrics']['pass_percent']);
        foreach(['requests','maintenance','supplies'] as $type)$this->assertCount(1,$s->data($this->manager,1,['report'=>$type])['rows']);
        $this->assertSame([],$s->data($this->manager,1,['report'=>'supplies','location_id'=>99])['rows']);
    }
    public function test_overdue_report_filters_due_dates_not_the_creation_month()
    {
        // A rolling "one hour ago" crosses the date filter near midnight.
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-23 12:00:00',config('app.timezone')));
        try {
        $task=$this->task(['due_at'=>now()->subHour()->format('Y-m-d\TH:i')]);
        DB::table('hms_housekeeping_tasks')->where('id',$task->id)->update(['created_at'=>now()->subMonths(2)]);
        $filters=['date_from'=>now()->toDateString(),'date_to'=>now()->toDateString()];$reports=app(HousekeepingReports::class);
        $this->assertCount(1,$reports->data($this->manager,1,$filters+['report'=>'overdue'])['rows']);
        $this->assertSame([],$reports->data($this->manager,1,$filters+['report'=>'tasks'])['rows']);
        $this->assertStringContainsString('due date',$reports->data($this->manager,1,$filters+['report'=>'overdue'])['notes']);
        } finally { \Carbon\Carbon::setTestNow(); }
    }
    public function test_report_choices_default_to_owned_tasks_and_reject_invalid_status_or_long_ranges()
    {
        $this->task();$reports=app(HousekeepingReports::class);$data=$reports->data($this->worker,1,[]);
        $this->assertSame('tasks',$data['filters']['report']);$this->assertNotContains('readiness',$reports->available($this->worker));$this->assertNotContains('inspections',$reports->available($this->worker));
        $this->rejected(fn()=>$reports->data($this->worker,1,['report'=>'readiness']),403);
        $this->rejected(fn()=>$reports->data($this->manager,1,['report'=>'tasks','status'=>'made_up']),422);
        $this->rejected(fn()=>$reports->data($this->manager,1,['date_from'=>now()->subYears(2)->toDateString()]),422);
    }
    public function test_report_clock_uses_business_date_and_past_occupancy_is_not_invented()
    {
        Schema::table('business',fn(Blueprint $t)=>$t->string('time_zone')->nullable());DB::table('business')->where('id',1)->update(['time_zone'=>'Asia/Tokyo']);
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-20 16:30:00','UTC'));
        try{
            $reports=app(HousekeepingReports::class);$current=$reports->data($this->manager,1,['report'=>'readiness']);$this->assertSame('2026-12-21',$current['filters']['date_to']);$this->assertSame('Asia/Tokyo',$current['timezone']);
            $past=$reports->data($this->manager,1,['report'=>'readiness','date_from'=>'2026-12-20','date_to'=>'2026-12-20']);$this->assertStringContainsString('Unverified',$past['rows'][0][5]);
        }finally{\Carbon\Carbon::setTestNow();}
    }
    public function test_policy_and_checklist_changes_keep_actual_versions_and_audited_reasons()
    {
        $service=app(\Modules\Hms\Services\HousekeepingInspectionService::class);
        $policy=['version'=>0,'allow_self_inspection'=>false,'require_ready_checkin'=>true,'checkout_due_minutes'=>0,'reason'=>'Approved hotel policy'];
        $service->savePolicy($this->manager,1,$policy);$saved=json_decode(DB::table('hms_housekeeping_policy_histories')->value('after'),true);$this->assertSame(1,$saved['version']);$this->assertEquals(0,$saved['checkout_due_minutes']);
        $this->assertSame('Approved hotel policy',DB::table('hms_housekeeping_operations_audit')->where('action','inspection_policy')->value('reason'));
        $service->saveChecklist($this->manager,1,['previous_id'=>1,'name'=>'Revised','items'=>"Bed\nBathroom\nLock",'active'=>true,'reason'=>'Checklist approved']);
        $this->assertSame(1,DB::table('hms_housekeeping_operations_audit')->where('action','checklist_revision')->count());
        $this->assertSame(['Bed','Bathroom'],json_decode(DB::table('hms_housekeeping_checklists')->where('id',1)->value('items'),true));
        $this->rejected(fn()=>$service->savePolicy($this->manager,1,$policy),409);
    }
    public function test_settings_history_and_named_report_filters_render_in_the_existing_theme()
    {
        app('view')->share('errors',new \Illuminate\Support\ViewErrorBag());
        Schema::create('system',function(Blueprint $t){$t->string('key');$t->text('value')->nullable();});
        $service=app(\Modules\Hms\Services\HousekeepingInspectionService::class);$service->savePolicy($this->manager,1,['version'=>0,'allow_self_inspection'=>false,'require_ready_checkin'=>true,'checkout_due_minutes'=>0,'reason'=>'Approved policy']);
        app(HousekeepingOptions::class)->save($this->manager,1,$this->operationalInput());
        $this->task();
        $layout=tempnam(sys_get_temp_dir(),'hk-settings-layout-');file_put_contents($layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($layout));
        try{
            $c=new \Modules\Hms\Http\Controllers\HousekeepingInspectionController();$r=$this->scopedRequest();$response=$c->settings($r,app(\Modules\Hms\Services\HousekeepingService::class));$html=$response->getContent();
            $this->assertStringContainsString('Settings change history',$html);$this->assertStringContainsString('Approved policy',$html);$this->assertStringContainsString('name="reason"',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));$this->browserFixture('hk-settings',$html);
            $ops=new \Modules\Hms\Http\Controllers\HousekeepingOperationsController();$report=$ops->reports($this->scopedRequest(['report'=>'tasks']),app(HousekeepingReports::class))->getContent();$this->assertStringContainsString('Staff 10 (#10)',$report);$this->assertStringContainsString('<select id="status"',$report);$this->browserFixture('reports',$report);
            $r=$this->scopedRequest();$this->actingAs($this->worker);$this->rejected(fn()=>$c->settings($r,app(\Modules\Hms\Services\HousekeepingService::class)),403);
        }finally{unlink($layout);}
    }
    public function test_filtered_exports_include_all_rows_instead_of_only_the_visible_page()
    {
        app(HousekeepingOptions::class)->save($this->manager,1,$this->operationalInput(['notifications_enabled'=>false]));
        $ids=[1];foreach(range(3,27) as $id){DB::table('hms_rooms')->insert(['id'=>$id,'hms_room_type_id'=>1,'room_number'=>'R'.$id]);$ids[]=$id;}
        app(HousekeepingTaskService::class)->create($this->manager,1,['rooms'=>$ids,'creation_key'=>(string)Str::uuid(),'type'=>'stayover','priority'=>'normal','due_at'=>now()->addHour()->format('Y-m-d\TH:i'),'assignee_id'=>10]);
        Schema::create('system',function(Blueprint $t){$t->string('key');$t->text('value')->nullable();});app('view')->share('errors',new \Illuminate\Support\ViewErrorBag());
        $layout=tempnam(sys_get_temp_dir(),'hk-export-layout-');file_put_contents($layout,"@yield('content')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($layout));
        try{
            $r=$this->scopedRequest(['report'=>'tasks','staff_id'=>10,'status'=>'assigned']);$c=new \Modules\Hms\Http\Controllers\HousekeepingOperationsController();$reports=app(HousekeepingReports::class);$response=$c->reports($r,$reports);$page=$response->getOriginalContent()->getData()['rows'];
            $this->assertSame(26,$page->total());$this->assertCount(25,$page->items());
            $xlsx=$c->export($r,$reports,'xlsx');$archive=new \PharData($xlsx->getFile()->getPathname());$sheet=simplexml_load_string($archive['xl/worksheets/sheet1.xml']->getContent());$sheet->registerXPathNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$this->assertCount(27,$sheet->xpath('//s:sheetData/s:row'));
            $this->assertSame(26,$reports->data($this->manager,1,['report'=>'tasks','staff_id'=>10])['metrics']['count']);
        }finally{unlink($layout);}
    }
    public function test_settings_posts_check_permission_and_require_a_change_reason()
    {
        $c=new \Modules\Hms\Http\Controllers\HousekeepingInspectionController();$inspections=app(\Modules\Hms\Services\HousekeepingInspectionService::class);
        $r=$this->scopedRequest();$this->actingAs($this->worker);$this->rejected(fn()=>$c->saveSettings($r,$inspections),403);$this->rejected(fn()=>$c->saveChecklist($r,$inspections),403);
        $this->actingAs($this->manager);try{$c->saveSettings($r,$inspections);$this->fail('Expected reason validation');}catch(\Illuminate\Validation\ValidationException $e){$this->assertArrayHasKey('reason',$e->errors());}
        $this->assertSame(0,DB::table('hms_housekeeping_policies')->count());
    }
}
