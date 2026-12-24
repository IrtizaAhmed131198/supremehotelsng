<?php
namespace Tests\Support;

use App\{Transaction,TransactionPayment};
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hms\Services\{PhotographyWorkflow,PhotographyBilling,PhotographyPermits};
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

trait PhotographyPermitCases
{
    private function permitBooking(array $venue=[],array $input=[],bool $free=false)
    {
        foreach(array_merge(array_values(PhotographyWorkflow::PERMISSIONS),['hms.photography_verify','sell.create','sell.payments']) as $permission){
            \Spatie\Permission\Models\Permission::findOrCreate($permission,'web');$this->actor->givePermissionTo($permission);
        }
        $v=$this->venue($venue+['service_variation_id'=>1]);$this->rate($v,$free ? ['visitor_type'=>'in_house'] : []);
        if($free)$this->exemption($v);
        [$b]=$this->reserve($this->input($v,$input+($free ? ['visitor_type'=>'in_house','stay_id'=>1] : [])));
        return [$v,$b];
    }
    private function photoAction($b,$action,array $input=[])
    {
        return app(PhotographyWorkflow::class)->run($this->actor,1,$b->id,$input+['action'=>$action,'operation_id'=>(string)Str::uuid(),'version'=>$b->fresh()->version,'reason'=>'Test Photography operation']);
    }
    private function photoPay($b,$amount=null,array $input=[]){return $this->photoAction($b,'collect',$input+['amount'=>$amount ?? $b->total,'method'=>'cash','account_id'=>1]);}
    public function test_photo_approval_blocks_collection_and_rejection_releases_capacity()
    {
        [$v,$b]=$this->permitBooking(['state'=>'restricted','exclusive'=>1]);
        $this->denied(fn()=>$this->photoPay($b));$this->denied(fn()=>$this->photoAction($b,'issue'));
        $this->photoAction($b,'reject');$this->assertSame('rejected',$b->fresh()->status);
        $this->assertSame(0,app(PhotographyBilling::class)->balance($b->fresh())['due']);$this->assertSame('void_quote',$b->fresh()->payment_status);
        $this->assertSame(10,$this->service->availability($v,$b->starts_at,$b->ends_at)['remaining']);
        $this->assertSame(1,Transaction::count());$this->denied(fn()=>$this->photoAction($b,'approve'));
        [$v2,$b2]=$this->permitBooking(['state'=>'restricted']);$this->photoAction($b2,'approve');
        $this->assertSame('reserved',$b2->fresh()->status);$this->assertEquals($this->actor->id,$b2->fresh()->approved_by);
        $this->assertNotNull($b2->fresh()->approved_at);$this->photoPay($b2);$this->assertSame('paid',$b2->fresh()->payment_status);
    }
    public function test_photo_partial_payment_receipt_and_full_payment_only_permit_policy()
    {
        [$v,$b]=$this->permitBooking();$result=$this->photoPay($b,'50');
        $this->assertArrayHasKey('payment_id',$result);$this->assertSame('partial',$b->fresh()->payment_status);
        $this->assertSame(1001500,app(PhotographyBilling::class)->balance($b->fresh())['due']);
        $this->denied(fn()=>$this->photoAction($b,'issue'));$this->assertSame(0,Permit::count());
        $this->photoPay($b,'100.1500');$permit=$this->photoAction($b,'issue');
        $this->assertSame(1,Permit::count());$this->assertSame('active',$permit['permit_state']);
        $this->assertSame('fully_paid',Permit::first()->snapshot['payment_clearance']);
        $this->assertSame(1,Transaction::where('source','hms_photography')->count());$this->assertSame(2,TransactionPayment::count());
        $this->assertSame(2,DB::table('account_transactions')->count());
        $this->assertEquals(150.15,$b->fresh()->total);$this->denied(fn()=>$this->photoAction($b,'issue'));
    }
    public function test_photo_native_sale_lines_tax_and_payment_account_reconcile()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);
        $sale=Transaction::findOrFail($b->fresh()->sale_id);$this->assertEquals(150.15,$sale->final_total);
        $this->assertEquals(150.15,$sale->total_before_tax);$this->assertEquals(0,$sale->tax_amount);
        $line=$sale->sell_lines->first();$this->assertEquals(136.5,$line->unit_price);$this->assertEquals(150.15,$line->unit_price_inc_tax);$this->assertEquals(13.65,$line->item_tax);
        $native=app(\App\Utils\ProductUtil::class)->calculateInvoiceTotal([['quantity'=>1,'unit_price_inc_tax'=>$line->unit_price_inc_tax]],null,null,false);
        $this->assertEquals($native['total_before_tax'],$sale->total_before_tax);$this->assertEquals($native['tax'],$sale->tax_amount);$this->assertEquals($native['final_total'],$sale->final_total);
        $this->assertSame('paid',$sale->payment_status);$this->assertEquals(1,TransactionPayment::first()->payment_for);
        $this->assertEquals(150.15,DB::table('account_transactions')->sum('amount'));
    }
    public function test_photo_operation_retries_reject_changed_payloads_and_stale_versions()
    {
        [$v,$b]=$this->permitBooking();$payload=['action'=>'collect','operation_id'=>(string)Str::uuid(),'version'=>1,'reason'=>'Payment retry','amount'=>'50','method'=>'cash'];
        $s=app(PhotographyWorkflow::class);$one=$s->run($this->actor,1,$b->id,$payload);$two=$s->run($this->actor,1,$b->id,$payload);
        $this->assertEquals($one,$two);$this->assertSame(1,TransactionPayment::count());
        $this->denied(fn()=>$s->run($this->actor,1,$b->id,array_replace($payload,['amount'=>'51'])),409);
        $this->denied(fn()=>$s->run($this->actor,1,$b->id,array_replace($payload,['operation_id'=>(string)Str::uuid()])),409);
        $this->assertSame(1,DB::table('hms_photography_operations')->count());
    }
    public function test_photo_failed_method_account_and_overpayment_roll_back_billing()
    {
        [$v,$b]=$this->permitBooking();$this->denied(fn()=>$this->photoPay($b,'151'));$this->denied(fn()=>$this->photoPay($b,null,['method'=>'fake']));
        $this->missing(fn()=>$this->photoPay($b,null,['account_id'=>999]));
        $this->assertSame(0,Transaction::where('source','hms_photography')->count());$this->assertNull($b->fresh()->sale_id);
        $this->assertSame(0,TransactionPayment::count());$this->assertSame(0,DB::table('hms_photography_operations')->count());
    }
    public function test_photo_native_listener_failure_rolls_back_payment_sale_and_audit()
    {
        [$v,$b]=$this->permitBooking();app('events')->listen(\App\Events\TransactionPaymentAdded::class,function(){throw new \RuntimeException('fixture event failure');});
        try{$this->photoPay($b);$this->fail('Expected listener failure');}catch(\RuntimeException $e){$this->assertSame('fixture event failure',$e->getMessage());}
        $this->assertNull($b->fresh()->sale_id);$this->assertSame(0,TransactionPayment::count());
        $this->assertSame(0,DB::table('account_transactions')->count());$this->assertSame(0,DB::table('hms_photography_operations')->count());
    }
    public function test_photo_full_guest_exemption_requires_recorded_authorised_approval()
    {
        [$v,$b]=$this->permitBooking([],[],true);$this->denied(fn()=>$this->photoAction($b,'issue'));
        $this->actor->revokePermissionTo('hms.photography_waiver_approve');$this->denied(fn()=>$this->photoAction($b,'approve_exemption'),403);
        $this->actor->givePermissionTo('hms.photography_waiver_approve');$this->photoAction($b,'approve_exemption');$this->photoAction($b,'issue');
        $this->assertEquals($this->actor->id,$b->fresh()->exemption_approved_by);$this->assertSame('approved_full_exemption',Permit::first()->snapshot['payment_clearance']);
        $this->assertSame(0,Transaction::where('source','hms_photography')->count());$this->assertSame(0,TransactionPayment::count());
        DB::table('transactions')->where('id',1)->update(['check_out'=>'2026-12-20 09:00:00']);
        $this->assertSame('Suspended',app(PhotographyPermits::class)->verify($this->actor,1,Permit::first()->reference)['status']);
    }
    public function test_photo_approval_required_partial_waiver_needs_waiver_permission()
    {
        [$v,$b]=$this->permitBooking();$guest=$this->rate($v,['visitor_type'=>'in_house']);$this->exemption($v,['waiver_percent'=>'50','approval_required'=>1]);
        [$b2]=$this->reserve($this->input($v,['visitor_type'=>'in_house','stay_id'=>1]));
        $this->actor->revokePermissionTo('hms.photography_waiver_approve');$this->denied(fn()=>$this->photoAction($b2,'approve'),403);
        $this->assertSame('pending_approval',$b2->fresh()->status);
        $this->actor->givePermissionTo('hms.photography_waiver_approve');$this->photoAction($b2,'approve');$this->photoPay($b2);$this->photoAction($b2,'issue');
        $this->assertNotNull($b2->fresh()->exemption_approved_at);$this->assertSame('fully_paid',Permit::first()->snapshot['payment_clearance']);
    }
    public function test_photo_permit_boundaries_suspension_resume_and_terminal_revocation()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$issued=$this->photoAction($b,'issue');$s=app(PhotographyPermits::class);
        $this->assertSame('Not Yet Valid',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        Clock::setTestNow(Clock::parse($b->starts_at,'UTC'));$this->assertSame('Valid',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        $this->photoAction($b,'suspend');$this->assertSame('Suspended',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        $this->photoAction($b,'resume');$this->assertSame('Valid',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        Clock::setTestNow(Clock::parse($b->ends_at,'UTC'));$this->assertSame('Expired',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        $this->photoAction($b,'revoke');$this->assertSame('Revoked',$s->verify($this->actor,1,$issued['permit_reference'])['status']);
        $this->denied(fn()=>$this->photoAction($b,'resume'));$this->denied(fn()=>$this->photoAction($b,'issue'));
    }
    public function test_photo_current_prohibited_venue_is_never_bypassed_by_payment()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$c=$v->config;$c['state']='prohibited';$v->config=$c;$v->save();
        $this->denied(fn()=>$this->photoAction($b,'issue'));$this->assertSame(0,Permit::count());
        $c['state']='allowed';$v->config=$c;$v->save();$this->photoAction($b,'issue');$c['state']='prohibited';$v->config=$c;$v->save();
        $this->assertSame('Suspended',app(PhotographyPermits::class)->verify($this->actor,1,Permit::first()->reference)['status']);
    }
    public function test_photo_security_verification_needs_no_customer_access_and_redacts_finance()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$this->photoAction($b,'issue');$p=Permit::first();
        $this->actor->revokePermissionTo(['customer.view','hms.photography_view','hms.photography_collect']);
        $result=app(PhotographyPermits::class)->verify($this->actor,1,strtolower($p->reference));
        $this->assertSame('Not Yet Valid',$result['status']);
        foreach(['contact_id','contact','payment_clearance','total','approved_by','sale_id','payment_id'] as $key)$this->assertArrayNotHasKey($key,$result);
        $this->assertStringNotContainsString('Test Guest',json_encode($result));
        $this->denied(fn()=>app(PhotographyPermits::class)->verify($this->actor,2,$p->reference),403);
        $this->actor->revokePermissionTo('access_all_locations');$this->denied(fn()=>app(PhotographyPermits::class)->verify($this->actor,1,$p->reference),404);
    }
    public function test_photo_financial_mutation_guards_and_ordinary_sale_compatibility()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$sale=Transaction::findOrFail($b->fresh()->sale_id);
        $this->denied(function()use($sale){$sale->final_total=1;$sale->save();});
        $this->denied(fn()=>TransactionPayment::first()->delete());$this->denied(fn()=>$sale->sell_lines->first()->delete());
        $this->denied(fn()=>Transaction::create(['business_id'=>1,'location_id'=>1,'contact_id'=>1,'type'=>'sell_return','status'=>'final','return_parent_id'=>$sale->id]));
        $stay=Transaction::findOrFail(1);$stay->ref_no='STAY-UPDATED';$stay->save();$this->assertSame('STAY-UPDATED',$stay->fresh()->ref_no);
    }
    public function test_photo_native_permissions_and_missing_service_setup_are_enforced()
    {
        [$v,$b]=$this->permitBooking();$this->actor->revokePermissionTo('sell.payments');$this->denied(fn()=>$this->photoPay($b),403);$this->assertNull($b->fresh()->sale_id);
        $this->actor->givePermissionTo('sell.payments');$v->service_variation_id=null;$v->save();$this->denied(fn()=>$this->photoPay($b));
        $this->assertSame(0,TransactionPayment::count());$this->actor->revokePermissionTo('hms.photography_collect');$this->denied(fn()=>$this->photoPay($b),403);
    }
    private function capturePermitFixture($name,$html)
    {
        if(getenv('HMS_BROWSER_FIXTURES')!=='1')return;$dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);
        foreach(['css/hms-photography.css','js/hms-photography-print.js'] as $asset)$html=str_replace(asset($asset),'/'.$asset,$html);
        file_put_contents($dir.'/photo-'.$name.'.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"></head><body class="tw-bg-gray-100">'.$html.'</body></html>');
    }
    public function test_photo_real_payment_permit_verification_views_and_receipt_scope()
    {
        [$v,$b]=$this->permitBooking(['state'=>'restricted']);$this->layout=tempnam(sys_get_temp_dir(),'photo-operations-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $main=new \Modules\Hms\Http\Controllers\PhotographyController();$ops=new \Modules\Hms\Http\Controllers\PhotographyOperationsController();
        $this->capturePermitFixture('approval',$main->show($this->request(),$this->service,$b->id)->getContent());
        $this->photoAction($b,'approve');$id=(string)Str::uuid();$this->photoPay($b,null,['operation_id'=>$id]);$this->photoAction($b,'issue');$p=Permit::first();
        $responses=['paid'=>$main->show($this->request(),$this->service,$b->id),'receipt'=>$ops->receipt($this->request(),$this->service,$b->id,$id),
            'permit'=>$ops->permit($this->request(),$this->service,$b->id),'permits'=>$ops->permits($this->request(),$this->service),
            'verify'=>$ops->verify($this->request(['reference'=>$p->reference]),app(PhotographyPermits::class))];
        foreach($responses as $name=>$response){$html=$response->getContent();$this->assertStringContainsString('tw-rounded-full',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));$this->capturePermitFixture($name,$html);}
        $this->assertStringContainsString('Not Yet Valid',$responses['verify']->getContent());$this->assertStringNotContainsString('Test Guest',$responses['verify']->getContent());
        $this->denied(fn()=>$ops->receipt($this->request(),$this->service,$b->id,(string)Str::uuid()),404);
        $this->assertSame(['POST'],app('router')->getRoutes()->getByName('hms.photography.operate')->methods());
        $this->assertContains('auth',app('router')->getRoutes()->getByName('hms.photography.verify')->gatherMiddleware());
        $this->actor->revokePermissionTo(['customer.view','hms.photography_view']);
        $security=$ops->verify($this->request(['reference'=>$p->reference]),app(PhotographyPermits::class));
        $this->assertSame(200,$security->getStatusCode());$this->assertStringNotContainsString('Test Guest',$security->getContent());
        $this->denied(fn()=>$ops->permit($this->request(),$this->service,$b->id),403);
    }
    private function racePhotography($b,array $payloads): array
    {
        $processes=[];
        try{
            DB::beginTransaction();\App\Business::whereKey(1)->lockForUpdate()->firstOrFail();
            foreach($payloads as $payload){
                $process=proc_open([PHP_BINARY,base_path('tests/Support/photography-reservation-worker.php'),$this->mysqlDatabase],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());
                fwrite($pipes[0],json_encode($payload+['worker_mode'=>'operate','booking_id'=>$b->id]));fclose($pipes[0]);stream_set_timeout($pipes[1],20);
                $this->assertSame("READY\n",fgets($pipes[1]));$processes[]=[$process,$pipes];
            }
            DB::commit();$results=[];
            foreach($processes as [$process,$pipes]){$results[]=trim(stream_get_contents($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$this->assertSame(0,proc_close($process),$error);}
            $processes=[];sort($results);return $results;
        }finally{if(DB::transactionLevel())DB::rollBack();foreach($processes as [$process,$pipes]){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}}
    }
    public function test_photo_mysql_same_payment_retry_posts_once_and_competing_payments_cannot_overcollect()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('Use HMS_PHOTO_MYSQL=1 for real payment contention.');
        [$v,$b]=$this->permitBooking();$payload=['action'=>'collect','operation_id'=>(string)Str::uuid(),'version'=>1,'reason'=>'Concurrent payment','method'=>'cash','amount'=>'150.1500'];
        $this->assertSame(['ok','ok'],$this->racePhotography($b,[$payload,$payload]));
        $this->assertSame(1,TransactionPayment::count());$this->assertSame(1,DB::table('hms_photography_operations')->count());
        [$v2,$b2]=$this->permitBooking();$p2=$payload;$p2['operation_id']=(string)Str::uuid();$p3=$p2;$p3['operation_id']=(string)Str::uuid();
        $this->assertSame(['409','ok'],$this->racePhotography($b2,[$p2,$p3]));$this->assertSame(2,TransactionPayment::count());
        $this->assertSame(0,app(PhotographyBilling::class)->balance($b2->fresh())['due']);
    }
    public function test_photo_mysql_simultaneous_permit_issue_creates_one_unique_permit()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('Use HMS_PHOTO_MYSQL=1 for real permit contention.');
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$p=['action'=>'issue','operation_id'=>(string)Str::uuid(),'version'=>$b->fresh()->version,'reason'=>'Concurrent permit'];$other=$p;$other['operation_id']=(string)Str::uuid();
        $this->assertSame(['409','ok'],$this->racePhotography($b,[$p,$other]));$this->assertSame(1,Permit::count());
    }
}
