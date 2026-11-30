<?php
namespace Tests\Feature;

use App\{Business, Discount, OfflineOperation, User};
use App\Services\OfflineDiscounts;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineDiscountsTest extends TestCase
{
    private $actor;
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); });
        foreach (['brands','categories'] as $table) Schema::create($table, function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->integer('parent_id')->default(0); $t->softDeletes(); });
        Schema::create('selling_price_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->softDeletes(); });
        Schema::create('products', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->string('type')->default('single'); $t->boolean('is_inactive')->default(false); $t->softDeletes(); });
        Schema::create('product_variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->string('name'); $t->softDeletes(); });
        Schema::create('variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->integer('product_variation_id'); $t->string('name')->default('DUMMY'); $t->string('sub_sku'); $t->softDeletes(); });
        (require database_path('migrations/2019_02_19_103118_create_discounts_table.php'))->up();
        Schema::table('discounts', fn (Blueprint $t) => $t->string('spg')->nullable());
        Schema::create('discount_variations', function (Blueprint $t) { $t->integer('discount_id'); $t->integer('variation_id'); $t->unique(['discount_id','variation_id']); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        Business::create(['is_active' => 1]);
        foreach ([1=>1,2=>2,3=>1] as $id=>$business) {
            DB::table('business_locations')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Location '.$id]);
            foreach (['brands','categories','selling_price_groups','products'] as $table) DB::table($table)->insert(['id'=>$id,'business_id'=>$business,'name'=>'Reference '.$id]);
            DB::table('product_variations')->insert(['id'=>$id,'product_id'=>$id,'name'=>'DUMMY']);
            DB::table('variations')->insert(['id'=>$id,'product_id'=>$id,'product_variation_id'=>$id,'sub_sku'=>'SKU-'.$id]);
        }
        $this->actor = \Mockery::mock(User::class)->makePartial(); $this->actor->setRawAttributes(['id'=>11,'business_id'=>1,'status'=>'active','allow_login'=>1,'user_type'=>'user']); $this->actor->setRelation('business', Business::find(1));
        $this->actor->shouldReceive('can')->andReturn(true)->byDefault(); $this->actor->shouldReceive('permitted_locations')->andReturn([1])->byDefault();
        $this->be($this->actor); $this->withHeaders(['X-Offline-User'=>'11','X-Offline-Business'=>'1']);
        $this->withSession(['user'=>['id'=>11,'business_id'=>1,'language'=>'en'], 'business'=>['date_format'=>'d/m/Y','time_format'=>24,'time_zone'=>'Asia/Karachi'], 'currency'=>['decimal_separator'=>'.','thousand_separator'=>',']]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->app->instance(ModuleUtil::class, $modules);
    }
    private function input(): array
    {
        return ['operationId'=>(string)Str::uuid(),'type'=>'discount.create','form'=>['name'=>'Holiday promo','location_id'=>'1','brand_id'=>'1','category_id'=>'1','priority'=>'2','discount_type'=>'percentage','discount_amount'=>'12.5','starts_at'=>'01/12/2026 09:00','ends_at'=>'31/12/2026 23:00','spg'=>'1','is_active'=>true,'applicable_in_cg'=>true,'variation_ids'=>[1]]];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/discount/sync', $input); }
    private function action(array $record, string $action): array { return ['operationId'=>(string)Str::uuid(),'type'=>'discount.'.$action,'targetId'=>$record['id'],'version'=>$record['version']]; }
    public function test_create_sync_is_idempotent_and_product_targets_override_brand_and_category()
    {
        $input=$this->input(); $first=$this->sync($input)->assertOk()->assertJson(['accepted'=>true,'record'=>['name'=>'Holiday promo','discount_amount'=>12.5,'brand_id'=>null,'category_id'=>null,'variation_ids'=>[1]]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1,Discount::count()); $this->assertSame(1,OfflineOperation::count()); $this->assertSame(1,DB::table('discount_variations')->count());
        $input['form']['name']='Different';$this->sync($input)->assertStatus(409);
    }
    public function test_update_replaces_variation_targets_and_replays_once()
    {
        $record=$this->sync($this->input())->assertOk()->json('record'); $input=$this->action($record,'update'); $input['form']=$this->input()['form'];
        $input['form']['variation_ids']=[]; $input['form']['discount_type']='fixed'; $input['form']['discount_amount']='1,250.50'; $input['form']['is_active']=false;
        $first=$this->sync($input)->assertOk()->assertJson(['record'=>['brand_id'=>1,'category_id'=>1,'discount_amount'=>1250.5,'is_active'=>false,'variation_ids'=>[]]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());$this->assertSame(0,DB::table('discount_variations')->count());
        $input['operationId']=(string)Str::uuid();$this->sync($input)->assertStatus(409);
        $input=$this->action($first->json('record'),'update');$input['form']=$this->input()['form'];$input['form']['variation_ids']=[3];
        $this->sync($input)->assertOk()->assertJson(['record'=>['brand_id'=>null,'category_id'=>null,'variation_ids'=>[3]]]);
    }
    public function test_delete_detaches_targets_and_retries_without_duplicate_writes()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$input=$this->action($record,'delete');$first=$this->sync($input)->assertOk()->assertJson(['record'=>['id'=>$record['id'],'deleted'=>true]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());$this->assertSame(0,Discount::count());$this->assertSame(0,DB::table('discount_variations')->count());$this->assertSame(2,OfflineOperation::count());
    }
    public function test_activation_and_deactivation_use_current_versions()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$input=$this->action($record,'status')+['is_active'=>false];
        $first=$this->sync($input)->assertOk()->assertJson(['record'=>['is_active'=>false]]);$this->sync($input)->assertOk()->assertExactJson($first->json());
        $input=$this->action($first->json('record'),'status')+['is_active'=>true];$this->sync($input)->assertOk()->assertJson(['record'=>['is_active'=>true]]);
        $this->assertSame(1,DB::table('discount_variations')->count());
    }
    public function test_business_locations_and_reference_permissions_are_rechecked()
    {
        foreach (['brand_id','category_id','location_id','spg'] as $field) {
            $input=$this->input();$input['form']['variation_ids']=[];$input['form'][$field]='2';$this->sync($input)->assertStatus(in_array($field,['location_id','spg'])?403:422);
        }
        $input=$this->input();$input['form']['variation_ids']=[2];$this->sync($input)->assertStatus(422);
        $input=$this->input();$input['form']['location_id']='3';$this->sync($input)->assertStatus(403);
        $this->actor->shouldReceive('can')->with('selling_price_group.1')->andReturn(false);$this->sync($this->input())->assertStatus(403);
        $this->assertSame(0,Discount::count());$this->assertSame(0,OfflineOperation::count());
    }
    public function test_invalid_discounts_dates_and_payload_shapes_do_not_write()
    {
        foreach (['discount_amount'=>'invalid','priority'=>'-1','name'=>'  ','ends_at'=>'01/01/2020 09:00','starts_at'=>'31/02/2026 10:00','variation_ids'=>'not-array'] as $key=>$value) { $input=$this->input();$input['form'][$key]=$value;$this->sync($input)->assertStatus(422); }
        $input=$this->input();$input['form']['discount_amount']='101';$this->sync($input)->assertStatus(422);
        $input=$this->input();$input['form']['variation_ids']=[1,1];$this->sync($input)->assertStatus(422);
        $this->assertSame(0,Discount::count());$this->assertSame(0,OfflineOperation::count());
    }
    public function test_relation_changes_are_versioned_and_foreign_targets_are_rejected()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');DB::table('discount_variations')->insert(['discount_id'=>$record['id'],'variation_id'=>3]);
        $this->sync($this->action($record,'delete'))->assertStatus(409);
        DB::table('discounts')->where('id',$record['id'])->update(['business_id'=>2]);$this->sync($this->action($record,'delete'))->assertStatus(404);
        $this->assertSame(1,Discount::count());
    }
    public function test_permission_scope_and_expired_accounts_cannot_replay()
    {
        $this->withHeaders(['X-Offline-User'=>'22']);$this->sync($this->input())->assertStatus(403);
        $this->withHeaders(['X-Offline-User'=>'11']);$this->actor->shouldReceive('can')->with('discount.access')->andReturn(false);$this->sync($this->input())->assertStatus(403);
        $this->actor->status='inactive';$this->sync($this->input())->assertStatus(403);
        $this->assertSame(0,Discount::count());
    }
    public function test_native_table_preserves_exact_offline_values_and_escapes_visible_names()
    {
        $input=$this->input();$input['form']['name']='<img src=x onerror=bad> & Discount';$record=$this->sync($input)->assertOk()->json('record');
        $response=$this->getJson('http://localhost/discount?draw=1&start=0&length=25',['X-Requested-With'=>'XMLHttpRequest'])->assertOk();
        $row=$response->json('data.0');$this->assertStringNotContainsString('<img',$row['name']);$this->assertStringContainsString('&lt;img',$row['name']);
        $meta=json_decode(base64_decode($row['offline_meta']),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame($input['form']['name'],$meta['form']['name']);$this->assertSame($record['version'],$meta['version']);
    }
    public function test_discount_targets_support_other_native_product_variation_types()
    {
        DB::table('products')->where('id',3)->update(['type'=>'combo']);$input=$this->input();$input['form']['variation_ids']=[3];
        $this->sync($input)->assertOk()->assertJson(['record'=>['variation_ids'=>[3]]]);
        $this->assertSame(3,(int)DB::table('discount_variations')->value('variation_id'));
    }
}
