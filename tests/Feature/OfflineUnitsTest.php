<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\Unit;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineUnitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('units', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->integer('created_by');
            $table->string('actual_name'); $table->string('short_name'); $table->boolean('allow_decimal');
            $table->integer('base_unit_id')->nullable(); $table->decimal('base_unit_multiplier', 22, 4)->nullable(); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id');
            $table->integer('unit_id')->nullable(); $table->integer('secondary_unit_id')->nullable(); $table->text('sub_unit_ids')->nullable(); });
        (require database_path('migrations/2017_07_26_083429_create_permission_tables.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        \Illuminate\Support\Facades\Gate::before(fn () => true);
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault();
        $actor->shouldReceive('checkPermissionTo')->andReturn(true);
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1]]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true);
        $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->app->instance(ModuleUtil::class, $modules);
    }
    private function operation(): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'unit.create', 'targetId' => null, 'version' => null,
            'actual_name' => 'Piece', 'short_name' => 'pc', 'allow_decimal' => false, 'base_unit_id' => null, 'base_unit_multiplier' => null];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/units/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function change(array $record, string $type): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'unit.'.$type, 'targetId' => $record['id'], 'version' => $record['version']];
    }
    public function test_create_and_retry_preserve_one_unit_and_actor_identity()
    {
        $input = $this->operation(); $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Unit::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(11, Unit::first()->created_by); $this->assertEquals(1, Unit::first()->business_id);
        $input['actual_name'] = 'Changed'; $this->sync($input)->assertStatus(409);
    }
    public function test_edit_updates_original_fields_and_retains_the_same_id()
    {
        $record = $this->existing(); $input = $this->change($record, 'update') + ['actual_name' => 'Pieces', 'short_name' => 'pcs', 'allow_decimal' => true];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['id' => $record['id'], 'actual_name' => 'Pieces', 'short_name' => 'pcs', 'allow_decimal' => true]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Unit::count());
    }
    public function test_base_units_and_positive_multipliers_are_validated_with_business_ownership()
    {
        $base = $this->existing(); $input = $this->operation(); $input['actual_name'] = 'Box'; $input['base_unit_id'] = $base['id']; $input['base_unit_multiplier'] = 12;
        $child = $this->sync($input)->assertOk()->assertJson(['record' => ['base_unit_multiplier' => 12]])->json('record');
        $bad = $this->operation(); $bad['base_unit_id'] = $child['id']; $bad['base_unit_multiplier'] = 2; $this->sync($bad)->assertUnprocessable();
        $bad['base_unit_id'] = $base['id']; $bad['base_unit_multiplier'] = 0; $this->sync($bad)->assertUnprocessable();
        Unit::find($base['id'])->update(['business_id' => 2]); $bad['base_unit_multiplier'] = 3; $this->sync($bad)->assertUnprocessable();
    }
    public function test_delete_is_soft_and_used_or_dependent_units_are_preserved()
    {
        $record = $this->existing(); $delete = $this->change($record, 'delete');
        foreach ([['unit_id' => $record['id']], ['secondary_unit_id' => $record['id']], ['sub_unit_ids' => json_encode([$record['id']])], ['sub_unit_ids' => json_encode([(string) $record['id']])]] as $fields) {
            DB::table('products')->delete(); DB::table('products')->insert($fields + ['business_id' => 1]);
            $this->sync($delete)->assertUnprocessable(); $this->assertSame(1, Unit::count());
        }
        DB::table('products')->delete();
        $child = $this->operation(); $child['base_unit_id'] = $record['id']; $child['base_unit_multiplier'] = 2;
        $derived = $this->sync($child)->assertOk()->json('record'); $this->sync($delete)->assertUnprocessable();
        $this->sync($this->change($derived, 'delete'))->assertOk();
        $first = $this->sync($delete)->assertOk()->assertJson(['record' => ['deleted' => true]]);
        $this->sync($delete)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, Unit::count()); $this->assertSame(2, Unit::withTrashed()->count());
    }
    public function test_unit_already_used_by_products_cannot_have_its_conversion_changed_offline()
    {
        $base = $this->existing(); $input = $this->operation(); $input['base_unit_id'] = $base['id']; $input['base_unit_multiplier'] = 12;
        $child = $this->sync($input)->assertOk()->json('record');
        DB::table('products')->insert(['business_id' => 1, 'unit_id' => $child['id']]);
        $edit = $this->change($child, 'update') + ['actual_name' => 'Box', 'short_name' => 'bx', 'allow_decimal' => false, 'base_unit_id' => $base['id'], 'base_unit_multiplier' => 24];
        $this->sync($edit)->assertUnprocessable(); $this->assertEquals(12, Unit::find($child['id'])->base_unit_multiplier);
    }
    public function test_name_decimal_version_account_and_permissions_are_rechecked()
    {
        $bad = $this->operation(); $bad['short_name'] = ''; $this->sync($bad)->assertUnprocessable();
        $bad = $this->operation(); $bad['allow_decimal'] = 'unknown'; $this->sync($bad)->assertUnprocessable();
        $record = $this->existing(); $delete = $this->change($record, 'delete'); Unit::first()->update(['actual_name' => 'Server change']);
        $this->sync($delete)->assertStatus(409); Unit::first()->update(['business_id' => 2]); $this->sync($delete)->assertNotFound();
        $this->withHeaders(['X-Offline-User' => '99']); $this->sync($delete)->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11']); auth()->user()->shouldReceive('can')->with('unit.delete')->andReturn(false); $this->sync($delete)->assertForbidden();
    }
    public function test_normal_list_columns_are_unchanged_and_offline_version_matches_sync()
    {
        $record = $this->existing();
        $request = \Illuminate\Http\Request::create('/units', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $response = app(\App\Http\Controllers\UnitController::class)->index()->getData(true);
        $this->assertArrayNotHasKey('error', $response, json_encode($response));
        $this->assertSame('Piece', $response['data'][0]['actual_name']); $this->assertSame('pc', $response['data'][0]['short_name']);
        $this->assertStringContainsString('edit_unit_button', $response['data'][0]['action']);
        $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0]['offline_meta']), true)['version']);
    }
}
