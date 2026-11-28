<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\User;
use App\Warranty;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineWarrantiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('warranties', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->string('name'); $table->text('description')->nullable(); $table->integer('duration'); $table->string('duration_type'); $table->timestamps(); });
        Schema::create('products', function (Blueprint $table) { $table->increments('id'); $table->integer('warranty_id'); });
        Schema::create('sell_line_warranties', function (Blueprint $table) { $table->integer('sell_line_id'); $table->integer('warranty_id'); });
        Schema::create('transactions', function (Blueprint $table) { $table->increments('id'); $table->integer('repair_warranty_id')->nullable(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]); $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault();
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->app->instance(ModuleUtil::class, $modules);
    }
    private function operation(): array { return ['operationId' => (string) Str::uuid(), 'type' => 'warranty.create', 'targetId' => null, 'version' => null, 'name' => 'Standard', 'description' => 'Cover', 'duration' => 12, 'duration_type' => 'months']; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/warranties/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function change(array $record, string $type): array { return ['operationId' => (string) Str::uuid(), 'type' => 'warranty.'.$type, 'targetId' => $record['id'], 'version' => $record['version']]; }
    public function test_create_and_retry_commit_one_warranty_with_duration_fields()
    {
        $input = $this->operation(); $first = $this->sync($input)->assertOk()->assertJson(['record' => ['duration' => 12, 'duration_type' => 'months']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Warranty::count()); $this->assertSame(1, OfflineOperation::count());
        $input['name'] = 'Changed'; $this->sync($input)->assertStatus(409);
    }
    public function test_edit_preserves_id_and_updates_all_existing_fields_once()
    {
        $record = $this->existing(); $input = $this->change($record, 'update') + ['name' => 'Extended', 'description' => 'Updated cover', 'duration' => 2, 'duration_type' => 'years'];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['id' => $record['id'], 'name' => 'Extended', 'description' => 'Updated cover', 'duration' => 2, 'duration_type' => 'years']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Warranty::count());
    }
    public function test_required_name_and_positive_integer_duration_and_type_are_enforced()
    {
        foreach ([['name' => ''], ['duration' => 0], ['duration' => -1], ['duration' => 1.5], ['duration_type' => 'weeks']] as $extra) $this->sync(array_merge($this->operation(), $extra))->assertUnprocessable();
        $this->assertSame(0, Warranty::count()); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_used_warranties_cannot_be_deleted_and_unused_deletion_retries_once()
    {
        $record = $this->existing(); $input = $this->change($record, 'delete');
        DB::table('products')->insert(['warranty_id' => $record['id']]); $this->sync($input)->assertUnprocessable(); DB::table('products')->delete();
        DB::table('sell_line_warranties')->insert(['sell_line_id' => 1, 'warranty_id' => $record['id']]); $this->sync($input)->assertUnprocessable(); DB::table('sell_line_warranties')->delete();
        DB::table('transactions')->insert(['repair_warranty_id' => $record['id']]); $this->sync($input)->assertUnprocessable(); DB::table('transactions')->delete();
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['deleted' => true]]); $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(0, Warranty::count());
    }
    public function test_version_business_identity_and_delete_permission_are_rechecked()
    {
        $record = $this->existing(); $input = $this->change($record, 'delete'); Warranty::first()->update(['name' => 'Server change']); $this->sync($input)->assertStatus(409);
        Warranty::first()->update(['business_id' => 2]); $this->sync($input)->assertNotFound(); $this->withHeaders(['X-Offline-User' => '99']); $this->sync($input)->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11']); auth()->user()->shouldReceive('can')->with('product.delete')->andReturn(false); $this->sync($input)->assertForbidden();
    }
    public function test_normal_list_keeps_its_edit_only_action_and_provides_a_valid_offline_snapshot()
    {
        $record = $this->existing(); $request = \Illuminate\Http\Request::create('/warranties', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request); $response = app(\App\Http\Controllers\WarrantyController::class)->index()->getData(true);
        $this->assertArrayNotHasKey('error', $response, json_encode($response)); $this->assertSame('Standard', $response['data'][0]['name']);
        $this->assertStringContainsString('btn-modal', $response['data'][0]['action']); $this->assertStringNotContainsString('delete', $response['data'][0]['action']);
        $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0]['offline_meta']), true)['version']);
    }
    public function test_online_delete_uses_the_same_ownership_and_reference_checks_without_new_controls()
    {
        $record = $this->existing(); $controller = app(\App\Http\Controllers\WarrantyController::class);
        $request = \Illuminate\Http\Request::create('/warranties/'.$record['id'], 'DELETE'); $request->setUserResolver(fn () => auth()->user());
        $response = $controller->destroy($request, $record['id']); $this->assertTrue($response->getData(true)['success']); $this->assertSame(0, Warranty::count());
        $source = file_get_contents(resource_path('views/warranties/index.blade.php')); $this->assertStringNotContainsString('delete_warranty_button', $source);
    }
}
