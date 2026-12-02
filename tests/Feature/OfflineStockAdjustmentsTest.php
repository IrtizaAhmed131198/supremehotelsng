<?php
namespace Tests\Feature;

use App\{Business, OfflineOperation, Transaction, User};
use App\Services\OfflineStockAdjustments;
use App\Utils\{ModuleUtil, ProductUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Event,Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineStockAdjustmentsTest extends TestCase
{
    private $actor;
    protected function setUp(): void
    {
        parent::setUp();$this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        $columns=new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class,'guardableColumns');$columns->setAccessible(true);$columns->setValue(null,[]);
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null]);DB::purge('sqlite');
        Schema::create('business',function(Blueprint $t){$t->increments('id');$t->boolean('is_active')->default(true);$t->timestamps();});
        Schema::create('users',function(Blueprint $t){$t->increments('id');$t->string('first_name')->nullable();$t->string('last_name')->nullable();$t->string('surname')->nullable();$t->softDeletes();});
        Schema::create('business_locations',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('name');$t->boolean('is_active')->default(true);});
        Schema::create('units',function(Blueprint $t){$t->increments('id');$t->boolean('allow_decimal')->default(false);$t->softDeletes();});
        Schema::create('products',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->integer('unit_id')->default(1);$t->string('name');$t->boolean('is_inactive')->default(false);$t->boolean('enable_stock')->default(true);$t->softDeletes();});
        Schema::create('variations',function(Blueprint $t){$t->increments('id');$t->integer('product_id');$t->string('name')->default('DUMMY');$t->string('sub_sku');$t->softDeletes();});
        Schema::create('product_locations',function(Blueprint $t){$t->integer('product_id');$t->integer('location_id');});
        Schema::create('variation_location_details',function(Blueprint $t){$t->increments('id');$t->integer('variation_id');$t->integer('location_id');$t->decimal('qty_available',22,4);});
        Schema::create('transactions',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->integer('location_id');$t->integer('created_by');$t->string('type');$t->string('transaction_date')->nullable();$t->string('ref_no')->nullable();$t->string('adjustment_type')->nullable();$t->text('additional_notes')->nullable();$t->decimal('final_total',22,4)->default(0);$t->decimal('total_amount_recovered',22,4)->default(0);$t->timestamps();});
        Schema::create('stock_adjustment_lines',function(Blueprint $t){$t->increments('id');$t->integer('transaction_id');$t->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade');$t->integer('product_id');$t->integer('variation_id');$t->integer('lot_no_line_id')->nullable();$t->decimal('quantity',22,4);$t->decimal('unit_price',22,4);$t->timestamps();});
        Schema::create('purchase_lines',function(Blueprint $t){$t->increments('id');$t->integer('transaction_id');$t->integer('variation_id');$t->decimal('quantity',22,4)->default(10);foreach(['quantity_sold','quantity_adjusted','quantity_returned','mfg_quantity_used']as $key)$t->decimal($key,22,4)->default(0);$t->timestamps();});
        Schema::create('transaction_sell_lines_purchase_lines',function(Blueprint $t){$t->increments('id');$t->integer('stock_adjustment_line_id');$t->integer('purchase_line_id');$t->decimal('quantity',22,4);$t->timestamps();});
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();Business::create(['is_active'=>1]);
        foreach([1=>1,2=>2,3=>1]as $id=>$business){DB::table('business_locations')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Location '.$id]);DB::table('products')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Product '.$id]);DB::table('variations')->insert(['id'=>$id,'product_id'=>$id,'sub_sku'=>'SKU'.$id]);DB::table('product_locations')->insert(['product_id'=>$id,'location_id'=>$id]);}
        DB::table('units')->insert(['id'=>1]);DB::table('users')->insert(['id'=>11,'first_name'=>'Test']);DB::table('variation_location_details')->insert(['variation_id'=>1,'location_id'=>1,'qty_available'=>10]);
        $this->actor=\Mockery::mock(User::class)->makePartial();$this->actor->setRawAttributes(['id'=>11,'business_id'=>1,'status'=>'active','allow_login'=>1]);$this->actor->setRelation('business',Business::find(1));$this->actor->shouldReceive('can')->andReturn(true)->byDefault();$this->actor->shouldReceive('permitted_locations')->andReturn([1])->byDefault();
        $this->be($this->actor);$this->withHeaders(['X-Offline-User'=>'11','X-Offline-Business'=>'1']);$this->withSession(['user'=>['id'=>11,'business_id'=>1],'business'=>['enabled_modules'=>['stock_adjustment'],'date_format'=>'d/m/Y','time_format'=>24],'currency'=>['decimal_separator'=>'.','thousand_separator'=>',']]);
        $module=\Mockery::mock(ModuleUtil::class)->makePartial();$module->shouldReceive('isSubscribed')->andReturn(true);$this->app->instance(ModuleUtil::class,$module);
        $products=\Mockery::mock(ProductUtil::class)->makePartial();$products->shouldReceive('setAndGetReferenceCount')->andReturn(1);$products->shouldReceive('generateReferenceNumber')->andReturn('SA-1');
        $products->shouldReceive('decreaseProductQuantity')->andReturnUsing(fn($product,$variation,$location,$quantity)=>DB::table('variation_location_details')->where('variation_id',$variation)->where('location_id',$location)->decrement('qty_available',$quantity));
        $products->shouldReceive('updateProductQuantity')->andReturnUsing(fn($location,$product,$variation,$quantity)=>DB::table('variation_location_details')->where('variation_id',$variation)->where('location_id',$location)->increment('qty_available',(float)str_replace(',','',$quantity)));$this->app->instance(ProductUtil::class,$products);
        $transactions=\Mockery::mock(TransactionUtil::class)->makePartial();$transactions->shouldReceive('activityLog')->andReturnNull();
        $transactions->shouldReceive('mapPurchaseSell')->andReturnUsing(function($business,$lines){foreach($lines as $line)if($line->lot_no_line_id){DB::table('purchase_lines')->where('id',$line->lot_no_line_id)->increment('quantity_adjusted',$line->quantity);DB::table('transaction_sell_lines_purchase_lines')->insert(['stock_adjustment_line_id'=>$line->id,'purchase_line_id'=>$line->lot_no_line_id,'quantity'=>$line->quantity]);}});$this->app->instance(TransactionUtil::class,$transactions);
        Event::fake([\App\Events\StockAdjustmentCreatedOrModified::class]);
    }
    private function input():array{return['operationId'=>(string)Str::uuid(),'type'=>'adjustment.create','form'=>['location_id'=>'1','transaction_date'=>'03/12/2026 10:00','adjustment_type'=>'normal','final_total'=>'999','total_amount_recovered'=>'3','products'=>[['product_id'=>'1','variation_id'=>'1','quantity'=>'2','unit_price'=>'5','enable_stock'=>0]]]];}
    private function sync(array $input){return $this->postJson('http://localhost/offline/stock-adjustments/sync',$input);}
    public function test_native_create_and_retry_adjust_stock_once_and_recalculate_total()
    {
        $input=$this->input();$first=$this->sync($input)->assertOk()->assertJson(['record'=>['final_total'=>10,'total_amount_recovered'=>3,'adjustment_type'=>'normal']]);$this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1,Transaction::count());$this->assertSame(1,DB::table('stock_adjustment_lines')->count());$this->assertEquals(8,DB::table('variation_location_details')->value('qty_available'));$this->assertSame(1,OfflineOperation::count());
        $input['form']['products'][0]['quantity']='3';$this->sync($input)->assertStatus(409);
    }
    public function test_native_delete_restores_quantity_and_retry_does_not_restore_it_twice()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$delete=['operationId'=>(string)Str::uuid(),'type'=>'adjustment.delete','targetId'=>$record['id'],'version'=>$record['version']];
        $first=$this->sync($delete)->assertOk()->assertJson(['record'=>['deleted'=>true]]);$this->sync($delete)->assertOk()->assertExactJson($first->json());$this->assertEquals(10,DB::table('variation_location_details')->value('qty_available'));$this->assertSame(0,DB::table('stock_adjustment_lines')->count());
    }
    public function test_stock_identity_location_and_unit_checks_prevent_invalid_adjustments()
    {
        foreach(['2'=>422,'3'=>403]as $location=>$status){$input=$this->input();$input['form']['location_id']=(string)$location;$this->sync($input)->assertStatus($status);}
        foreach(['11'=>409,'-1'=>422,'0.5'=>422]as $quantity=>$status){$input=$this->input();$input['form']['products'][0]['quantity']=(string)$quantity;$this->sync($input)->assertStatus($status);}
        $input=$this->input();$input['form']['products'][]=$input['form']['products'][0];$input['form']['products'][0]['quantity']='9';$this->sync($input)->assertStatus(409);
        $input=$this->input();$input['form']['products'][0]['product_id']='2';$input['form']['products'][0]['variation_id']='2';$this->sync($input)->assertNotFound();$this->assertSame(0,Transaction::count());
    }
    public function test_delete_rejects_server_changes_and_unassigned_records()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$delete=['operationId'=>(string)Str::uuid(),'type'=>'adjustment.delete','targetId'=>$record['id'],'version'=>$record['version']];
        DB::table('stock_adjustment_lines')->update(['quantity'=>3]);$this->sync($delete)->assertStatus(409);$this->actor->shouldReceive('permitted_locations')->andReturn([3]);$this->sync($delete)->assertNotFound();$this->assertEquals(8,DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_lot_limits_and_native_mapping_reversal_are_preserved()
    {
        $purchase=Transaction::create(['business_id'=>1,'location_id'=>1,'created_by'=>11,'type'=>'purchase']);$lot=$purchase->purchase_lines()->create(['variation_id'=>1,'quantity'=>4]);
        $input=$this->input();$input['form']['products'][0]['lot_no_line_id']=$lot->id;$input['form']['products'][0]['quantity']='5';$this->sync($input)->assertStatus(409);
        $input['form']['products'][0]['quantity']='2';$record=$this->sync($input)->assertOk()->json('record');$this->assertEquals(2,$lot->fresh()->quantity_adjusted);
        $this->sync(['operationId'=>(string)Str::uuid(),'type'=>'adjustment.delete','targetId'=>$record['id'],'version'=>$record['version']])->assertOk();$this->assertEquals(0,$lot->fresh()->quantity_adjusted);$this->assertSame(0,DB::table('transaction_sell_lines_purchase_lines')->count());
    }
}
