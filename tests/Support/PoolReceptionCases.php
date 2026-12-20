<?php
namespace Tests\Support;

use App\{Transaction,TransactionPayment,TransactionSellLine};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hms\Services\{PoolReception,PoolNativeBilling,PoolPosting};
use Modules\Hms\Entities\HmsPoolBooking as Booking;

trait PoolReceptionCases
{
    private function operationalBooking(array $booking=[],array $facility=[],array $rate=[])
    {
        foreach(array_merge(array_values(PoolReception::PERMISSIONS),['sell.create','sell.payments','access_sell_return','hms.add_booking_payment','hms.reciept_booking']) as $p){
            \Spatie\Permission\Models\Permission::findOrCreate($p,'web');$this->actor->givePermissionTo($p);
        }
        $f=$this->facility($facility+['service_variation_id'=>1]);$r=$this->rate($f,$rate);[$b]=$this->reserve($this->input($f,$r,$booking));return [$f,$r,$b];
    }
    private function operate($b,$action,array $input=[])
    {
        if($action==='admit' && $b->starts_at<=\Carbon\CarbonImmutable::now('UTC')->format('Y-m-d H:i:s') && $b->ends_at>\Carbon\CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))$this->ensureOpeningFixture(\Modules\Hms\Entities\HmsPoolFacility::findOrFail($b->facility_id),$b->operating_date);
        return app(PoolReception::class)->run($this->actor,1,$b->id,$input+['action'=>$action,'operation_id'=>(string)Str::uuid(),'version'=>$b->fresh()->version,'reason'=>'Test operation']);
    }
    private function freezePoolTime($time): void {\Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse($time,'UTC'));\Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($time,'UTC'));}
    public function test_partial_unpaid_admission_and_real_exits_never_assume_session_end()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));
        $a=$this->operate($b,'admit',['adults'=>1,'children'=>0]);$this->operate($b,'admit',['adults'=>1,'children'=>1]);
        $this->assertSame(3,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
        $this->assertSame(2887500,app(PoolNativeBilling::class)->balance($b->fresh())['due']);$this->assertSame(0,TransactionPayment::count());$this->assertSame(1,Transaction::where('source','hms_pool')->count());
        $this->denied(fn()=>$this->operate($b,'admit',['adults'=>1,'children'=>0]),422);
        $this->operate($b,'exit',['attendance_id'=>$a['attendance_id'],'adults'=>1,'children'=>0]);
        $this->freezePoolTime(\Carbon\Carbon::parse($b->buffered_end)->addDay()->format('Y-m-d H:i:s'));
        $this->assertSame(2,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
        $this->denied(fn()=>$this->operate($b,'complete'),422);$this->denied(fn()=>$this->operate($b,'admit',['adults'=>1,'children'=>0]),422);
        $last=DB::table('hms_pool_attendances')->where('booking_id',$b->id)->orderByDesc('id')->first();$this->operate($b,'exit',['attendance_id'=>$last->id,'adults'=>1,'children'=>1]);$this->operate($b,'complete');
        $this->assertSame('completed',$b->fresh()->status);$this->assertSame(2887500,app(PoolNativeBilling::class)->balance($b->fresh())['due']);
    }
    public function test_native_collection_retries_overpayment_and_account_event_are_correct()
    {
        [$f,$r,$b]=$this->operationalBooking();$key=(string)Str::uuid();$input=['amount'=>'100','method'=>'cash','account_id'=>1,'operation_id'=>$key,'version'=>1];
        $first=$this->operate($b,'collect',$input);$retry=$this->operate($b,'collect',$input);$this->assertEquals($first,$retry);$this->assertSame(1,TransactionPayment::count());$this->assertSame(1,DB::table('account_transactions')->count());
        $this->assertEquals('credit',DB::table('account_transactions')->value('type'));
        $this->denied(fn()=>$this->operate($b,'collect',['amount'=>'200','method'=>'cash']),422);
        $this->denied(fn()=>$this->operate($b,'collect',array_replace($input,['amount'=>'101'])),409);
        $this->operate($b,'collect',['amount'=>'188.7500','method'=>'cash']);$this->assertSame(0,app(PoolNativeBilling::class)->balance($b->fresh())['due']);
        $sale=Transaction::findOrFail($b->fresh()->sale_id);$this->assertSame('paid',$sale->payment_status);$this->assertSame('288.75',(string)(float)$sale->final_total);
    }
    public function test_cancel_credit_and_partial_refunds_reconcile_native_receipts_and_accounts()
    {
        [$f,$r,$b]=$this->operationalBooking();$paid=$this->operate($b,'collect',['amount'=>'100','method'=>'cash','account_id'=>1]);
        $this->operate($b,'cancel',['disposition'=>'full_credit']);$b=$b->fresh();
        $this->assertSame('cancelled',$b->status);$this->assertSame(1,Transaction::where('type','sell_return')->count());
        $balance=app(PoolNativeBilling::class)->balance($b);$this->assertSame(0,$balance['due']);$this->assertSame(1000000,$balance['refund_due']);
        $this->operate($b,'refund',['original_payment_id'=>$paid['payment_id'],'amount'=>'40','method'=>'cash','account_id'=>1]);
        $this->assertSame(600000,app(PoolNativeBilling::class)->balance($b->fresh())['refund_due']);
        $this->denied(fn()=>$this->operate($b,'refund',['original_payment_id'=>$paid['payment_id'],'amount'=>'61','method'=>'cash']),422);
        $this->operate($b,'refund',['original_payment_id'=>$paid['payment_id'],'amount'=>'60','method'=>'cash','account_id'=>1]);
        $this->assertSame(0,app(PoolNativeBilling::class)->balance($b->fresh())['refund_due']);$this->assertSame(2,DB::table('account_transactions')->where('type','debit')->count());
        $this->assertEquals(1,TransactionSellLine::where('transaction_id',$b->sale_id)->value('quantity_returned'));
    }
    public function test_room_charge_uses_one_native_sale_in_folio_and_rejects_closed_stay()
    {
        [$f,$r,$b]=$this->operationalBooking(['visitor_type'=>'in_house','stay_id'=>1],[],['visitor_type'=>'in_house']);
        $this->operate($b,'room_charge',['room_id'=>1]);$sale=Transaction::findOrFail($b->fresh()->sale_id);
        $this->assertEquals(1,$sale->hms_booking_id);$this->assertEquals(1,$sale->hms_room_id);$this->assertSame('101',$sale->hms_room_number);
        $folio=app(\App\Services\GuestFolio::class)->summary(Transaction::findOrFail(1));$this->assertEquals(288.75,$folio['due']);$this->assertCount(2,$folio['rows']);
        $this->denied(fn()=>$this->operate($b,'room_charge',['room_id'=>1]),422);
        [$f2,$r2,$b2]=$this->operationalBooking(['visitor_type'=>'in_house','stay_id'=>1],[],['visitor_type'=>'in_house']);DB::table('transactions')->where('id',1)->update(['check_out'=>now()]);
        try{$this->operate($b2,'room_charge',['room_id'=>1]);$this->fail('Expected closed stay denial');}catch(\Illuminate\Validation\ValidationException $e){$this->assertSame(1,Transaction::where('source','hms_pool')->count());}
    }
    public function test_generic_native_edit_payment_delete_and_return_cannot_bypass_pool_controls()
    {
        [$f,$r,$b]=$this->operationalBooking();$result=$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);$sale=Transaction::findOrFail($b->fresh()->sale_id);$p=TransactionPayment::findOrFail($result['payment_id']);
        $this->denied(fn()=>$sale->update(['final_total'=>1]),422);$this->denied(fn()=>$p->delete(),422);$this->denied(fn()=>$sale->delete(),422);
        $line=TransactionSellLine::where('transaction_id',$sale->id)->firstOrFail();$this->denied(fn()=>$line->update(['unit_price'=>1]),422);
        $this->denied(fn()=>Transaction::create(['business_id'=>1,'contact_id'=>1,'type'=>'sell_return','status'=>'final','return_parent_id'=>$sale->id]),422);
        try{app(PoolPosting::class)->run(fn()=>throw new \RuntimeException('scope test'));}catch(\RuntimeException $e){}
        $this->denied(fn()=>$p->update(['amount'=>1]),422);$this->assertSame(1000000,app(PoolNativeBilling::class)->balance($b->fresh())['paid']);
    }
    public function test_reschedule_preserves_price_payment_and_releases_old_session_atomically()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);$old=$b->starts_at;$slot=$this->s->slots($f,$b->operating_date)[1];
        $this->operate($b,'reschedule',['operating_date'=>$b->operating_date,'slot'=>$slot['key']]);$b=$b->fresh();$this->assertSame($slot['start'],$b->starts_at);$this->assertSame('288.7500',$b->snapshot['total']);
        $this->assertSame(1000000,app(PoolNativeBilling::class)->balance($b)['paid']);$this->assertSame(1,Transaction::where('source','hms_pool')->count());
        $this->assertSame(10,$this->s->availability($f,['start'=>$old,'buffered_end'=>$slot['start']])['remaining']);
    }
    public function test_cancel_unbilled_quote_posts_nothing_and_no_show_never_releases_actual_attendees()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->operate($b,'cancel',['disposition'=>'full_credit']);$this->assertNull($b->fresh()->sale_id);$this->assertSame(0,app(PoolNativeBilling::class)->balance($b->fresh())['due']);
        [$f,$r,$b]=$this->operationalBooking();$this->denied(fn()=>$this->operate($b,'no_show'),422);$this->freezePoolTime($b->ends_at);$this->operate($b,'no_show');$this->assertSame('no_show',$b->fresh()->status);
        $this->assertSame(2887500,app(PoolNativeBilling::class)->balance($b->fresh())['due']);
    }
    public function test_overdue_occupancy_blocks_later_admission_and_does_not_invent_exits()
    {
        [$f,$r,$b]=$this->operationalBooking(['adults'=>10,'children'=>0]);$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));$this->operate($b,'admit',['adults'=>10,'children'=>0]);
        $next=$this->s->slots($f,$b->operating_date)[1];$this->freezePoolTime(\Carbon\Carbon::parse($next['start'])->subMinute()->format('Y-m-d H:i:s'));
        [$later]=$this->reserve($this->input($f,$r,['operating_date'=>$b->operating_date,'slot'=>$next['key'],'adults'=>1,'children'=>0]));$this->freezePoolTime(\Carbon\Carbon::parse($next['start'])->addMinute()->format('Y-m-d H:i:s'));
        $this->denied(fn()=>$this->operate($later,'admit',['adults'=>1,'children'=>0]),422);$this->assertSame(10,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
    }
    public function test_reception_permissions_mapping_versions_and_missing_account_are_checked()
    {
        [$f,$r,$b]=$this->operationalBooking();$this->actor->revokePermissionTo('hms.pool_collect');$this->denied(fn()=>$this->operate($b,'collect',['amount'=>1,'method'=>'cash']),403);$this->actor->givePermissionTo('hms.pool_collect');
        $this->denied(fn()=>$this->operate($b,'collect',['amount'=>1,'method'=>'cash','version'=>99]),409);
        $this->expectModelDenied(fn()=>$this->operate($b,'collect',['amount'=>1,'method'=>'cash','account_id'=>999]));$this->assertSame(0,Transaction::where('source','hms_pool')->count());
        DB::table('products')->where('id',1)->update(['enable_stock'=>1]);$this->expectModelDenied(fn()=>$this->operate($b,'collect',['amount'=>1,'method'=>'cash']));
    }
    public function test_operation_audit_failure_rolls_back_native_sale_payment_and_account_event()
    {
        [$f,$r,$b]=$this->operationalBooking();\Illuminate\Support\Facades\Schema::drop('hms_pool_audits');
        try{$this->operate($b,'collect',['amount'=>'100','method'=>'cash','account_id'=>1]);$this->fail('Expected audit failure');}catch(\Illuminate\Database\QueryException $e){$this->assertSame(0,TransactionPayment::count());$this->assertSame(0,DB::table('account_transactions')->count());$this->assertNull($b->fresh()->sale_id);$this->assertSame(0,DB::table('hms_pool_operations')->count());}
    }
    public function test_partial_collection_can_move_to_active_folio_without_duplicating_sale()
    {
        [$f,$r,$b]=$this->operationalBooking(['visitor_type'=>'in_house','stay_id'=>1],[],['visitor_type'=>'in_house']);$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);
        $id=$b->fresh()->sale_id;$this->operate($b,'room_charge',['room_id'=>1]);$this->assertEquals($id,$b->fresh()->sale_id);
        $folios=app(\App\Services\GuestFolio::class);$folio=$folios->summary(Transaction::findOrFail(1));$this->assertEquals(188.75,$folio['due']);
        $result=$folios->settle($this->actor,1,['operation_id'=>(string)Str::uuid(),'version'=>$folio['version'],'amount'=>'188.75','method'=>'cash']);
        $this->assertTrue($result['success']);$this->assertSame(0,app(PoolNativeBilling::class)->balance($b->fresh())['due']);$this->assertSame(1,Transaction::where('source','hms_pool')->count());
        $this->assertSame('paid',app(PoolNativeBilling::class)->status($b->fresh(),app(PoolNativeBilling::class)->balance($b->fresh())));
    }
    public function test_walkin_policy_is_opt_in_and_never_bypasses_the_session_end()
    {
        [$f,$r,$b]=$this->operationalBooking([],['allow_walkins'=>1]);$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));
        [$walkin]=$this->reserve($this->input($f,$r,['operating_date'=>$b->operating_date,'slot'=>$b->starts_at,'adults'=>1,'children'=>0,'walkin'=>1]));
        $this->assertSame(0,DB::table('hms_pool_attendances')->count());$this->operate($walkin,'admit',['adults'=>1,'children'=>0]);$this->assertSame(1,DB::table('hms_pool_attendances')->count());
        DB::table('hms_pool_facilities')->where('id',$f->id)->update(['allow_walkins'=>0]);$this->denied(fn()=>$this->s->quote($this->actor,1,$this->input($f,$r,['operating_date'=>$b->operating_date,'slot'=>$b->starts_at,'walkin'=>1])),422);
        $this->freezePoolTime($b->ends_at);$this->denied(fn()=>$this->operate($b,'admit',['adults'=>1,'children'=>0]),422);
    }
    public function test_reception_receipt_and_action_forms_render_with_scope_and_online_headers()
    {
        [$f,$r,$b]=$this->operationalBooking();$paid=$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);$this->freezePoolTime(\Carbon\Carbon::parse($b->starts_at)->addMinute()->format('Y-m-d H:i:s'));$this->operate($b,'admit',['adults'=>1,'children'=>0]);
        $this->layout=tempnam(sys_get_temp_dir(),'pool-reception-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $request=\Illuminate\Http\Request::create('/hms/pool/reception','GET',['q'=>$b->reference]);$request->setLaravelSession(app('session.store'));$request->setUserResolver(fn()=>$this->actor);app()->instance('request',$request);
        $c=new \Modules\Hms\Http\Controllers\PoolController();$reception=app(PoolReception::class);$op=DB::table('hms_pool_operations')->where('action','collect')->first();
        $responses=['pool-reception'=>$c->reception($request,$this->s,$reception),'pool-show'=>$c->show($request,$this->s,$b->id),'pool-receipt'=>$c->receipt($request,$reception,$b->id,$op->id)];
        foreach($responses as $name=>$response){$html=$response->getContent();$this->assertStringContainsString('tw-rounded-full',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
            if(getenv('HMS_BROWSER_FIXTURES')==='1'){$dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);$html=str_replace([asset('js/hms-pool.js'),asset('css/hms-pool.css')],['/js/hms-pool.js','/css/hms-pool.css'],$html);file_put_contents($dir.'/'.$name.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-bg-gray-100">'.$html.'</body></html>');}
        }
        $this->assertStringContainsString('Record actual exit',$responses['pool-show']->getContent());$this->assertStringContainsString($paid['payment_ref'],$responses['pool-receipt']->getContent());
        $this->assertSame(['POST'],app('router')->getRoutes()->getByName('hms.pool.operate')->methods());
        $this->actor->revokePermissionTo('hms.pool_view');$this->denied(fn()=>$c->receipt($request,$reception,$b->id,$op->id),403);
    }
    public function test_mysql_concurrent_payment_and_duplicate_admission_are_serialized()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('Run HMS_POOL_MYSQL=1 for real two-process reception contention.');
        [$f,$r,$b]=$this->operationalBooking(['adults'=>1,'children'=>0]);
        foreach(['collect','admit'] as $action){
            // Child clocks use real UTC: move only this isolated fixture's session around now.
            if($action==='admit'){
                $opDate=\Carbon\CarbonImmutable::now($this->s->timezone(1))->toDateString();
                $testClock=\Carbon\CarbonImmutable::parse($opDate.' 09:01:00',$this->s->timezone(1))->utc()->format('Y-m-d H:i:s');$this->freezePoolTime($testClock);
                Booking::whereKey($b->id)->update(['operating_date'=>$opDate,'starts_at'=>\Carbon\CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s'),'ends_at'=>\Carbon\CarbonImmutable::now('UTC')->addHour()->format('Y-m-d H:i:s'),'buffered_end'=>\Carbon\CarbonImmutable::now('UTC')->addHours(2)->format('Y-m-d H:i:s')]);
                $this->ensureOpeningFixture($f,$opDate);
            }
            $version=$b->fresh()->version;$amount=$b->total;$processes=[];DB::beginTransaction();\App\Business::whereKey(1)->lockForUpdate()->firstOrFail();
            try{
                foreach([1,2] as $n){$pipes=[];$process=proc_open([PHP_BINARY,base_path('tests/Support/pool-reservation-worker.php'),$this->mysqlDatabase],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());$this->assertIsResource($process);
                    $payload=['worker_mode'=>'operate','booking_id'=>$b->id,'action'=>$action,'operation_id'=>(string)Str::uuid(),'version'=>$version,'reason'=>'Concurrent reception test','adults'=>1,'children'=>0,'amount'=>$amount,'method'=>'cash','worker_now'=>$action==='admit'?$testClock:null];
                    fwrite($pipes[0],json_encode($payload));fclose($pipes[0]);stream_set_timeout($pipes[1],30);$this->assertSame("READY\n",fgets($pipes[1]));$processes[]=[$process,$pipes];}
                DB::commit();$outcomes=[];foreach($processes as [$process,$pipes]){$outcomes[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$this->assertSame(0,proc_close($process),$error);}$processes=[];sort($outcomes);$this->assertSame(['409','ok'],$outcomes);
            }finally{if(DB::transactionLevel())DB::rollBack();foreach($processes as [$process,$pipes]){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}}
        }
        $this->assertSame(1,TransactionPayment::count());$this->assertSame(1,DB::table('hms_pool_attendances')->count());$this->assertSame(1,app(PoolReception::class)->present(app(PoolReception::class)->attendance($f->id)));
    }
    public function test_accounting_sale_mapping_and_credit_refund_reversals_reconcile_exactly()
    {
        \Illuminate\Support\Facades\Schema::table('business_locations',fn($t)=>$t->text('accounting_default_map')->nullable());
        \Illuminate\Support\Facades\Schema::create('accounting_accounts',function($t){$t->id();$t->integer('business_id');});DB::table('accounting_accounts')->insert([['id'=>1,'business_id'=>1],['id'=>2,'business_id'=>1],['id'=>3,'business_id'=>1]]);
        \Illuminate\Support\Facades\Schema::create('accounting_accounts_transactions',function($t){$t->id();$t->integer('accounting_account_id');$t->integer('transaction_id')->nullable();$t->integer('transaction_payment_id')->nullable();$t->decimal('amount',22,4);$t->string('type');$t->string('sub_type');$t->string('map_type');$t->integer('created_by');$t->dateTime('operation_date');$t->timestamps();});
        DB::table('business_locations')->where('id',1)->update(['accounting_default_map'=>json_encode(['sale'=>['deposit_to'=>1,'payment_account'=>2],'sell_payment'=>['deposit_to'=>3,'payment_account'=>1]])]);
        [$f,$r,$b]=$this->operationalBooking();$paid=$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);
        $this->assertSame(4,DB::table('accounting_accounts_transactions')->count());$this->operate($b,'cancel',['disposition'=>'full_credit']);
        $this->assertSame(6,DB::table('accounting_accounts_transactions')->count());$this->operate($b,'refund',['original_payment_id'=>$paid['payment_id'],'amount'=>'100','method'=>'cash']);
        $this->assertSame(8,DB::table('accounting_accounts_transactions')->count());
        foreach([1,2,3] as $account){$rows=DB::table('accounting_accounts_transactions')->where('accounting_account_id',$account)->get();$this->assertSame(0,$rows->sum(fn($row)=>($row->type==='debit'?1:-1)*PoolNativeBilling::units($row->amount)));}
    }
    public function test_cancellation_reschedule_and_refund_forms_and_refund_receipt_render()
    {
        [$f,$r,$b]=$this->operationalBooking();$paid=$this->operate($b,'collect',['amount'=>'100','method'=>'cash']);
        $this->layout=tempnam(sys_get_temp_dir(),'pool-actions-layout-');file_put_contents($this->layout,"@yield('content')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $request=\Illuminate\Http\Request::create('/hms/pool','GET');$request->setLaravelSession(app('session.store'));$request->setUserResolver(fn()=>$this->actor);app()->instance('request',$request);$c=new \Modules\Hms\Http\Controllers\PoolController();
        $html=$c->show($request,$this->s,$b->id)->getContent();$this->assertStringContainsString('Cancel reservation',$html);$this->assertStringContainsString('Reschedule reservation',$html);
        $this->operate($b,'cancel',['disposition'=>'full_credit']);$html=$c->show($request,$this->s,$b->id)->getContent();$this->assertStringContainsString('Approve &amp; issue refund',$html);
        $this->operate($b,'refund',['original_payment_id'=>$paid['payment_id'],'amount'=>'10','method'=>'cash']);$op=DB::table('hms_pool_operations')->where('action','refund')->first();
        $html=$c->receipt($request,app(PoolReception::class),$b->id,$op->id)->getContent();$this->assertStringContainsString('Refund receipt',$html);$this->assertStringContainsString('Original payment',$html);
    }
}
