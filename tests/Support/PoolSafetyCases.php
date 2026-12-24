<?php
namespace Tests\Support;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;
use Modules\Hms\Services\{PoolSafety,PoolReports,PoolAlerts,PoolReception,PoolNativeBilling};

trait PoolSafetyCases
{
    private function safetyPermissions(): void
    {
        foreach(array_unique(array_merge(array_values(PoolSafety::ACTIONS),['hms.pool_reports','hms.pool_financial_reports','hms.pool_export'])) as $p){\Spatie\Permission\Models\Permission::findOrCreate($p,'web');$this->actor->givePermissionTo($p);}
    }
    private function safetyChange($f,$action,array $input=[])
    {
        return app(PoolSafety::class)->mutate($this->actor,1,$f->id,$action,$input+['operation_id'=>(string)Str::uuid(),'reason'=>'Isolated test findings']);
    }
    private function testChecklist($f,$kind='opening',array $changes=[])
    {
        $this->safetyPermissions();$latest=app(PoolSafety::class)->latest($f->id,$kind);
        return $this->safetyChange($f,'checklist',array_replace(['kind'=>$kind,'version'=>$latest->revision??0,'name'=>'TEST checklist','valid_minutes'=>120,'items'=>[['label'=>'TEST approved check','type'=>'pass_fail','critical'=>1,'unit'=>null,'min'=>null,'max'=>null]]],$changes));
    }
    private function safetyLog($f,$kind='opening',array $answers=['item_0'=>'pass'],?string $date=null)
    {
        return $this->safetyChange($f,'log',['kind'=>$kind,'checklist_id'=>app(PoolSafety::class)->latest($f->id,$kind)->id,'operating_date'=>$date??now($this->s->timezone(1))->toDateString(),'answers'=>$answers]);
    }
    private function ensureOpeningFixture($f,$date): void
    {
        $this->safetyPermissions();$s=app(PoolSafety::class);if(!$s->latest($f->id,'opening'))$this->testChecklist($f);
        if(!$s->opening($f,$date))$this->safetyLog($f,'opening',['item_0'=>'pass'],$date);
    }
    private function rawReception($b,$action,array $input=[])
    {
        return app(PoolReception::class)->run($this->actor,1,$b->id,$input+['action'=>$action,'operation_id'=>(string)Str::uuid(),'version'=>$b->fresh()->version,'reason'=>'Test reception without fixture auto-opening']);
    }
    public function test_opening_is_required_expires_and_revision_changes_invalidate_it()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));
        $this->denied(fn()=>$this->rawReception($b,'admit',['adults'=>1,'children'=>0]),422);
        $this->testChecklist($f,'opening',['valid_minutes'=>1]);$this->safetyLog($f,'opening',['item_0'=>'pass'],$b->operating_date);
        $this->rawReception($b,'admit',['adults'=>1,'children'=>0]);$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinutes(3)->format('Y-m-d H:i:s'));
        $this->denied(fn()=>$this->rawReception($b,'admit',['adults'=>0,'children'=>1]),422);
        $this->safetyLog($f,'opening',['item_0'=>'pass'],$b->operating_date);$this->testChecklist($f,'opening',['valid_minutes'=>120]);
        $this->denied(fn()=>$this->rawReception($b,'admit',['adults'=>0,'children'=>1]),422);$this->assertSame(1,DB::table('hms_pool_attendances')->count());
    }
    public function test_critical_reading_holds_reservations_and_admission_but_never_blocks_exits()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));$this->ensureOpeningFixture($f,$b->operating_date);
        $a=$this->rawReception($b,'admit',['adults'=>1,'children'=>0]);$this->testChecklist($f,'water',['items'=>[['label'=>'TEST synthetic range','type'=>'numeric','unit'=>'test units','min'=>2,'max'=>4,'critical'=>1]]]);
        $result=$this->safetyLog($f,'water',['item_0'=>'5'],$b->operating_date);$this->assertFalse($result['passed']);$this->assertTrue($result['critical_failure']);$this->assertSame(1,DB::table('hms_pool_holds')->whereNull('released_at')->count());
        $this->denied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r)),422);$this->denied(fn()=>$this->rawReception($b,'admit',['adults'=>0,'children'=>1]),422);
        $this->rawReception($b,'exit',['attendance_id'=>$a['attendance_id'],'adults'=>1,'children'=>0]);$this->assertSame(0,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
        $this->assertTrue($this->s->availability($f,$this->s->slots($f,$b->operating_date)[0])['closed']);
    }
    public function test_release_requires_new_latest_supervisor_inspection_and_preserves_other_holds()
    {
        $f=$this->facility();$this->safetyPermissions();$this->testChecklist($f,'inspection');$old=$this->safetyLog($f,'inspection');$hold=$this->safetyChange($f,'hold');
        $this->denied(fn()=>$this->safetyChange($f,'release_hold',['id'=>$hold['hold_id'],'version'=>1,'inspection_id'=>$old['log_id']]),422);
        $pass=$this->safetyLog($f,'inspection');$another=$this->safetyChange($f,'hold');
        $this->safetyChange($f,'release_hold',['id'=>$hold['hold_id'],'version'=>1,'inspection_id'=>$pass['log_id']]);$this->assertSame(1,app(PoolSafety::class)->holds($f->id)->count());
        $this->denied(fn()=>$this->safetyChange($f,'release_hold',['id'=>$another['hold_id'],'version'=>1,'inspection_id'=>$pass['log_id']]),422);
        $new=$this->safetyLog($f,'inspection');$this->safetyChange($f,'release_hold',['id'=>$another['hold_id'],'version'=>1,'inspection_id'=>$new['log_id']]);$this->assertSame(0,app(PoolSafety::class)->holds($f->id)->count());
    }
    public function test_critical_incident_resolution_and_release_are_separate_and_private()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->safetyPermissions();$i=$this->safetyChange($f,'incident',['title'=>'TEST incident','severity'=>'critical','details'=>'PRIVATE DETAILS','booking_id'=>$b->id,'happened_at'=>now($this->s->timezone(1))->format('Y-m-d\TH:i')]);
        $this->testChecklist($f,'inspection');$inspection=$this->safetyLog($f,'inspection');$hold=DB::table('hms_pool_holds')->first();
        $this->denied(fn()=>$this->safetyChange($f,'release_hold',['id'=>$hold->id,'version'=>1,'inspection_id'=>$inspection['log_id']]),422);
        $this->safetyChange($f,'resolve',['id'=>$i['incident_id'],'version'=>1,'corrective_action'=>'TEST action']);$this->assertSame(1,app(PoolSafety::class)->holds($f->id)->count());
        $this->safetyChange($f,'release_hold',['id'=>$hold->id,'version'=>1,'inspection_id'=>$inspection['log_id']]);$this->assertSame(0,app(PoolSafety::class)->holds($f->id)->count());
        $this->actor->selected_contacts=1;$this->actor->save();$this->assertSame(0,app(PoolSafety::class)->incidents($this->actor,1)->count());
    }
    public function test_closure_release_reopens_only_its_range_and_retries_do_not_duplicate()
    {
        $f=$this->facility();$this->safetyPermissions();$date=now($this->s->timezone(1))->addDay()->format('Y-m-d');$input=['operation_id'=>(string)Str::uuid(),'starts_at'=>$date.'T09:00','ends_at'=>$date.'T10:00'];
        $a=$this->safetyChange($f,'closure',$input);$this->assertEquals($a,$this->safetyChange($f,'closure',$input));$this->assertSame(1,DB::table('hms_pool_closures')->count());
        $this->testChecklist($f,'inspection');$log=$this->safetyLog($f,'inspection');$this->safetyChange($f,'release_closure',['id'=>$a['closure_id'],'version'=>1,'inspection_id'=>$log['log_id']]);
        $this->assertFalse($this->s->availability($f,$this->s->slots($f,$date)[0])['closed']);
        $this->denied(fn()=>$this->safetyChange($f,'release_closure',['id'=>$a['closure_id'],'version'=>1,'inspection_id'=>$log['log_id']]),409);
    }
    public function test_safety_validation_scope_rollback_and_immutable_snapshots()
    {
        $f=$this->facility();$this->testChecklist($f);$old=$this->safetyLog($f);$snapshot=DB::table('hms_pool_safety_logs')->where('id',$old['log_id'])->value('snapshot');
        $this->testChecklist($f,'opening',['name'=>'Revised']);$this->assertSame($snapshot,DB::table('hms_pool_safety_logs')->where('id',$old['log_id'])->value('snapshot'));
        $this->actor->revokePermissionTo('hms.pool_release');$this->testChecklist($f,'inspection');$this->actor->revokePermissionTo('hms.pool_release');$this->denied(fn()=>$this->safetyLog($f,'inspection'),403);
        $this->actor->revokePermissionTo('access_all_locations');$this->expectModelDenied(fn()=>$this->safetyChange($f,'hold'));
        $this->actor->givePermissionTo('access_all_locations');Schema::drop('hms_pool_audits');
        try{$this->safetyChange($f,'hold');$this->fail('Expected audit failure');}catch(\Illuminate\Database\QueryException $e){$this->assertSame(0,DB::table('hms_pool_holds')->count());}
    }
    public function test_financial_reports_keep_quotes_bills_credits_and_payments_separate()
    {
        // Keep native local payment dates and the fixture's business date on the
        // same day; a live midnight/timezone boundary is not this test's subject.
        $this->freezePoolTime('2026-12-23 07:00:00');
        [$f,$r,$b]=$this->operationalBooking();$this->safetyPermissions();$paid=$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);$this->operate($b,'cancel',['disposition'=>'full_credit']);$this->operate($b,'refund',['amount'=>'40','method'=>'cash','original_payment_id'=>$paid['payment_id']]);
        [$quote]=$this->reserve($this->input($f,$r));$s=app(PoolReports::class);$filters=['report'=>'financial','from'=>$b->operating_date,'to'=>$b->operating_date];$report=$s->data($this->actor,1,$filters);
        $this->assertCount(2,$report['rows']);$this->assertSame('288.7500',$report['metrics']['NGN']['billed']);$this->assertSame('288.7500',$report['metrics']['NGN']['credits']);$this->assertSame('100.0000',$report['metrics']['NGN']['collected']);$this->assertSame('40.0000',$report['metrics']['NGN']['refunded']);$this->assertSame('288.7500',$report['metrics']['NGN']['unbilled_quotes']);
        $today=now($this->s->timezone(1))->toDateString();$cash=$s->data($this->actor,1,['report'=>'payments','from'=>$today,'to'=>$today]);$this->assertCount(2,$cash['rows']);
        $this->actor->revokePermissionTo('hms.pool_financial_reports');$this->denied(fn()=>$s->data($this->actor,1,$filters),403);
    }
    public function test_operational_reports_do_not_invent_attendance_or_expose_other_contacts()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->safetyPermissions();$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));$this->operate($b,'admit',['adults'=>1,'children'=>0]);
        $reports=app(PoolReports::class);$filt=['from'=>$b->operating_date,'to'=>$b->operating_date];
        $a=$reports->data($this->actor,1,$filt+['report'=>'attendance']);$this->assertSame(1,$a['metrics']['admitted']);$this->assertSame(1,$a['metrics']['inside_now_from_these_admissions']);
        $u=$reports->data($this->actor,1,$filt+['report'=>'utilisation']);$this->assertSame(3,$u['rows'][0][4]);$this->assertSame(1,$u['rows'][0][5]);
        $this->actor->selected_contacts=1;$this->actor->save();$this->assertSame([],$reports->data($this->actor,1,$filt+['report'=>'bookings'])['rows']);
        $this->assertSame([],$reports->data($this->actor,1,$filt+['report'=>'financial'])['rows']);
    }
    public function test_pool_alerts_commit_retry_bell_parsing_and_revocation_are_safe()
    {
        [$f,$r,$b]=$this->operationalBooking([],['notifications_enabled'=>1]);$this->safetyPermissions();$alerts=app(PoolAlerts::class);$initial=DB::table('notifications')->count();$this->assertSame(1,$initial);
        DB::beginTransaction();$this->safetyChange($f,'hold');$this->assertSame($initial,DB::table('notifications')->count());DB::commit();$this->assertGreaterThan($initial,DB::table('notifications')->count());
        $before=DB::table('notifications')->count();$alerts->deliver();$this->assertSame($before,DB::table('notifications')->count());
        $parsed=app(\App\Utils\Util::class)->parseNotifications($this->actor->notifications()->get());$this->assertNotEmpty($parsed);$this->assertArrayHasKey('read_at',$parsed[0]);
        $this->actor->revokePermissionTo('hms.pool_view');$this->assertSame([],app(\App\Utils\Util::class)->parseNotifications($this->actor->notifications()->get()));
    }
    public function test_notification_delivery_failure_does_not_rollback_the_hold_and_can_retry()
    {
        $f=$this->facility(['notifications_enabled'=>1]);$this->safetyPermissions();$failed=false;
        DB::listen(function($query)use(&$failed){if(!$failed && preg_match('/insert.*notifications/i',$query->sql)){$failed=true;throw new \RuntimeException('Fixture delivery failure');}});
        $this->safetyChange($f,'hold');$this->assertTrue($failed);$this->assertSame(1,DB::table('hms_pool_holds')->count());$this->assertSame(0,DB::table('notifications')->count());$this->assertNull(DB::table('hms_pool_outbox')->value('delivered_at'));
        $this->assertSame(1,app(PoolAlerts::class)->deliver());$this->assertSame(1,DB::table('notifications')->count());app(PoolAlerts::class)->deliver();$this->assertSame(1,DB::table('notifications')->count());
    }
    public function test_scheduler_warns_about_real_overdue_visitors_without_auto_exit()
    {
        [$f,$r,$b]=$this->operationalBooking([],['notifications_enabled'=>1,'session_warning_minutes'=>10]);$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));$a=$this->operate($b,'admit',['adults'=>1,'children'=>0]);
        $alerts=app(PoolAlerts::class);$this->freezePoolTime(\Carbon\Carbon::parse($b->ends_at)->subMinutes(5)->format('Y-m-d H:i:s'));$alerts->capture();$alerts->capture();$this->assertSame(1,DB::table('hms_pool_outbox')->where('event','session_ending')->count());
        $this->freezePoolTime($b->ends_at);$alerts->capture();$alerts->capture();$this->assertSame(1,DB::table('hms_pool_outbox')->where('event','overdue_exit')->count());$this->assertSame(1,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
        $this->operate($b,'exit',['attendance_id'=>$a['attendance_id'],'adults'=>1,'children'=>0]);$event=DB::table('hms_pool_outbox')->where('event','overdue_exit')->first();$this->assertNull($alerts->target($this->actor,$event));
    }
    public function test_real_safety_report_views_pdf_and_excel_keep_user_text_literal()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->safetyPermissions();$this->testChecklist($f,'opening',['items'=>[['label'=>'TEST synthetic numeric check','type'=>'numeric','unit'=>'TEST units','min'=>2,'max'=>4,'critical'=>1]]]);$this->safetyLog($f,'opening',['item_0'=>3]);$this->testChecklist($f,'inspection');$this->safetyLog($f,'inspection');$this->safetyChange($f,'hold');
        DB::table('contacts')->where('id',1)->update(['name'=>'=1+1']);
        $this->layout=tempnam(sys_get_temp_dir(),'pool-ops-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $request=\Illuminate\Http\Request::create('/hms/pool/safety','GET',['facility_id'=>$f->id,'from'=>$b->operating_date,'to'=>$b->operating_date]);$request->setLaravelSession(app('session.store'));$request->setUserResolver(fn()=>$this->actor);app()->instance('request',$request);
        $c=new \Modules\Hms\Http\Controllers\PoolOperationsController();$safety=$c->safety($request,$this->s,app(PoolSafety::class));$this->assertStringContainsString('Active safety holds',$safety->getContent());$this->assertStringContainsString('no-store',$safety->headers->get('Cache-Control'));
        $reports=$c->reports($request,$this->s,app(PoolReports::class));$this->assertStringContainsString('=1+1',$reports->getContent());
        $pdf=$c->export($request,$this->s,app(PoolReports::class),'pdf');$this->assertStringStartsWith('%PDF',$pdf->getContent());
        $xlsx=$c->export($request,$this->s,app(PoolReports::class),'xlsx');$archive=new \PharData($xlsx->getFile()->getPathname());$sheet=simplexml_load_string($archive['xl/worksheets/sheet1.xml']->getContent());$sheet->registerXPathNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$cell=$sheet->xpath('//s:c[@r="D2"]')[0];$strings=simplexml_load_string($archive['xl/sharedStrings.xml']->getContent());$this->assertSame('s',(string)$cell['t']);$this->assertSame('=1+1',(string)$strings->si[(int)$cell->v]->t);
        if(getenv('HMS_BROWSER_FIXTURES')==='1')foreach(['pool-safety'=>$safety,'pool-reports'=>$reports] as $name=>$response){$dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);$html=str_replace([asset('js/hms-pool-safety.js'),asset('css/hms-pool.css')],['/js/hms-pool-safety.js','/css/hms-pool.css'],$response->getContent());file_put_contents($dir.'/'.$name.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-bg-gray-100">'.$html.'</body></html>');}
        $this->actor->revokePermissionTo('hms.pool_export');$this->denied(fn()=>$c->export($request,$this->s,app(PoolReports::class),'pdf'),403);
    }
    public function test_mysql_committed_hold_blocks_waiting_reservation_and_admission()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('HMS_POOL_MYSQL=1 enables actual hold contention.');
        [$f,$r,$b]=$this->operationalBooking();$clock=\Carbon\CarbonImmutable::parse($b->operating_date.' 09:01:00',$this->s->timezone(1))->utc()->format('Y-m-d H:i:s');$this->freezePoolTime($clock);$this->ensureOpeningFixture($f,$b->operating_date);
        $this->actor->revokePermissionTo('access_all_locations');$this->actor->givePermissionTo('location.1');$input=$this->input($f,$r,['operating_date'=>$b->operating_date,'slot'=>$this->s->slots($f,$b->operating_date)[1]['key']]);$quote=$this->s->quote($this->actor,1,$input);
        DB::beginTransaction();$this->safetyChange($f,'hold');$processes=[];
        try{
            foreach(['reserve','operate'] as $mode){$pipes=[];$process=proc_open([PHP_BINARY,base_path('tests/Support/pool-reservation-worker.php'),$this->mysqlDatabase],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());$this->assertIsResource($process);
                $payload=$mode==='reserve'?($input+['creation_key'=>(string)Str::uuid(),'quote_token'=>$quote['token'],'source'=>'TEST wait','policy_ack'=>1]):['action'=>'admit','booking_id'=>$b->id,'operation_id'=>(string)Str::uuid(),'version'=>$b->fresh()->version,'reason'=>'TEST wait','adults'=>1,'children'=>0];
                $payload+=['worker_mode'=>$mode,'worker_now'=>$clock];fwrite($pipes[0],json_encode($payload));fclose($pipes[0]);stream_set_timeout($pipes[1],30);$this->assertSame("READY\n",fgets($pipes[1]));$processes[]=[$process,$pipes];}
            DB::commit();foreach($processes as [$process,$pipes]){$outcome=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$this->assertSame(0,proc_close($process),$error);$this->assertSame('422',$outcome);}$processes=[];
            $this->assertSame(1,\Modules\Hms\Entities\HmsPoolBooking::count());$this->assertSame(0,DB::table('hms_pool_attendances')->count());
        }finally{if(DB::transactionLevel())DB::rollBack();foreach($processes as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}}
    }
    public function test_all_report_categories_return_consistent_columns_and_correct_operational_rows()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->safetyPermissions();$this->testChecklist($f);$this->safetyLog($f);
        $this->safetyChange($f,'incident',['title'=>'TEST record','severity'=>'low','details'=>'TEST evidence','happened_at'=>now($this->s->timezone(1))->format('Y-m-d\TH:i')]);
        $this->safetyChange($f,'hold');$this->operate($b,'cancel',['disposition'=>'full_credit']);
        $date=\Carbon\CarbonImmutable::parse($b->operating_date)->addDay()->toDateString();$this->safetyChange($f,'closure',['starts_at'=>$date.'T09:00','ends_at'=>$date.'T10:00']);
        $filters=['from'=>now($this->s->timezone(1))->toDateString(),'to'=>$date];$data=[];
        foreach(PoolReports::TYPES as $type){$data[$type]=app(PoolReports::class)->data($this->actor,1,$filters+['report'=>$type]);$this->assertArrayHasKey('rows',$data[$type]);foreach($data[$type]['rows'] as $row)$this->assertCount(count($data[$type]['headers']),$row);}
        $this->assertCount(1,$data['incidents']['rows']);$this->assertCount(1,$data['safety']['rows']);$this->assertCount(2,$data['closures']['rows']);$this->assertCount(1,$data['cancellations']['rows']);
    }
}
