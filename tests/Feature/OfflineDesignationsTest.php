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

class OfflineDesignationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('business_locations', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->string('name'); $table->string('location_id')->nullable(); $table->boolean('is_active')->default(true); });
        Schema::create('categories', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->integer('created_by'); $table->string('category_type'); $table->string('name');
            $table->string('short_code')->nullable(); $table->text('description')->nullable(); $table->integer('parent_id')->default(0);
            $table->text('business_location')->nullable(); $table->string('icon')->nullable(); $table->timestamps(); $table->softDeletes();
        });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]);
        DB::table('business_locations')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Main'], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign']]);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', $business);
        $actor->shouldReceive('can')->andReturn(true);
        $actor->shouldReceive('permitted_locations')->andReturn('all');
        $this->be($actor);
        $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial();
        $modules->shouldReceive('isSubscribed')->andReturn(true);
        $modules->shouldReceive('notAllowedInDemo')->andReturnNull();
        $modules->shouldReceive('getTaxonomyData')->with('hrm_designation')->andReturn(['heading' => 'Designations']);
        $this->app->instance(ModuleUtil::class, $modules);
    }

    private function createInput(): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'designation.create', 'name' => 'Reception',
            'short_code' => 'REC', 'description' => 'Front desk', 'business_location' => []];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/designations/sync', $input); }
    private function change(array $record, string $action): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'designation.'.$action, 'targetId' => $record['id'], 'version' => $record['version']];
    }

    public function test_full_crud_is_idempotent_and_keeps_designation_type_and_icon()
    {
        $input = $this->createInput();
        $first = $this->sync($input)->assertOk();
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame('hrm_designation', Category::first()->category_type);
        $this->assertSame(11, Category::first()->created_by);
        Category::first()->update(['icon' => 'uploads/category_icons/existing.png']);
        $record = \App\Services\OfflineCategories::record(Category::first());
        $update = $this->change($record, 'update') + ['name' => 'Housekeeping', 'short_code' => 'HK', 'description' => 'Rooms', 'business_location' => [1]];
        $updated = $this->sync($update)->assertOk()->assertJson(['record' => ['name' => 'Housekeeping', 'icon' => 'uploads/category_icons/existing.png']]);
        $this->sync($update)->assertOk()->assertExactJson($updated->json());
        $delete = $this->change($updated->json('record'), 'delete');
        $deleted = $this->sync($delete)->assertOk();
        $this->sync($delete)->assertOk()->assertExactJson($deleted->json());
        $this->assertSame(0, Category::count());
        $this->assertSame(1, Category::withTrashed()->count());
        $this->assertSame(3, OfflineOperation::count());
    }

    public function test_versions_business_taxonomy_and_operation_fingerprints_are_checked()
    {
        $input = $this->createInput();
        $record = $this->sync($input)->assertOk()->json('record');
        $this->sync(array_replace($input, ['name' => 'Different']))->assertStatus(409);
        $delete = $this->change($record, 'delete');
        Category::first()->update(['name' => 'Server change']);
        $this->sync($delete)->assertStatus(409);
        Category::first()->update(['category_type' => 'product']);
        $this->sync($delete)->assertNotFound();
        Category::first()->update(['category_type' => 'hrm_designation', 'business_id' => 2]);
        $this->sync($delete)->assertNotFound();
        $this->assertSame(1, Category::count());
    }

    public function test_identity_and_validation_reject_bad_writes()
    {
        $this->sync(array_replace($this->createInput(), ['name' => '']))->assertUnprocessable();
        $this->sync(array_replace($this->createInput(), ['business_location' => [2]]))->assertUnprocessable();
        $this->withHeaders(['X-Offline-User' => '99']);
        $this->sync($this->createInput())->assertForbidden();
        $this->assertSame(0, Category::count());
    }

    public function test_index_create_and_edit_return_route_pages_with_complete_scoped_data()
    {
        $record = $this->sync($this->createInput())->assertOk()->json('record');
        Category::create(['business_id' => 2, 'created_by' => 22, 'name' => 'Foreign', 'category_type' => 'hrm_designation']);
        $request = \Illuminate\Http\Request::create('/taxonomies?type=hrm_designation');
        $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $controller = app(\App\Http\Controllers\TaxonomyController::class);
        foreach ([$controller->index(), $controller->create(), $controller->edit($record['id'])] as $view) {
            $this->assertSame('taxonomy.designations', $view->name());
            $this->assertCount(1, $view->getData()['designation_data']['records']);
            $this->assertSame('Reception', $view->getData()['designation_data']['records'][0]['name']);
        }
    }
}
