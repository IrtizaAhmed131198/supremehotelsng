<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\SellingPriceGroup;
use App\Services\OfflinePriceGroups;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflinePriceGroupsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(1); $table->timestamps(); });
        Schema::create('selling_price_groups', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->string('name'); $table->text('description')->nullable();
            $table->boolean('is_active')->default(true); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('variation_group_prices', function (Blueprint $table) { $table->increments('id'); $table->integer('price_group_id'); $table->decimal('price_inc_tax'); });
        (require database_path('migrations/2017_07_26_083429_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $business = Business::create(['is_active' => 1]);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault();
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial();
        $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull();
        $this->app->instance(ModuleUtil::class, $modules);
    }
    private function operation(): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'priceGroup.create', 'targetId' => null, 'version' => null,
            'name' => 'Wholesale', 'description' => 'Bulk customers', 'is_active' => true];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/selling-price-group/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function change(array $record, string $type): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'priceGroup.'.$type, 'targetId' => $record['id'], 'version' => $record['version']];
    }
    public function test_create_and_retry_create_one_group_permission_and_ledger_record()
    {
        $input = $this->operation(); $first = $this->sync($input)->assertOk();
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, SellingPriceGroup::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertSame('selling_price_group.'.$first->json('record.id'), DB::table('permissions')->value('name'));
        $input['name'] = 'Changed'; $this->sync($input)->assertStatus(409);
    }
    public function test_edit_updates_name_and_description_without_changing_linked_prices()
    {
        $record = $this->existing(); DB::table('variation_group_prices')->insert(['price_group_id' => $record['id'], 'price_inc_tax' => 123]);
        $input = $this->change($record, 'update') + ['name' => 'Trade', 'description' => 'Updated'];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['name' => 'Trade', 'description' => 'Updated']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertEquals(123, DB::table('variation_group_prices')->value('price_inc_tax'));
        $this->assertSame(1, SellingPriceGroup::count());
    }
    public function test_status_sync_sets_a_desired_state_and_retry_does_not_toggle_it_back()
    {
        $record = $this->existing(); $input = $this->change($record, 'status') + ['is_active' => false];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['is_active' => false]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertFalse((bool) SellingPriceGroup::first()->is_active);
        $input = $this->change($first->json('record'), 'status') + ['is_active' => true];
        $this->sync($input)->assertOk()->assertJson(['record' => ['is_active' => true]]);
    }
    public function test_delete_soft_deletes_once_and_keeps_linked_prices_and_permissions()
    {
        $record = $this->existing(); DB::table('variation_group_prices')->insert(['price_group_id' => $record['id'], 'price_inc_tax' => 50]);
        $input = $this->change($record, 'delete'); $first = $this->sync($input)->assertOk()->assertJson(['record' => ['deleted' => true]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, SellingPriceGroup::count()); $this->assertSame(1, SellingPriceGroup::withTrashed()->count());
        $this->assertSame(1, DB::table('variation_group_prices')->count()); $this->assertSame(1, DB::table('permissions')->count());
    }
    public function test_required_values_current_version_ownership_and_identity_are_checked()
    {
        $bad = $this->operation(); $bad['name'] = ''; $this->sync($bad)->assertUnprocessable();
        $record = $this->existing(); $input = $this->change($record, 'status') + ['is_active' => false];
        SellingPriceGroup::first()->update(['description' => 'Server change']); $this->sync($input)->assertStatus(409);
        SellingPriceGroup::first()->update(['business_id' => 2]); $this->sync($input)->assertNotFound();
        $this->withHeaders(['X-Offline-Business' => '2']); $this->sync($input)->assertForbidden();
        $this->assertSame(1, OfflineOperation::count());
    }
    public function test_permissions_match_existing_create_update_delete_and_status_actions()
    {
        $record = $this->existing();
        auth()->user()->shouldReceive('can')->with('product.update')->andReturn(false);
        $this->sync($this->change($record, 'update') + ['name' => 'Blocked'])->assertForbidden();
        auth()->user()->shouldReceive('can')->with('product.create')->andReturn(false);
        $this->sync($this->change($record, 'delete'))->assertForbidden();
        $this->sync($this->change($record, 'status') + ['is_active' => false])->assertForbidden();
        $this->sync($this->operation())->assertForbidden();
        $this->assertSame(1, SellingPriceGroup::count());
    }
    public function test_normal_table_retains_original_columns_and_supplies_an_exact_version()
    {
        $record = $this->existing();
        $request = \Illuminate\Http\Request::create('/selling-price-group', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $response = app(\App\Http\Controllers\SellingPriceGroupController::class)->index()->getData(true);
        $this->assertSame('Wholesale', $response['data'][0][0]); $this->assertSame('Bulk customers', $response['data'][0][1]);
        $this->assertStringContainsString('activate_deactivate_spg', $response['data'][0][2]);
        $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0][3]), true)['version']);
    }
}
