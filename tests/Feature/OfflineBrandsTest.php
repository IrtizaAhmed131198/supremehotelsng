<?php

namespace Tests\Feature;

use App\Brands;
use App\Business;
use App\OfflineOperation;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineBrandsTest extends TestCase
{
    private $modules;
    protected function setUp(): void
    {
        parent::setUp(); config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('brands', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->integer('created_by'); $table->string('name');
            $table->text('description')->nullable(); $table->boolean('use_for_repair')->default(false); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) { $table->increments('id'); $table->integer('brand_id'); });
        (require database_path('migrations/2017_07_26_083429_create_permission_tables.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]); $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', $business);
        $actor->shouldReceive('can')->andReturn(true)->byDefault(); $actor->shouldReceive('checkPermissionTo')->andReturn(true);
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $this->modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $this->modules->shouldReceive('isSubscribed')->andReturn(true);
        $this->modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->modules->shouldReceive('isModuleInstalled')->with('Repair')->andReturn(false)->byDefault();
        $this->app->instance(ModuleUtil::class, $this->modules);
    }
    private function operation(): array { return ['operationId' => (string) Str::uuid(), 'type' => 'brand.create', 'targetId' => null, 'version' => null, 'name' => 'Acme', 'description' => 'Original description']; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/brands/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function change(array $record, string $type): array { return ['operationId' => (string) Str::uuid(), 'type' => 'brand.'.$type, 'targetId' => $record['id'], 'version' => $record['version']]; }
    public function test_create_and_retry_create_one_brand_with_correct_ownership()
    {
        $input = $this->operation(); $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Brands::count()); $this->assertSame(1, OfflineOperation::count()); $this->assertEquals(11, Brands::first()->created_by); $this->assertEquals(1, Brands::first()->business_id);
        $input['name'] = 'Different'; $this->sync($input)->assertStatus(409);
    }
    public function test_update_preserves_the_brand_id_and_linked_products()
    {
        $record = $this->existing(); DB::table('products')->insert(['brand_id' => $record['id']]);
        $input = $this->change($record, 'update') + ['name' => 'Edited', 'description' => 'New description'];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['name' => 'Edited', 'description' => 'New description']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertEquals($record['id'], DB::table('products')->value('brand_id')); $this->assertSame(1, Brands::count());
    }
    public function test_delete_retries_once_and_uses_existing_soft_delete_behavior()
    {
        $record = $this->existing(); DB::table('products')->insert(['brand_id' => $record['id']]); $input = $this->change($record, 'delete');
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['deleted' => true]]); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, Brands::count()); $this->assertSame(1, Brands::withTrashed()->count()); $this->assertSame(1, DB::table('products')->count());
    }
    public function test_repair_setting_is_preserved_and_validated_against_current_module_availability()
    {
        $this->modules->shouldReceive('isModuleInstalled')->with('Repair')->andReturn(true, false);
        $input = $this->operation(); $input['use_for_repair'] = true; $record = $this->sync($input)->assertOk()->assertJson(['record' => ['use_for_repair' => true]])->json('record');
        $edit = $this->change($record, 'update') + ['name' => 'Edited', 'use_for_repair' => false];
        $this->sync($edit)->assertUnprocessable()->assertJsonValidationErrors('use_for_repair'); $this->assertTrue((bool) Brands::first()->use_for_repair);
    }
    public function test_required_values_server_changes_business_and_identity_are_checked()
    {
        $input = $this->operation(); $input['name'] = ''; $this->sync($input)->assertUnprocessable();
        $record = $this->existing(); $delete = $this->change($record, 'delete'); Brands::first()->update(['name' => 'Server change']); $this->sync($delete)->assertStatus(409);
        Brands::first()->update(['business_id' => 2]); $this->sync($delete)->assertNotFound(); $this->withHeaders(['X-Offline-User' => '99']); $this->sync($delete)->assertForbidden();
        $this->assertSame(1, OfflineOperation::count());
    }
    public function test_each_write_rechecks_its_current_brand_permission()
    {
        $record = $this->existing(); auth()->user()->shouldReceive('can')->with('brand.create')->andReturn(false); $this->sync($this->operation())->assertForbidden();
        auth()->user()->shouldReceive('can')->with('brand.update')->andReturn(false); $this->sync($this->change($record, 'update') + ['name' => 'Blocked'])->assertForbidden();
        auth()->user()->shouldReceive('can')->with('brand.delete')->andReturn(false); $this->sync($this->change($record, 'delete'))->assertForbidden(); $this->assertSame(1, Brands::count());
    }
    public function test_normal_list_keeps_original_columns_and_contains_a_matching_version()
    {
        $record = $this->existing(); $request = \Illuminate\Http\Request::create('/brands', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request); $response = app(\App\Http\Controllers\BrandController::class)->index()->getData(true);
        $this->assertArrayNotHasKey('error', $response, json_encode($response)); $this->assertSame('Acme', $response['data'][0][0]); $this->assertSame('Original description', $response['data'][0][1]);
        $this->assertStringContainsString('edit_brand_button', $response['data'][0][2]); $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0][3]), true)['version']);
    }
}
