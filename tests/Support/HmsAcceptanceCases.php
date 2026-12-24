<?php

namespace Tests\Support;

use Illuminate\Support\Facades\{DB,Schema};
use Modules\Hms\Services\{HmsNavigation,HmsReadiness};
use Modules\Hms\Http\Controllers\{HmsController,HmsBookingController,PhotographyController};

trait HmsAcceptanceCases
{
    public function test_pool_and_photography_sidebar_navigation_respects_roles_and_active_page()
    {
        $render=function($name,$path){
            $r=\Illuminate\Http\Request::create($path);$r->setLaravelSession(app('session.store'));
            $r->setUserResolver(fn()=>$this->actor);$r->setRouteResolver(fn()=>app('router')->getRoutes()->getByName($name));app()->instance('request',$r);
            \Menu::create('admin-sidebar-menu',function($menu){});
            app(\Modules\Hms\Http\Controllers\DataController::class)->modifyAdminMenu();
            $html=\Menu::render('admin-sidebar-menu','adminltecustom');
            $dom=new \DOMDocument();@$dom->loadHTML($html);return [$html,new \DOMXPath($dom)];
        };
        [$html,$xpath]=$render('hms.photography.settings','/hms/photography/settings');
        foreach(['index','calendar','create','settings'] as $page)$this->assertStringContainsString(route('hms.photography.'.$page),$html);
        $this->assertStringNotContainsString(route('hms.pool.index'),$html);
        $this->assertStringNotContainsString(route('hms.photography.verify'),$html);
        $selected=$xpath->query('//a[@href="'.route('hms.photography.settings').'"]')->item(0);
        $this->assertStringContainsString('tw-text-primary-700',$selected->getAttribute('class'));
        $top=view('hms::layouts.nav')->render();
        $this->assertStringNotContainsString('dropdown-toggle',$top);
        foreach(['hms.photography_verify','hms.pool_view','hms.pool_reception','hms.pool_settings','hms.housekeeping_view'] as $p)\Spatie\Permission\Models\Permission::findOrCreate($p,'web');
        $this->actor->syncPermissions(['hms.photography_verify']);
        [$html]=$render('hms.photography.verify','/hms/photography/verify');
        $this->assertStringContainsString('Photography & Video',$html);$this->assertStringContainsString(route('hms.photography.verify'),$html);
        foreach(['index','settings','create','reports','sessions'] as $page)$this->assertStringNotContainsString('href="'.route('hms.photography.'.$page).'"',$html);
        $this->actor->syncPermissions(['hms.pool_view']);
        [$html]=$render('hms.pool.calendar','/hms/pool/calendar');
        $this->assertStringContainsString(route('hms.pool.calendar'),$html);
        foreach(['settings','reception','create','reports','safety'] as $page)$this->assertStringNotContainsString(route('hms.pool.'.$page),$html);
        $this->actor->givePermissionTo(['hms.pool_reception','hms.pool_settings','hms.housekeeping_view']);
        [$html,$xpath]=$render('hms.pool.reception','/hms/pool/reception');
        foreach(['reception','settings','safety'] as $page)$this->assertStringContainsString(route('hms.pool.'.$page),$html);
        $this->assertStringContainsString(route('hms.housekeeping.dashboard'),$html);
        $selected=$xpath->query('//a[@href="'.route('hms.pool.reception').'"]')->item(0);
        $this->assertStringContainsString('tw-text-primary-700',$selected->getAttribute('class'));
        $this->actor->syncPermissions([]);[$html]=$render('hms.pool.index','/hms/pool');
        $this->assertStringNotContainsString('Photography & Video',$html);$this->assertStringNotContainsString(route('hms.pool.index'),$html);
    }

    public function test_hms_landing_and_legacy_reads_respect_module_roles()
    {
        $nav=app(HmsNavigation::class);
        $this->assertSame(route('hms.photography.index'),$nav->home($this->actor));
        $this->assertFalse($nav->canReadBookings($this->actor));
        $this->assertSame(route('hms.photography.index'),app(HmsController::class)->index()->getTargetUrl());
        $controller=app(HmsBookingController::class);
        foreach(['index','show','calendar','generateReceipt','print','get_check_in_out'] as $method){
            $this->denied(fn()=>$controller->$method(in_array($method,['index','calendar']) ? $this->request([]) : 1),403);
        }
        $reports=app(\Modules\Hms\Http\Controllers\HmsReportController::class);
        foreach(['index','general_guest_report','general_guest_data','general_guest_pdf','general_guest_excel'] as $method)$this->denied(fn()=>$reports->$method($this->request([])),403);
        foreach(['hms.photography_verify','hms.housekeeping_tasks_own','hms.view_bookings'] as $permission)\Spatie\Permission\Models\Permission::findOrCreate($permission,'web');
        $this->actor->syncPermissions(['hms.photography_verify']);
        $this->assertSame(route('hms.photography.verify'),$nav->home($this->actor));
        $this->actor->syncPermissions(['hms.housekeeping_tasks_own']);
        $this->assertSame(route('hms.housekeeping.tasks.mine'),$nav->home($this->actor));
        $this->actor->syncPermissions(['hms.view_bookings']);
        $this->assertTrue($nav->canReadBookings($this->actor));$nav->authorize($this->actor,1);
        $this->denied(fn()=>$nav->authorize($this->actor,2),403);
        $this->denied(fn()=>$nav->authorize($this->actor,1,'hms.edit_booking'),403);
        $this->actor->syncPermissions([]);$this->assertNull($nav->home($this->actor));
    }

    public function test_final_photo_dashboard_uses_actual_scoped_sessions_and_posted_bills()
    {
        $this->layout=tempnam(sys_get_temp_dir(),'acceptance-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");
        app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        [$venue,$booking]=$this->activePhoto();$this->enterPhoto($booking);
        $this->photoClock(\Carbon\CarbonImmutable::parse($booking->ends_at,'UTC')->addMinutes(15));
        $controller=new PhotographyController();
        $data=$controller->index($this->request(['date'=>'2026-12-21']),$this->service)->getOriginalContent()->getData();
        $this->assertSame(1,$data['totals']['active']);$this->assertSame(1,$data['totals']['overdue']);
        $this->assertSame(1501500,$data['billedSummary'][1]['units']);
        $exit=$this->photoAction($booking,'check_out');
        $this->photoAction($booking,'collect',['fee_id'=>$exit['overtime_fee_id'],'amount'=>'19.25','method'=>'cash','account_id'=>1]);
        $posted=$controller->index($this->request(['date'=>'2026-12-21']),$this->service)->getOriginalContent()->getData();
        $this->assertSame(1694000,$posted['billedSummary'][1]['units']);$this->assertSame(0,$posted['totals']['active']);
        // An unbilled reservation increases quotes, never the posted-bill summary.
        $this->reserve($this->input($venue,['starts_at'=>'2026-12-22T10:00','ends_at'=>'2026-12-22T11:00']));
        $next=$controller->index($this->request(['date'=>'2026-12-22']),$this->service)->getOriginalContent()->getData();
        $this->assertSame([],$next['billedSummary']);$this->assertSame(0,$next['totals']['active']);
        $this->actor->revokePermissionTo('hms.photography_financial_reports');
        $data=$controller->index($this->request(['date'=>'2026-12-21']),$this->service)->getOriginalContent()->getData();
        $this->assertNull($data['billedSummary']);
        $this->actor->revokePermissionTo('customer.view');$this->actor->givePermissionTo('customer.view_own');
        DB::table('contacts')->where('id',1)->update(['created_by'=>99]);
        $data=$controller->index($this->request(['date'=>'2026-12-21']),$this->service)->getOriginalContent()->getData();
        $this->assertSame(0,$data['totals']['active']);$this->assertSame(0,$data['totals']['bookings']);
    }

    public function test_readiness_inventory_is_read_only_and_never_certifies_acceptance()
    {
        Schema::table('users',fn($t)=>$t->string('status')->default('active'));
        $before=DB::table('hms_photography_settings')->count();$grants=DB::table('model_has_permissions')->count();
        DB::enableQueryLog();$report=app(HmsReadiness::class)->inspect(1);$queries=DB::getQueryLog();DB::disableQueryLog();
        foreach($queries as $query)$this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|alter|create|drop|truncate)\b/i',$query['query']);
        $this->assertSame('manual_acceptance_required',$report['status']);$this->assertGreaterThan(0,$report['configuration_gaps']);
        $checks=collect($report['checks'])->keyBy('key');$this->assertSame('admin_required',$checks['pool_facilities']['status']);
        $this->assertSame($before,DB::table('hms_photography_settings')->count());$this->assertSame($grants,DB::table('model_has_permissions')->count());
        $this->assertArrayNotHasKey('users',$report);$this->assertNotEmpty($report['manual_acceptance']);
    }

    public function test_legacy_booking_view_has_valid_modal_shells_and_generated_action_config()
    {
        $_SERVER['HTTP_USER_AGENT']='HMS isolated browser fixture';
        $this->layout=tempnam(sys_get_temp_dir(),'acceptance-layout-');file_put_contents($this->layout,"@yield('content')@yield('javascript')");
        app('view')->composer('layouts.app',fn($v)=>$v->setPath($this->layout));
        $html=view('hms::bookings.index',['customers'=>[],'status'=>[],'asset_v'=>'acceptance'])->render();
        $this->assertStringContainsString('hms-bookings.js',$html);$this->assertStringContainsString('window.hmsBookingsConfig',$html);
        $dom=new \DOMDocument();@$dom->loadHTML($html);$xpath=new \DOMXPath($dom);
        foreach(['check_in_out','change_room_modal','extend_stay_modal','payment_modal','edit_payment_modal'] as $class){
            $this->assertSame(1,$xpath->query("//div[contains(concat(' ',normalize-space(@class),' '),' $class ')]")->length);
        }
        if(getenv('HMS_BROWSER_FIXTURES')==='1'){
            $dir=storage_path('app/housekeeping-browser');if(!is_dir($dir))mkdir($dir,0777,true);
            $html=preg_replace('~https?://[^/]+/(js/(?:payment|hms-bookings)\.js)~','/$1',$html);
            file_put_contents($dir.'/bookings.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/tailwind/app.css"><link rel="stylesheet" href="/css/vendor.css"><link rel="stylesheet" href="/css/app.css"><script src="/js/vendor.js"></script></head><body>'.$html.'</body></html>');
        }
    }
}
