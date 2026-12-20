<?php
namespace Tests\Feature;

use App\{User, Business, Transaction};
use App\Utils\{ModuleUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema, Event, Storage};
use Illuminate\Support\Str;
use Modules\Hms\Entities\{HmsSupplyItem, HmsSupplyBalance, HmsLostItem};
use Modules\Hms\Services\{HmsSupplyService, HmsLostFoundService};
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HousekeepingStoresTest extends TestCase
{
    private $actor;
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'hms_stores_test','database.connections.hms_stores_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]); DB::purge('hms_stores_test'); Storage::fake('local');
        Schema::create('business',function(Blueprint $t){$t->id();$t->string('accounting_method')->default('fifo');});
        Schema::create('business_locations',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->boolean('is_active')->default(true);});
        Schema::create('users',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('user_type')->default('user');$t->string('status')->default('active');$t->string('first_name');$t->string('last_name')->nullable();$t->softDeletes();});
        Schema::create('units',function(Blueprint $t){$t->id();$t->boolean('allow_decimal')->default(false);$t->string('short_name')->default('pcs');$t->softDeletes();});
        Schema::create('products',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('unit_id');$t->string('name');$t->boolean('is_inactive')->default(false);$t->boolean('enable_stock')->default(true);});
        Schema::create('variations',function(Blueprint $t){$t->id();$t->integer('product_id');$t->integer('product_variation_id')->default(1);$t->string('name')->default('DUMMY');$t->string('sub_sku');$t->decimal('dpp_inc_tax',22,4)->default(5);$t->softDeletes();});
        Schema::create('product_locations',function(Blueprint $t){$t->integer('product_id');$t->integer('location_id');});
        Schema::create('variation_location_details',function(Blueprint $t){$t->id();$t->integer('product_id');$t->integer('product_variation_id')->default(1);$t->integer('variation_id');$t->integer('location_id');$t->decimal('qty_available',22,4);$t->timestamps();});
        Schema::create('transactions',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('location_id');$t->integer('created_by');$t->string('type');$t->string('status')->nullable();$t->string('invoice_no')->nullable();$t->string('transaction_date')->nullable();$t->string('ref_no')->nullable();$t->string('adjustment_type')->nullable();$t->text('additional_notes')->nullable();$t->decimal('final_total',22,4)->default(0);$t->decimal('total_amount_recovered',22,4)->default(0);$t->timestamps();});
        Schema::create('stock_adjustment_lines',function(Blueprint $t){$t->id();$t->integer('transaction_id');$t->integer('product_id');$t->integer('variation_id');$t->integer('lot_no_line_id')->nullable();$t->decimal('quantity',22,4);$t->decimal('unit_price',22,4);$t->timestamps();});
        Schema::create('purchase_lines',function(Blueprint $t){$t->id();$t->integer('transaction_id');$t->integer('product_id');$t->integer('variation_id');$t->string('lot_number')->nullable();$t->date('exp_date')->nullable();$t->decimal('quantity',22,4)->default(10);foreach(['quantity_sold','quantity_adjusted','quantity_returned','mfg_quantity_used']as$c)$t->decimal($c,22,4)->default(0);$t->timestamps();});
        Schema::create('transaction_sell_lines_purchase_lines',function(Blueprint $t){$t->id();$t->integer('stock_adjustment_line_id')->nullable();$t->integer('sell_line_id')->nullable();$t->integer('purchase_line_id');$t->decimal('quantity',22,4);$t->timestamps();});
        Schema::create('contacts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('type');$t->string('name');$t->softDeletes();});
        Schema::create('hms_room_types',function(Blueprint $t){$t->id();$t->integer('business_id');$t->softDeletes();});
        Schema::create('hms_rooms',function(Blueprint $t){$t->id();$t->integer('hms_room_type_id');$t->string('room_number');$t->softDeletes();});
        (require base_path('Modules/Hms/Database/Migrations/2026_12_17_000002_create_hms_stores_and_lost_items.php'))->up();
        DB::table('business')->insert(['id'=>1]); DB::table('business_locations')->insert([['id'=>1,'business_id'=>1,'name'=>'Linen store'],['id'=>2,'business_id'=>2,'name'=>'Other hotel']]);
        DB::table('users')->insert(['id'=>11,'business_id'=>1,'first_name'=>'Storekeeper']); DB::table('units')->insert(['id'=>1]);
        DB::table('products')->insert(['id'=>1,'business_id'=>1,'unit_id'=>1,'name'=>'Towels']); DB::table('variations')->insert(['id'=>1,'product_id'=>1,'sub_sku'=>'T-1']); DB::table('product_locations')->insert(['product_id'=>1,'location_id'=>1]);
        DB::table('variation_location_details')->insert(['product_id'=>1,'variation_id'=>1,'location_id'=>1,'qty_available'=>10]);
        DB::table('transactions')->insert(['id'=>1,'business_id'=>1,'location_id'=>1,'created_by'=>11,'type'=>'purchase','status'=>'received','transaction_date'=>'2026-12-01 10:00:00']); DB::table('purchase_lines')->insert(['id'=>1,'transaction_id'=>1,'product_id'=>1,'variation_id'=>1,'quantity'=>10]);
        $this->actor = \Mockery::mock(User::class)->makePartial(); $this->actor->setRawAttributes(['id'=>11,'business_id'=>1,'selected_contacts'=>false]); $this->actor->shouldReceive('can')->andReturn(true)->byDefault(); $this->actor->shouldReceive('hasRole')->andReturn(true)->byDefault(); $this->actor->shouldReceive('permitted_locations')->andReturn('all')->byDefault(); $this->be($this->actor);
        $this->withSession(['user'=>['id'=>11,'business_id'=>1],'business'=>['enabled_modules'=>['stock_adjustment'],'accounting_method'=>'fifo','enable_product_expiry'=>0],'currency'=>['decimal_separator'=>'.','thousand_separator'=>',']]);
        request()->setLaravelSession(app('session.store'));
        $module=\Mockery::mock(ModuleUtil::class); $module->shouldReceive('isSubscribed')->andReturn(true); app()->instance(ModuleUtil::class,$module);
        $util=\Mockery::mock(TransactionUtil::class)->makePartial();$util->shouldReceive('activityLog')->andReturnNull();app()->instance(TransactionUtil::class,$util);
        Event::fake([\App\Events\StockAdjustmentCreatedOrModified::class]);
    }
    private function item($mode='reusable') { return app(HmsSupplyService::class)->setup($this->actor,1,['location_id'=>1,'variation_id'=>1,'mode'=>$mode,'minimum_qty'=>2]); }
    private function movement($item,$action,$qty,array $extra=[]) { return array_replace(['operation_key'=>(string)Str::uuid(),'version'=>$item->fresh()->version,'action'=>$action,'quantity'=>$qty,'reason'=>'Physical count verified'],$extra); }
    private function move($item,$action,$qty,array $extra=[]) { return app(HmsSupplyService::class)->move($this->actor,1,$item->id,$this->movement($item,$action,$qty,$extra)); }
    private function rejected(callable $fn,$code) { try{$fn();$this->fail('Expected rejection');}catch(HttpException $e){$this->assertSame($code,$e->getStatusCode());} }
    private function found(array $extra=[]) { return array_replace(['creation_key'=>(string)Str::uuid(),'description'=>'Watch','found_place'=>'Lobby','found_at'=>now()->subMinute()->format('Y-m-d\TH:i'),'finder_id'=>11,'storage_location'=>'Front desk safe'],$extra); }

    public function test_linen_cycle_only_disposal_changes_native_stock_and_lot_once()
    {
        $item=$this->item();$this->assertSame(0,HmsSupplyBalance::count());$this->move($item,'register',8);$this->move($item,'issue',3,['custodian_id'=>11]);$this->move($item,'return',3,['custodian_id'=>11]);$this->move($item,'clean',3);
        $this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));$this->assertSame(1,Transaction::count());
        $this->move($item,'damage',2,['from_state'=>'clean']);$payload=$this->movement($item,'dispose',2,['lot_id'=>1]);
        $s=app(HmsSupplyService::class);$first=$s->move($this->actor,1,$item->id,$payload);$this->assertSame($first,$s->move($this->actor,1,$item->id,$payload));
        $this->assertEquals(8,DB::table('variation_location_details')->value('qty_available'));$this->assertEquals(2,DB::table('purchase_lines')->value('quantity_adjusted'));$this->assertSame(1,DB::table('stock_adjustment_lines')->count());$this->assertSame(1,DB::table('transaction_sell_lines_purchase_lines')->count());$this->assertEquals(6,HmsSupplyBalance::sum('quantity'));
    }
    public function test_consumable_issue_return_and_consumption_do_not_double_deduct()
    {
        $item=$this->item('consumable');$this->move($item,'issue',4,['custodian_id'=>11]);$this->move($item,'return',1,['custodian_id'=>11]);$this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));
        $this->move($item,'consume',2,['from_state'=>'custody','custodian_id'=>11]);$this->assertEquals(8,DB::table('variation_location_details')->value('qty_available'));$this->assertEquals(1,HmsSupplyBalance::sum('quantity'));$this->assertEquals(2,DB::table('purchase_lines')->value('quantity_adjusted'));
        $this->rejected(fn()=>$this->move($item,'issue',8,['custodian_id'=>11]),409);
    }
    public function test_supply_scope_whole_units_versions_and_permissions_are_enforced()
    {
        $s=app(HmsSupplyService::class);try{$s->setup($this->actor,1,['location_id'=>2,'variation_id'=>1,'mode'=>'reusable','minimum_qty'=>0]);$this->fail('Foreign location');}catch(\Illuminate\Database\Eloquent\ModelNotFoundException $e){$this->assertSame(0,HmsSupplyItem::count());}
        $item=$this->item();$this->rejected(fn()=>$this->move($item,'register',1.5),422);$payload=$this->movement($item,'register',4);$s->move($this->actor,1,$item->id,$payload);$payload['operation_key']=(string)Str::uuid();$this->rejected(fn()=>$s->move($this->actor,1,$item->id,$payload),409);
        $this->actor->shouldReceive('can')->with('hms.supplies_dispose')->andReturn(false);$this->rejected(fn()=>$this->move($item,'missing',1,['from_state'=>'clean']),403);
    }
    public function test_native_adjustment_and_custody_rollback_if_movement_audit_fails()
    {
        $item=$this->item('consumable');$this->move($item,'issue',3,['custodian_id'=>11]);Schema::drop('hms_supply_movements');
        // Fail at final insert, after the canonical adjustment and lot mapping have run.
        Schema::create('hms_supply_movements',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('operation_key');});
        try{$this->move($item,'consume',2,['from_state'=>'custody','custodian_id'=>11]);$this->fail('Audit required');}catch(\Illuminate\Database\QueryException $e){$this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));$this->assertEquals(3,HmsSupplyBalance::sum('quantity'));$this->assertEquals(0,DB::table('purchase_lines')->value('quantity_adjusted'));$this->assertSame(1,Transaction::count());}
    }
    public function test_lost_item_retry_storage_return_and_terminal_state_history()
    {
        $s=app(HmsLostFoundService::class);$input=$this->found();$item=$s->create($this->actor,1,$input);$this->assertSame($item->id,$s->create($this->actor,1,$input)->id);
        $s->update($this->actor,1,$item->id,['action'=>'store','version'=>1,'reason'=>'Secured','storage_location'=>'Safe B']);
        $this->rejected(fn()=>$s->update($this->actor,1,$item->id,['action'=>'return','version'=>2,'reason'=>'Claimed']),422);
        $s->update($this->actor,1,$item->id,['action'=>'return','version'=>2,'reason'=>'Receipt recorded','recipient'=>'Verified owner','handover_evidence'=>'Signed receipt LF1']);
        $this->assertSame('returned',$item->fresh()->status);$this->assertSame(11,(int)$item->fresh()->released_by);$this->assertSame(3,DB::table('hms_lost_item_histories')->count());
        $this->rejected(fn()=>$s->update($this->actor,1,$item->id,['action'=>'dispose','version'=>3,'reason'=>'Invalid','confirm_disposal'=>1]),422);
    }
    public function test_lost_disposal_requires_confirmation_permission_and_guest_link_is_restricted()
    {
        $s=app(HmsLostFoundService::class);$item=$s->create($this->actor,1,$this->found());$s->update($this->actor,1,$item->id,['action'=>'store','version'=>1,'reason'=>'Stored','storage_location'=>'Safe']);
        $this->rejected(fn()=>$s->update($this->actor,1,$item->id,['action'=>'dispose','version'=>2,'reason'=>'Approved']),422);
        $this->actor->shouldReceive('can')->with('hms.lost_found_dispose')->andReturn(false);$this->rejected(fn()=>$s->update($this->actor,1,$item->id,['action'=>'dispose','version'=>2,'reason'=>'Approved','confirm_disposal'=>1]),403);
        $this->actor->shouldReceive('can')->with('hms.lost_found_guest')->andReturn(false);$this->rejected(fn()=>$s->create($this->actor,1,$this->found(['guest_id'=>5])),403);
    }
    public function test_lost_photo_cleanup_and_native_adjustment_delete_guard()
    {
        $s=app(HmsLostFoundService::class);Schema::drop('hms_lost_item_histories');try{$s->create($this->actor,1,$this->found(['photo'=>\Illuminate\Http\UploadedFile::fake()->image('watch.jpg')]));$this->fail('Audit required');}catch(\Illuminate\Database\QueryException $e){$this->assertSame(0,HmsLostItem::count());$this->assertSame([],Storage::disk('local')->allFiles());}
        $item=$this->item('consumable');$this->move($item,'consume',1,['from_state'=>'store']);$id=DB::table('hms_supply_movements')->value('native_transaction_id');
        $this->rejected(fn()=>app(\App\Http\Controllers\StockAdjustmentController::class)->destroy($id),409);
    }
    public function test_stock_and_lost_found_views_render_theme_and_hide_restricted_guest_details()
    {
        \Illuminate\Support\Facades\Gate::swap(new \Illuminate\Auth\Access\Gate(app(),fn()=>$this->actor));
        \Illuminate\Support\Facades\Gate::before(fn($user,$ability)=>$user->can($ability));
        Schema::create('system',function(Blueprint $t){$t->string('key');$t->text('value')->nullable();});
        $item=$this->item();$s=app(HmsSupplyService::class);$lost=app(HmsLostFoundService::class);
        DB::table('contacts')->insert(['id'=>1,'business_id'=>1,'type'=>'customer','name'=>'PRIVATE GUEST NAME']);
        $found=$lost->create($this->actor,1,$this->found(['guest_id'=>1,'photo'=>\Illuminate\Http\UploadedFile::fake()->image('item.png')]));
        $lost->update($this->actor,1,$found->id,['action'=>'store','version'=>1,'storage_location'=>'Safe','reason'=>'Secured']);
        $lost->update($this->actor,1,$found->id,['action'=>'return','version'=>2,'recipient'=>'PRIVATE RECIPIENT','handover_evidence'=>'PRIVATE RECEIPT','reason'=>'Handover completed']);
        app('view')->share('errors',new \Illuminate\Support\ViewErrorBag());$layout=tempnam(sys_get_temp_dir(),'hms-stores-view-');file_put_contents($layout,"@yield('content')");app('view')->composer('layouts.app',fn($view)=>$view->setPath($layout));
        $c=new \Modules\Hms\Http\Controllers\HousekeepingStoresController();$r=request();$r->setUserResolver(fn()=>$this->actor);
        try {
            $html=$c->stock($r,$s)->getContent();$this->assertStringContainsString('Towels',$html);$this->assertStringContainsString('tw-from-indigo-600',$html);
            $html=$c->item($r,$s,$item->id)->getContent();$this->assertStringContainsString('Laundry / Reusable Linen',$html);$this->assertStringContainsString('Usage History',$html);
            $this->assertStringContainsString('Lost & Found',$c->lost($r,$lost)->getContent());
            $this->assertStringContainsString('finder_id',$c->found($r,$lost)->getContent());
            $this->assertStringContainsString('PRIVATE RECIPIENT',$c->lostItem($r,$lost,$found->id)->getContent());
            $this->actor->shouldReceive('can')->with('hms.lost_found_guest')->andReturn(false);
            $html=$c->lostItem($r,$lost,$found->id)->getContent();$this->assertStringNotContainsString('PRIVATE GUEST NAME',$html);$this->assertStringNotContainsString('PRIVATE RECIPIENT',$html);$this->assertStringNotContainsString('PRIVATE RECEIPT',$html);
            $this->assertSame('image/png',$c->photo($r,$lost,$found->id)->headers->get('Content-Type'));
            $this->actor->shouldReceive('can')->with('hms.lost_found_view')->andReturn(false);$this->rejected(fn()=>$c->photo($r,$lost,$found->id),403);
        } finally {unlink($layout);}
    }
    public function test_decimal_base_quantities_keep_precision_under_comma_currency_locale()
    {
        DB::table('units')->where('id',1)->update(['allow_decimal'=>true]);session()->put('currency',['decimal_separator'=>',','thousand_separator'=>'.']);
        $item=$this->item('consumable');$this->move($item,'consume',1.2345,['from_state'=>'store','lot_id'=>1]);
        $this->assertEqualsWithDelta(8.7655,(float)DB::table('variation_location_details')->value('qty_available'),0.00001);
        $this->assertEqualsWithDelta(1.2345,(float)DB::table('purchase_lines')->value('quantity_adjusted'),0.00001);
    }
    public function test_authorised_lost_disposal_and_selected_lot_shortage_are_recorded_safely()
    {
        $lost=app(HmsLostFoundService::class);$found=$lost->create($this->actor,1,$this->found());$lost->update($this->actor,1,$found->id,['action'=>'store','version'=>1,'reason'=>'Custody confirmed','storage_location'=>'Safe']);
        $lost->update($this->actor,1,$found->id,['action'=>'dispose','version'=>2,'reason'=>'Approved disposal reference D1','confirm_disposal'=>1]);
        $this->assertSame('disposed',$found->fresh()->status);$this->assertNotNull($found->fresh()->released_at);$this->assertSame(3,DB::table('hms_lost_item_histories')->count());
        DB::table('purchase_lines')->where('id',1)->update(['quantity'=>2]);$item=$this->item('consumable');$this->rejected(fn()=>$this->move($item,'consume',3,['from_state'=>'store','lot_id'=>1]),409);
        $this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));$this->assertSame(0,DB::table('stock_adjustment_lines')->count());
    }
    public function test_minimum_level_change_is_versioned_and_does_not_post_inventory()
    {
        (require base_path('Modules/Hms/Database/Migrations/2026_12_17_000003_create_hms_housekeeping_operations.php'))->up();
        $item=$this->item('consumable');$r=request();$r->setUserResolver(fn()=>$this->actor);$r->merge(['version'=>1,'minimum_qty'=>4,'reason'=>'Replenishment level reviewed']);
        $c=new \Modules\Hms\Http\Controllers\HousekeepingOperationsController();$c->minimum($r,app(HmsSupplyService::class),app(\Modules\Hms\Services\HousekeepingOptions::class),$item->id);
        $this->assertEquals(4,$item->fresh()->minimum_qty);$this->assertSame(2,$item->fresh()->version);$this->assertSame(1,DB::table('hms_housekeeping_operations_audit')->count());
        $this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));$this->assertSame(1,Transaction::count());
        $this->rejected(fn()=>$c->minimum($r,app(HmsSupplyService::class),app(\Modules\Hms\Services\HousekeepingOptions::class),$item->id),409);
    }
}
