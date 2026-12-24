<?php
namespace Tests\Support;
use App\{Transaction,TransactionPayment};
use Carbon\CarbonImmutable as Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Hms\Services\{PhotographyAmendments,PhotographyBilling,PhotographyContract,PhotographyIncidents,PhotographyReports};
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

trait PhotographyCompletionCases
{
    private function completionPermissions(): void
    {
        foreach(['access_sell_return','hms.photography_incidents','hms.photography_incident_resolve','hms.photography_reports','hms.photography_financial_reports','hms.photography_export'] as $p){\Spatie\Permission\Models\Permission::findOrCreate($p,'web');$this->actor->givePermissionTo($p);}
    }
    private function photoClock($utc): void {Clock::setTestNow(Clock::parse($utc,'UTC'));\Carbon\Carbon::setTestNow(Clock::parse($utc,'UTC'));}
    private function activePhoto(array $venue=[],bool $free=false): array
    {
        [$v,$b]=$this->permitBooking($venue,[],$free);$this->completionPermissions();
        if($free)$this->photoAction($b,'approve_exemption');else $this->photoPay($b);
        $this->photoAction($b,'issue');$this->photoClock($b->starts_at);
        return [$v,$b];
    }
    private function enterPhoto($b,array $input=[]){return $this->photoAction($b,'check_in',$input+['people'=>2,'crew'=>1,'equipment'=>[['name'=>'Tripod','quantity'=>1]]]);}
    private function amendment($b,$kind,$start,$end,array $extra=[])
    {
        $input=['kind'=>$kind,'starts_at'=>$start,'ends_at'=>$end];$q=app(PhotographyAmendments::class)->quote($this->actor,1,$b->fresh(),$input);
        return [$q,$this->photoAction($b,$kind,$extra+['starts_at'=>$start,'ends_at'=>$end,'quote_token'=>$q['token'],'method'=>'cash','account_id'=>1])];
    }
    public function test_photo_session_requires_valid_permit_and_actual_limits_without_reentry()
    {
        [$v,$b]=$this->activePhoto();$this->denied(fn()=>$this->enterPhoto($b,['people'=>3]));$this->denied(fn()=>$this->enterPhoto($b,['equipment'=>[['name'=>'Tripod','quantity'=>3]]]));
        $result=$this->enterPhoto($b);$this->assertArrayHasKey('session_id',$result);$this->assertSame('in_progress',$b->fresh()->status);
        $this->denied(fn()=>$this->enterPhoto($b));$this->assertSame(1,DB::table('hms_photography_sessions')->count());
        $this->assertSame('Valid',app(\Modules\Hms\Services\PhotographyPermits::class)->verify($this->actor,1,Permit::first()->reference)['status']);
    }
    public function test_photo_overdue_holds_capacity_and_exit_creates_exact_unbilled_overtime()
    {
        [$v,$b]=$this->activePhoto(['exclusive'=>1]);$this->enterPhoto($b);$this->photoClock(Clock::parse($b->ends_at,'UTC')->addMinutes(15));
        $this->denied(fn()=>$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-21T11:30','ends_at'=>'2026-12-21T12:30'])));
        $exit=$this->photoAction($b,'check_out');$this->assertSame('19.2500',$exit['overtime']);$this->assertSame('completed',$b->fresh()->status);
        $this->assertNotNull(DB::table('hms_photography_sessions')->value('ended_at'));$this->assertSame(192500,app(PhotographyBilling::class)->balance($b->fresh())['due']);
        $this->assertSame(1,Transaction::where('source','hms_photography')->count());
        $q=$this->service->quote($this->actor,1,$this->input($v,['starts_at'=>'2026-12-21T11:30','ends_at'=>'2026-12-21T12:30']));$this->assertSame(10,$q['availability'][$v->id]['remaining']);
        $this->photoAction($b,'collect',['fee_id'=>$exit['overtime_fee_id'],'amount'=>'19.25','method'=>'cash','account_id'=>1]);
        $this->assertSame(0,app(PhotographyBilling::class)->balance($b->fresh())['due']);$this->assertSame(2,Transaction::where('source','hms_photography')->count());$this->denied(fn()=>$this->photoAction($b,'check_out'));
    }
    public function test_photo_guest_waiver_never_waives_overtime_and_missing_service_does_not_block_exit()
    {
        [$v,$b]=$this->activePhoto([],true);$this->enterPhoto($b);$this->photoClock(Clock::parse($b->ends_at,'UTC')->addMinutes(15));
        $v->service_variation_id=null;$v->save();$result=$this->photoAction($b,'check_out');$this->assertSame('19.2500',$result['overtime']);
        $this->assertSame(0,Transaction::where('source','hms_photography')->count());$this->assertSame('completed',$b->fresh()->status);
        $this->denied(fn()=>$this->photoAction($b,'collect',['fee_id'=>$result['overtime_fee_id'],'amount'=>'19.25','method'=>'cash']));
        $this->assertNotNull(DB::table('hms_photography_sessions')->value('ended_at'));
    }
    public function test_photo_exit_remains_available_after_inactive_location_and_revoked_permit()
    {
        [$v,$b]=$this->activePhoto();$this->enterPhoto($b);$this->photoAction($b,'revoke');DB::table('business_locations')->where('id',1)->update(['is_active'=>0]);
        $this->photoAction($b,'check_out');$this->assertSame('completed',$b->fresh()->status);
    }
    public function test_photo_grace_and_fractional_minutes_are_not_rounded_to_hours()
    {
        [$v,$b]=$this->activePhoto();$this->enterPhoto($b);$this->photoClock(Clock::parse($b->ends_at,'UTC')->addMinutes(5));$result=$this->photoAction($b,'check_out');$this->assertSame('0.0000',$result['overtime']);
        $this->photoClock('2026-12-20 03:00:00');[$v2,$b2]=$this->activePhoto();$this->enterPhoto($b2);$this->photoClock(Clock::parse($b2->ends_at,'UTC')->addMinutes(5)->addSeconds(30));
        $r=$this->photoAction($b2,'check_out');$this->assertSame('0.9625',$r['overtime']);
    }
    public function test_photo_full_cancellation_credit_and_partial_original_receipt_refunds()
    {
        [$v,$b]=$this->permitBooking();$this->completionPermissions();$this->photoPay($b);$this->photoAction($b,'issue');$original=TransactionPayment::first();
        $this->photoAction($b,'cancel');$m=app(PhotographyBilling::class)->balance($b->fresh());$this->assertSame(1501500,$m['refund_due']);$this->assertSame(1501500,$m['credited']);$this->assertSame(0,$m['due']);
        $this->assertSame('cancelled',$b->fresh()->status);$this->assertSame('revoked',Permit::first()->state);
        $dashboard=app(\Modules\Hms\Services\PhotographyDashboard::class)->billed(collect([$b->fresh()]),1);
        $this->assertSame(0,$dashboard[1]['units']); // Credit removes billed revenue before cash is refunded.
        $one=$this->photoAction($b,'refund',['original_payment_id'=>$original->id,'amount'=>'50']);$this->assertTrue($one['refund']);
        $this->photoAction($b,'refund',['original_payment_id'=>$original->id,'amount'=>'100.15']);$m=app(PhotographyBilling::class)->balance($b->fresh());
        $this->assertSame(0,$m['refund_due']);$this->assertSame(1501500,$m['refunded']);$this->assertSame('refunded',$m['status']);
        $this->assertSame(2,TransactionPayment::where('parent_id',$original->id)->count());$this->assertSame(2,DB::table('account_transactions')->where('type','debit')->count());
        $this->denied(fn()=>$this->photoAction($b,'refund',['original_payment_id'=>$original->id,'amount'=>'0.01']));
    }
    public function test_photo_cancellation_after_scheduled_start_is_blocked_and_unbilled_cancel_posts_nothing()
    {
        [$v,$b]=$this->activePhoto();$this->denied(fn()=>$this->photoAction($b,'cancel'));
        $this->photoClock('2026-12-20 03:00:00');[$v2,$b2]=$this->permitBooking();$this->photoAction($b2,'cancel');
        $this->assertSame(0,app(PhotographyBilling::class)->balance($b2->fresh())['due']);$this->assertNull($b2->fresh()->sale_id);
    }
    public function test_photo_extension_collects_difference_preserves_original_contract_and_updates_permit()
    {
        [$v,$b]=$this->activePhoto();$this->enterPhoto($b);$original=$b->snapshot;$originalSale=$b->sale_id;
        $this->rate($v,['mode'=>'hourly','price'=>'200','priority'=>10]);
        [$q,$result]=$this->amendment($b,'extend','2026-12-21T10:00','2026-12-21T12:00');
        $this->assertSame('346.5000',$q['difference']);$this->assertArrayHasKey('payment_id',$result);$this->assertEquals($original,$b->fresh()->snapshot);
        $this->assertSame('2026-12-21 07:00:00',$b->fresh()->ends_at);$this->assertEquals(496.65,$b->fresh()->current_total);
        $this->assertSame(0,app(PhotographyBilling::class)->balance($b->fresh())['due']);$this->assertSame($b->fresh()->ends_at,Permit::first()->snapshot['ends_at']);
        $this->assertSame(1,DB::table('hms_photography_amendments')->count());$this->assertSame(1,DB::table('hms_photography_fees')->count());
    }
    public function test_photo_reschedule_retains_price_floor_and_failed_amendment_rolls_back()
    {
        [$v,$b]=$this->permitBooking();$this->photoPay($b);$this->photoAction($b,'issue');$this->rate($v,['price'=>'10','priority'=>10]);
        [$q]=$this->amendment($b,'reschedule','2026-12-22T10:00','2026-12-22T11:00');$this->assertSame('0.0000',$q['difference']);
        $this->assertSame('46.2000',$q['new_quote']);$this->assertSame('150.1500',$q['agreed_total']);$this->assertSame('2026-12-22',$b->fresh()->operating_date);
        $this->rate($v,['price'=>'1000','priority'=>20]);$input=['kind'=>'extend','starts_at'=>'2026-12-22T10:00','ends_at'=>'2026-12-22T12:00'];$quote=app(PhotographyAmendments::class)->quote($this->actor,1,$b->fresh(),$input);
        $this->denied(fn()=>$this->photoAction($b,'extend',['starts_at'=>$input['starts_at'],'ends_at'=>$input['ends_at'],'quote_token'=>$quote['token'],'method'=>'fake']));
        $this->assertSame('2026-12-22 06:00:00',$b->fresh()->ends_at);$this->assertSame(0,DB::table('hms_photography_fees')->count());$this->assertSame(1,TransactionPayment::count());
    }
    public function test_photo_stale_amendment_and_conflicting_slots_are_rejected()
    {
        [$v,$b]=$this->permitBooking(['exclusive'=>1]);$input=['kind'=>'extend','starts_at'=>'2026-12-21T10:00','ends_at'=>'2026-12-21T12:00'];$q=app(PhotographyAmendments::class)->quote($this->actor,1,$b,$input);
        DB::table('tax_rates')->where('id',1)->update(['amount'=>20]);$this->denied(fn()=>$this->photoAction($b,'extend',['starts_at'=>$input['starts_at'],'ends_at'=>$input['ends_at'],'quote_token'=>$q['token']]),409);
        $this->reserve($this->input($v,['starts_at'=>'2026-12-21T11:15','ends_at'=>'2026-12-21T12:15']));$this->denied(fn()=>app(PhotographyAmendments::class)->quote($this->actor,1,$b,$input));
    }
    public function test_photo_incidents_support_unknown_bookings_retry_privacy_and_resolution()
    {
        [$v,$b]=$this->permitBooking();$this->completionPermissions();$s=app(PhotographyIncidents::class);$input=['venue_id'=>$v->id,'occurred_at'=>'2026-12-20T07:00','category'=>'Unauthorised activity','description'=>'=private evidence fixture','evidence_note'=>'Private desk note','operation_id'=>(string)Str::uuid()];
        $id=$s->save($this->actor,1,$input);$this->assertSame($id,$s->save($this->actor,1,$input));$this->assertSame(1,$s->records($this->actor,1)->count());
        $this->actor->revokePermissionTo('customer.view');$this->assertSame(1,$s->records($this->actor,1)->count());
        $s->resolve($this->actor,1,$id,['version'=>1,'resolution'=>'Supervisor verified the activity stopped.']);$this->assertSame('resolved',$s->records($this->actor,1)->value('state'));
        $this->denied(fn()=>$s->resolve($this->actor,1,$id,['version'=>1,'resolution'=>'Stale']),409);
        $this->actor->revokePermissionTo('hms.photography_incidents');$this->denied(fn()=>$s->records($this->actor,1),403);
    }
    public function test_photo_reports_separate_quotes_native_bills_overtime_and_actual_payment_dates()
    {
        [$v,$b]=$this->activePhoto();$s=app(PhotographyReports::class);$this->enterPhoto($b);$this->photoClock(Clock::parse($b->ends_at,'UTC')->addMinutes(15));$this->photoAction($b,'check_out');
        $f=['report'=>'financial','from'=>'2026-12-21','to'=>'2026-12-21'];$data=$s->data($this->actor,1,$f);$this->assertSame('169.4000',$data['rows'][0][2]);$this->assertSame('150.1500',$data['rows'][0][3]);$this->assertSame('19.2500',$data['rows'][0][8]);
        $payments=$s->data($this->actor,1,['report'=>'payments','from'=>'2026-12-20','to'=>'2026-12-20']);$this->assertCount(1,$payments['rows']);
        $overtime=$s->data($this->actor,1,['report'=>'overtime','from'=>'2026-12-21','to'=>'2026-12-21']);$this->assertCount(1,$overtime['rows']);
        foreach(array_keys(PhotographyReports::TYPES) as $type){$r=$s->data($this->actor,1,['report'=>$type,'from'=>'2026-12-21','to'=>'2026-12-21']);$this->assertNotEmpty($r['headers']);foreach($r['rows'] as $row)$this->assertCount(count($r['headers']),$row);}
        $this->actor->revokePermissionTo('hms.photography_financial_reports');$this->denied(fn()=>$s->data($this->actor,1,$f),403);
        $this->denied(fn()=>$s->data($this->actor,1,['report'=>'bookings','from'=>'2020-01-01','to'=>'2026-01-01']));
    }
    public function test_photo_revenue_uses_native_billed_lines_and_full_credits()
    {
        [$v,$b]=$this->permitBooking();$this->completionPermissions();$this->photoPay($b);$this->photoAction($b,'cancel');$s=app(PhotographyReports::class);
        $data=$s->data($this->actor,1,['report'=>'revenue','from'=>'2026-12-21','to'=>'2026-12-21']);$this->assertSame('150.1500',$data['rows'][0][3]);$this->assertSame('150.1500',$data['rows'][0][4]);$this->assertSame('0.0000',$data['rows'][0][5]);
    }
    public function test_photo_no_show_does_not_invent_an_actual_session_or_refund()
    {
        [$v,$b]=$this->activePhoto();$this->photoClock($b->ends_at);$this->photoAction($b,'no_show');$this->assertSame('no_show',$b->fresh()->status);$this->assertSame(0,DB::table('hms_photography_sessions')->count());
        $this->denied(fn()=>$this->enterPhoto($b));$this->denied(fn()=>$this->photoAction($b,'cancel'));
    }
    public function test_photo_completion_views_exports_and_original_refund_receipt_render()
    {
        [$v,$b]=$this->activePhoto();$this->enterPhoto($b);$this->layout=tempnam(sys_get_temp_dir(),'photo-completion-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));$c=new \Modules\Hms\Http\Controllers\PhotographyCompletionController();
        $report=app(PhotographyReports::class);$f=['report'=>'financial','from'=>'2026-12-21','to'=>'2026-12-21'];
        $responses=['sessions'=>$c->sessions($this->request(),$this->service),'amend'=>$c->amend($this->request(['kind'=>'extend']),app(PhotographyAmendments::class),$b->id),
            'active'=>(new \Modules\Hms\Http\Controllers\PhotographyController())->show($this->request(),$this->service,$b->id),
            'incidents'=>$c->incidents($this->request(),app(PhotographyIncidents::class)),'reports'=>$c->reports($this->request($f),$report)];
        foreach($responses as $name=>$response){$html=$response->getContent();$this->assertStringContainsString('tw-rounded-full',$html);$this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));$this->capturePermitFixture($name,$html);}
        $pdf=$c->export($this->request($f),$report,'pdf');$this->assertStringStartsWith('%PDF-',$pdf->getContent());
        $excel=$c->export($this->request($f),$report,'xlsx');$this->assertStringStartsWith('PK',file_get_contents($excel->getFile()->getPathname()));
        $this->photoClock(Clock::parse($b->ends_at,'UTC')->addMinutes(15));$this->photoAction($b,'check_out');$this->capturePermitFixture('exited',(new \Modules\Hms\Http\Controllers\PhotographyController())->show($this->request(),$this->service,$b->id)->getContent());
        $this->photoClock('2026-12-20 03:00:00');[$v2,$b2]=$this->permitBooking();$this->photoPay($b2);$this->photoAction($b2,'cancel');$p=TransactionPayment::where('transaction_id',$b2->fresh()->sale_id)->first();$op=(string)Str::uuid();$this->photoAction($b2,'refund',['original_payment_id'=>$p->id,'amount'=>$b2->total,'operation_id'=>$op]);
        $receipt=(new \Modules\Hms\Http\Controllers\PhotographyOperationsController())->receipt($this->request(),$this->service,$b2->id,$op);$this->assertStringContainsString('Refund',$receipt->getContent());$this->capturePermitFixture('refund',$receipt->getContent());
    }
    public function test_photo_exact_currency_allocation_handles_large_rates_without_float_loss()
    {
        $this->assertSame(333333333333333333,PhotographyContract::ratio(999999999999999999,1,3));
        $this->assertSame(999999999999999999,PhotographyContract::ratio(999999999999999999,999999999999999999,999999999999999999));
    }
    public function test_photo_multivenue_amendment_allocations_and_full_cancellation_reconcile()
    {
        [$v,$unused]=$this->permitBooking();$this->completionPermissions();$v2=$this->venue(['name'=>'Terrace','service_variation_id'=>1]);$this->rate($v2);
        [$b]=$this->reserve($this->input($v,['venue_ids'=>[$v->id,$v2->id]]));$this->photoPay($b);$this->photoAction($b,'issue');
        $this->rate($v,['priority'=>10,'price'=>'200','mode'=>'hourly']);$this->rate($v2,['priority'=>10,'price'=>'200','mode'=>'hourly']);
        [$q]=$this->amendment($b,'extend','2026-12-21T10:00','2026-12-21T12:00');$this->assertSame('693.0000',$q['difference']);
        $m=app(PhotographyBilling::class)->balance($b->fresh());$this->assertSame(9933000,$m['billed']);$this->assertSame(9933000,$m['paid']);
        $fee=DB::table('hms_photography_fees')->where('booking_id',$b->id)->first();$sale=Transaction::findOrFail($fee->sale_id);$this->assertCount(2,$sale->sell_lines);$this->assertEquals(693,$sale->sell_lines->sum('unit_price_inc_tax'));
        $this->photoAction($b,'cancel');$this->assertSame(9933000,app(PhotographyBilling::class)->balance($b->fresh())['refund_due']);$this->assertSame(2,Transaction::where('source','hms_photography')->where('type','sell_return')->count());
    }
    public function test_photo_reports_export_every_filtered_row_and_keep_evidence_as_excel_text()
    {
        [$v,$b]=$this->permitBooking();$this->completionPermissions();
        for($i=0;$i<50;$i++){$clone=$b->replicate();$clone->creation_key=(string)Str::uuid();$clone->save();$link=(array)DB::table('hms_photography_booking_venues')->where('booking_id',$b->id)->first();unset($link['id']);$link['booking_id']=$clone->id;DB::table('hms_photography_booking_venues')->insert($link);}
        $this->layout=tempnam(sys_get_temp_dir(),'photo-report-pages-');file_put_contents($this->layout,"@yield('content')");app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $c=new \Modules\Hms\Http\Controllers\PhotographyCompletionController();$s=app(PhotographyReports::class);$f=['report'=>'bookings','from'=>'2026-12-21','to'=>'2026-12-21'];
        $page=$c->reports($this->request($f),$s);$this->assertCount(50,$page->getOriginalContent()->getData()['rows']);$this->assertCount(51,$page->getOriginalContent()->getData()['data']['rows']);
        $xlsx=$c->export($this->request($f),$s,'xlsx');$archive=new \PharData($xlsx->getFile()->getPathname());$sheet=simplexml_load_string($archive['xl/worksheets/sheet1.xml']->getContent());$sheet->registerXPathNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$this->assertCount(52,$sheet->xpath('//s:sheetData/s:row'));
        app(PhotographyIncidents::class)->save($this->actor,1,['venue_id'=>$v->id,'occurred_at'=>'2026-12-20T07:00','category'=>'Evidence','description'=>'=1+1','operation_id'=>(string)Str::uuid()]);
        $xlsx=$c->export($this->request(['report'=>'incidents','from'=>'2026-12-20','to'=>'2026-12-20']),$s,'xlsx');$zip=new \PharData($xlsx->getFile()->getPathname());$sheet=simplexml_load_string($zip['xl/worksheets/sheet1.xml']->getContent());$sheet->registerXPathNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$cell=$sheet->xpath('//s:c[@r="G2"]')[0];$strings=simplexml_load_string($zip['xl/sharedStrings.xml']->getContent());$this->assertSame('s',(string)$cell['t']);$this->assertSame('=1+1',(string)$strings->si[(int)$cell->v]->t);
        $this->actor->revokePermissionTo('hms.photography_export');$this->denied(fn()=>$c->export($this->request($f),$s,'pdf'),403);
    }
    public function test_photo_mysql_checkout_and_refund_races_cannot_duplicate_fees_or_money()
    {
        if(!$this->mysqlDatabase)$this->markTestSkipped('Use HMS_PHOTO_MYSQL=1 for actual checkout/refund contention.');
        [$v,$b]=$this->activePhoto();$this->enterPhoto($b);$payload=['action'=>'check_out','version'=>$b->fresh()->version,'reason'=>'Concurrent actual exit','operation_id'=>(string)Str::uuid(),'worker_now'=>'2026-12-21 06:15:00'];$other=$payload;$other['operation_id']=(string)Str::uuid();
        $this->assertSame(['409','ok'],$this->racePhotography($b,[$payload,$other]));$this->assertSame(1,DB::table('hms_photography_fees')->where('booking_id',$b->id)->count());
        $this->photoClock('2026-12-20 03:00:00');[$v2,$b2]=$this->permitBooking();$this->photoPay($b2);$this->photoAction($b2,'cancel');$original=TransactionPayment::where('transaction_id',$b2->fresh()->sale_id)->first();
        $p=['action'=>'refund','version'=>$b2->fresh()->version,'reason'=>'Concurrent refund','operation_id'=>(string)Str::uuid(),'original_payment_id'=>$original->id,'amount'=>$b2->total];$p2=$p;$p2['operation_id']=(string)Str::uuid();
        $this->assertSame(['409','ok'],$this->racePhotography($b2,[$p,$p2]));$this->assertSame(1,TransactionPayment::where('parent_id',$original->id)->count());$this->assertSame(0,app(PhotographyBilling::class)->balance($b2->fresh())['refund_due']);
    }
}
