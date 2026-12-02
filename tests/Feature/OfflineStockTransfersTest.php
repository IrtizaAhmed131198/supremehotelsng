<?php
namespace Tests\Feature;

use App\{Business, OfflineOperation, Product, Transaction, User};
use App\Http\Controllers\StockTransferController;
use App\Services\OfflineStockTransfers;
use App\Utils\{ModuleUtil, ProductUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Event, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineStockTransfersTest extends TestCase
{
    private $actor;
    protected function setUp(): void
    {
        parent::setUp(); $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        // Other isolated suites use smaller schemas; Eloquent caches column guards per model.
        $columns = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $columns->setAccessible(true); $columns->setValue(null, []);
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); });
        Schema::create('units', function (Blueprint $t) { $t->increments('id'); $t->string('short_name'); $t->boolean('allow_decimal')->default(true); $t->decimal('base_unit_multiplier')->nullable(); $t->softDeletes(); });
        Schema::create('products', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('unit_id')->default(1); $t->string('name'); $t->boolean('is_inactive')->default(false); $t->boolean('enable_stock')->default(true); $t->softDeletes(); });
        Schema::create('variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->string('name')->default('DUMMY'); $t->string('sub_sku'); $t->softDeletes(); });
        Schema::create('product_locations', function (Blueprint $t) { $t->integer('product_id'); $t->integer('location_id'); });
        Schema::create('variation_location_details', function (Blueprint $t) { $t->increments('id'); $t->integer('variation_id'); $t->integer('location_id'); $t->decimal('qty_available',22,4); });
        Schema::create('transactions', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('location_id'); $t->integer('created_by'); $t->integer('transfer_parent_id')->nullable(); $t->string('type'); $t->string('status'); $t->string('ref_no')->nullable(); $t->string('transaction_date')->nullable(); $t->decimal('shipping_charges',22,4)->default(0); $t->decimal('final_total',22,4)->default(0); $t->text('additional_notes')->nullable(); $t->timestamps(); });
        Schema::table('transactions', function (Blueprint $t) { $t->decimal('total_before_tax',22,4)->default(0); $t->string('payment_status')->nullable(); });
        foreach (['transaction_sell_lines','purchase_lines'] as $table) Schema::create($table, function (Blueprint $t) {
            $t->increments('id'); $t->integer('transaction_id'); $t->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade'); $t->integer('product_id'); $t->integer('variation_id'); $t->integer('sub_unit_id')->nullable(); $t->decimal('quantity',22,4); $t->decimal('unit_price_inc_tax',22,4)->default(0);
            foreach (['quantity_sold','quantity_adjusted','quantity_returned','mfg_quantity_used','unit_price','purchase_price','purchase_price_inc_tax','item_tax'] as $key) $t->decimal($key,22,4)->default(0); $t->integer('tax_id')->nullable(); $t->timestamps();
        });
        Schema::create('transaction_sell_lines_purchase_lines', function (Blueprint $t) { $t->increments('id'); $t->integer('sell_line_id'); $t->integer('purchase_line_id'); $t->decimal('quantity',22,4); $t->timestamps(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up(); Business::create(['is_active'=>1]);
        foreach ([1=>1,2=>1,3=>2,4=>1] as $id=>$business) DB::table('business_locations')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Location '.$id]);
        DB::table('units')->insert(['id'=>1,'short_name'=>'pc']);
        foreach ([1=>1,2=>2] as $id=>$business) { DB::table('products')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Product '.$id]); DB::table('variations')->insert(['id'=>$id,'product_id'=>$id,'sub_sku'=>'SKU'.$id]); DB::table('product_locations')->insert(['product_id'=>$id,'location_id'=>1]); }
        DB::table('variation_location_details')->insert([['variation_id'=>1,'location_id'=>1,'qty_available'=>10],['variation_id'=>1,'location_id'=>2,'qty_available'=>0]]);
        $this->actor=\Mockery::mock(User::class)->makePartial(); $this->actor->setRawAttributes(['id'=>11,'business_id'=>1,'status'=>'active','allow_login'=>1]); $this->actor->setRelation('business',Business::find(1)); $this->actor->shouldReceive('can')->andReturn(true)->byDefault(); $this->actor->shouldReceive('permitted_locations')->andReturn([1,2])->byDefault();
        $this->be($this->actor); $this->withHeaders(['X-Offline-User'=>'11','X-Offline-Business'=>'1']); $this->withSession(['user'=>['id'=>11,'business_id'=>1], 'business'=>['enabled_modules'=>['stock_transfers'],'transaction_edit_days'=>30], 'currency'=>['decimal_separator'=>'.','thousand_separator'=>',']]);
        $this->withSession(['business.date_format'=>'d/m/Y','business.time_format'=>24]);
        $modules=\Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $this->app->instance(ModuleUtil::class,$modules);
        $util=\Mockery::mock(ProductUtil::class)->makePartial(); $util->shouldReceive('getSubUnits')->andReturn([1=>['multiplier'=>1,'allow_decimal'=>true]]);
        $util->shouldReceive('decreaseProductQuantity')->andReturnUsing(fn($product,$variation,$location,$qty)=>DB::table('variation_location_details')->where('variation_id',$variation)->where('location_id',$location)->decrement('qty_available',$qty));
        $util->shouldReceive('updateProductQuantity')->andReturnUsing(fn($location,$product,$variation,$qty)=>DB::table('variation_location_details')->where('variation_id',$variation)->where('location_id',$location)->increment('qty_available',$qty)); $this->app->instance(ProductUtil::class,$util);
        $transactions=\Mockery::mock(TransactionUtil::class)->makePartial(); $transactions->shouldReceive('canBeEdited')->andReturn(true); $this->app->instance(TransactionUtil::class,$transactions);
        Event::fake([\App\Events\StockTransferCreatedOrModified::class]);
        $engine=\Mockery::mock(StockTransferController::class,[$util,$transactions,$modules])->makePartial();
        $engine->shouldReceive('store')->andReturnUsing(function ($request) {
            $form=$request->all(); $source=Transaction::create(['business_id'=>1,'created_by'=>11,'location_id'=>$form['location_id'],'type'=>'sell_transfer','status'=>$form['status']==='completed'?'final':$form['status'],'transaction_date'=>$form['transaction_date'],'final_total'=>$form['final_total'],'ref_no'=>'TR-1']);
            $target=Transaction::create(['business_id'=>1,'created_by'=>11,'location_id'=>$form['transfer_location_id'],'type'=>'purchase_transfer','status'=>$form['status']==='completed'?'received':$form['status'],'transfer_parent_id'=>$source->id]);
            foreach ($form['products'] as $line) {
                $values=['product_id'=>$line['product_id'],'variation_id'=>$line['variation_id'],'quantity'=>(float)$line['quantity']*$line['base_unit_multiplier'],'unit_price_inc_tax'=>$line['unit_price']/$line['base_unit_multiplier']];
                $source->sell_lines()->create($values); $target->purchase_lines()->create($values);
                if($form['status']==='completed') { app(ProductUtil::class)->decreaseProductQuantity($line['product_id'],$line['variation_id'],$form['location_id'],$values['quantity']); app(ProductUtil::class)->updateProductQuantity($form['transfer_location_id'],$line['product_id'],$line['variation_id'],$values['quantity']); }
            }
            $request->attributes->set('offline_transfer_id',$source->id); return redirect('stock-transfers');
        }); $this->app->instance(StockTransferController::class,$engine);
    }
    private function input(): array { return ['operationId'=>(string)Str::uuid(),'type'=>'transfer.create','form'=>['location_id'=>'1','transfer_location_id'=>'2','transaction_date'=>'03/12/2026 10:00','status'=>'completed','shipping_charges'=>'1','final_total'=>'999','products'=>[['product_id'=>'1','variation_id'=>'1','quantity'=>'2','unit_price'=>'5','product_unit_id'=>'1','base_unit_multiplier'=>999,'enable_stock'=>0]]]]; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/stock-transfers/sync',$input); }
    public function test_create_recalculates_units_totals_and_retries_move_stock_once()
    {
        $input=$this->input(); $first=$this->sync($input)->assertOk()->assertJson(['accepted'=>true,'record'=>['final_total'=>11,'status'=>'final']]); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertEquals(8,DB::table('variation_location_details')->where('location_id',1)->value('qty_available')); $this->assertEquals(2,DB::table('variation_location_details')->where('location_id',2)->value('qty_available')); $this->assertSame(2,Transaction::count()); $this->assertSame(1,OfflineOperation::count());
        $input['form']['products'][0]['quantity']='3'; $this->sync($input)->assertStatus(409);
    }
    public function test_stock_locations_product_identity_and_amounts_are_checked_before_posting()
    {
        foreach (['3'=>422,'4'=>403,'1'=>422] as $location=>$status) { $input=$this->input();$input['form']['transfer_location_id']=(string)$location;$this->sync($input)->assertStatus($status); }
        $input=$this->input();$input['form']['products'][0]['quantity']='11';$this->sync($input)->assertStatus(409);
        $input=$this->input();$input['form']['products'][0]['variation_id']='2';$input['form']['products'][0]['product_id']='2';$this->sync($input)->assertNotFound();
        $input=$this->input();$input['form']['products'][0]['unit_price']='-1';$this->sync($input)->assertStatus(422);$this->assertSame(0,Transaction::count());
    }
    public function test_native_delete_reverses_stock_and_retries_do_not_reverse_twice()
    {
        $created=$this->sync($this->input())->assertOk()->json('record');
        $delete=['operationId'=>(string)Str::uuid(),'type'=>'transfer.delete','targetId'=>$created['id'],'version'=>$created['version']];
        $first=$this->sync($delete)->assertOk()->assertJson(['record'=>['deleted'=>true]]);$this->sync($delete)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0,Transaction::count());$this->assertEquals(10,DB::table('variation_location_details')->where('location_id',1)->value('qty_available'));$this->assertEquals(0,DB::table('variation_location_details')->where('location_id',2)->value('qty_available'));
    }
    public function test_delete_rejects_changed_used_and_unassigned_transfers()
    {
        $created=$this->sync($this->input())->assertOk()->json('record');$delete=['operationId'=>(string)Str::uuid(),'type'=>'transfer.delete','targetId'=>$created['id'],'version'=>$created['version']];
        DB::table('purchase_lines')->update(['quantity_adjusted'=>1]);$this->sync($delete)->assertStatus(409);
        $delete['version']=OfflineStockTransfers::record(Transaction::find($created['id']))['version'];$this->sync($delete)->assertStatus(409);
        $this->actor->shouldReceive('permitted_locations')->andReturn([1]);$this->sync($delete)->assertNotFound();$this->assertSame(2,Transaction::count());
    }
    public function test_aggregate_duplicate_lines_cannot_exceed_source_stock()
    {
        $input=$this->input();$input['form']['products'][0]['quantity']='6';$input['form']['products'][]=$input['form']['products'][0];$this->sync($input)->assertStatus(409);$this->assertSame(0,Transaction::count());
    }
    public function test_native_delete_reverses_each_source_lot_mapping_without_counting_the_transfer_twice()
    {
        $created=$this->sync($this->input())->assertOk()->json('record');
        $purchase=Transaction::create(['business_id'=>1,'created_by'=>11,'location_id'=>1,'type'=>'purchase','status'=>'received']);
        $first=$purchase->purchase_lines()->create(['product_id'=>1,'variation_id'=>1,'quantity'=>10,'quantity_sold'=>1]);
        $second=$purchase->purchase_lines()->create(['product_id'=>1,'variation_id'=>1,'quantity'=>10,'quantity_sold'=>1]);
        $sell=Transaction::find($created['id'])->sell_lines->first();
        foreach([$first,$second] as $line) DB::table('transaction_sell_lines_purchase_lines')->insert(['sell_line_id'=>$sell->id,'purchase_line_id'=>$line->id,'quantity'=>1]);
        $version=OfflineStockTransfers::record(Transaction::find($created['id']))['version'];
        $this->sync(['operationId'=>(string)Str::uuid(),'type'=>'transfer.delete','targetId'=>$created['id'],'version'=>$version])->assertOk();
        $this->assertEquals(0,$first->fresh()->quantity_sold);$this->assertEquals(0,$second->fresh()->quantity_sold);$this->assertSame(0,DB::table('transaction_sell_lines_purchase_lines')->count());
        $this->assertEquals(10,DB::table('variation_location_details')->where('location_id',1)->value('qty_available'));
    }
    public function test_native_store_creates_the_paired_transfers_and_confirms_its_identity()
    {
        $util=app(ProductUtil::class);$transactions=app(TransactionUtil::class);
        $util->shouldReceive('getCurrentStock')->andReturn(10);$util->shouldReceive('setAndGetReferenceCount')->andReturn(1);$util->shouldReceive('generateReferenceNumber')->andReturn('NATIVE-TR-1');$util->shouldReceive('adjustStockOverSelling')->andReturnNull();
        $transactions->shouldReceive('activityLog')->andReturnNull();$transactions->shouldReceive('mapPurchaseSell')->andReturnNull();
        $transactions->shouldReceive('createOrUpdateSellLines')->andReturnUsing(function($source,$lines){foreach($lines as $line)$source->sell_lines()->create(\Illuminate\Support\Arr::except($line,['product_unit_id','base_unit_multiplier']));});
        $this->app->instance(StockTransferController::class,new StockTransferController($util,$transactions,app(ModuleUtil::class)));
        $input=$this->input();$first=$this->sync($input)->assertOk()->assertJson(['record'=>['ref_no'=>'NATIVE-TR-1','status'=>'final']]);$this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(2,Transaction::count());$this->assertEquals(8,DB::table('variation_location_details')->where('location_id',1)->value('qty_available'));$this->assertEquals(2,DB::table('variation_location_details')->where('location_id',2)->value('qty_available'));
    }
}
