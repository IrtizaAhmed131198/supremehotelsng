<?php

namespace Tests\Feature;

use App\Business;
use App\Category;
use App\OfflineOperation;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineCategoriesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('business_locations', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->string('name'); $table->string('location_id')->nullable(); });
        Schema::create('categories', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->integer('created_by'); $table->string('category_type'); $table->string('name');
            $table->string('short_code')->nullable(); $table->text('description')->nullable(); $table->integer('parent_id')->default(0);
            $table->text('business_location')->nullable(); $table->string('icon')->nullable(); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->integer('category_id')->nullable(); $table->integer('sub_category_id')->nullable(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]);
        DB::table('business_locations')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Main'], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign']]);
        $actor = \Mockery::mock(User::class)->makePartial(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault(); $actor->shouldReceive('permitted_locations')->andReturn([1]);
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->app->instance(ModuleUtil::class, $modules);
    }
    private function operation(): array { return ['operationId' => (string) Str::uuid(), 'type' => 'category.create', 'targetId' => null, 'version' => null,
        'name' => 'Food', 'short_code' => 'F', 'description' => 'Food items', 'parent_id' => 0, 'business_location' => [1]]; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/categories/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function change(array $record, string $type): array { return ['operationId' => (string) Str::uuid(), 'type' => 'category.'.$type, 'targetId' => $record['id'], 'version' => $record['version']]; }
    public function test_create_and_retry_commit_one_product_category_without_uploading_an_icon()
    {
        $input = $this->operation(); $input['icon'] = 'not-an-upload.jpg'; $first = $this->sync($input)->assertOk();
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Category::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertNull(Category::first()->icon); $this->assertSame('product', Category::first()->category_type); $this->assertEquals(11, Category::first()->created_by);
    }
    public function test_update_preserves_existing_image_and_updates_other_original_fields()
    {
        $record = $this->existing(); Category::first()->update(['icon' => 'uploads/category_icons/existing.png']);
        $record = \App\Services\OfflineCategories::record(Category::first());
        $input = $this->change($record, 'update') + ['name' => 'Drinks', 'short_code' => 'D', 'description' => 'Updated', 'business_location' => [1], 'parent_id' => 0];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['name' => 'Drinks', 'icon' => 'uploads/category_icons/existing.png']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Category::count());
    }
    public function test_subcategories_validate_parent_scope_and_prevent_hierarchy_cycles()
    {
        $parent = $this->existing(); $input = $this->operation(); $input['name'] = 'Tea'; $input['parent_id'] = $parent['id'];
        $child = $this->sync($input)->assertOk()->json('record');
        $bad = $this->operation(); $bad['parent_id'] = $child['id']; $this->sync($bad)->assertUnprocessable();
        $bad = $this->change($parent, 'update') + ['name' => 'Move parent', 'parent_id' => $parent['id'], 'business_location' => [1]]; $this->sync($bad)->assertUnprocessable();
        Category::find($parent['id'])->update(['category_type' => 'contact']); $input['operationId'] = (string) Str::uuid(); $this->sync($input)->assertUnprocessable();
    }
    public function test_delete_rejects_product_and_child_references_and_then_soft_deletes_once()
    {
        $record = $this->existing(); $delete = $this->change($record, 'delete');
        foreach (['category_id', 'sub_category_id'] as $field) { DB::table('products')->delete(); DB::table('products')->insert(['business_id' => 1, $field => $record['id']]); $this->sync($delete)->assertUnprocessable(); }
        DB::table('products')->delete(); $childInput = $this->operation(); $childInput['parent_id'] = $record['id'];
        $child = $this->sync($childInput)->assertOk()->json('record'); $this->sync($delete)->assertUnprocessable();
        $this->sync($this->change($child, 'delete'))->assertOk(); $first = $this->sync($delete)->assertOk(); $this->sync($delete)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, Category::count()); $this->assertSame(2, Category::withTrashed()->count());
    }
    public function test_locations_required_name_and_single_location_default_are_checked()
    {
        $input = $this->operation(); $input['name'] = ''; $this->sync($input)->assertUnprocessable();
        $input = $this->operation(); $input['business_location'] = [2]; $this->sync($input)->assertForbidden();
        $input['business_location'] = []; $this->sync($input)->assertOk()->assertJson(['record' => ['business_location' => [1]]]);
        DB::table('business_locations')->insert(['id' => 3, 'business_id' => 1, 'name' => 'Other']); $input['operationId'] = (string) Str::uuid(); $this->sync($input)->assertUnprocessable();
    }
    public function test_version_business_taxonomy_identity_and_current_permissions_are_enforced()
    {
        $record = $this->existing(); $delete = $this->change($record, 'delete'); Category::first()->update(['name' => 'Server edit']); $this->sync($delete)->assertStatus(409);
        Category::first()->update(['category_type' => 'contact']); $this->sync($delete)->assertNotFound();
        $this->withHeaders(['X-Offline-User' => '99']); $this->sync($delete)->assertForbidden(); $this->withHeaders(['X-Offline-User' => '11']);
        auth()->user()->shouldReceive('can')->with('category.delete')->andReturn(false); $this->sync($delete)->assertForbidden(); $this->assertSame(1, Category::count());
    }
    public function test_original_table_retains_its_columns_and_supplies_a_valid_product_category_snapshot()
    {
        $record = $this->existing(); $request = \Illuminate\Http\Request::create('/taxonomies', 'GET', ['type' => 'product', 'draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request); $response = app(\App\Http\Controllers\TaxonomyController::class)->index()->getData(true);
        $this->assertArrayNotHasKey('error', $response, json_encode($response)); $this->assertSame('Food', $response['data'][0]['name']); $this->assertStringContainsString('Main', $response['data'][0]['location_name']);
        $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0]['offline_meta']), true)['version']);
    }
}
