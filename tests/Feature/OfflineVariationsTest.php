<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\Services\OfflineVariations;
use App\User;
use App\Utils\ModuleUtil;
use App\VariationTemplate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineVariationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(1); $table->timestamps(); });
        Schema::create('variation_templates', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->string('name'); $table->timestamps(); });
        Schema::create('variation_value_templates', function (Blueprint $table) {
            $table->increments('id'); $table->integer('variation_template_id'); $table->string('name'); $table->timestamps();
            $table->foreign('variation_template_id')->references('id')->on('variation_templates')->onDelete('cascade');
        });
        Schema::create('products', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); });
        Schema::create('product_variations', function (Blueprint $table) { $table->increments('id'); $table->integer('product_id'); $table->integer('variation_template_id'); $table->string('name'); $table->timestamps(); });
        Schema::create('variations', function (Blueprint $table) { $table->increments('id'); $table->integer('product_id'); $table->integer('variation_value_id'); $table->string('name'); $table->timestamps(); $table->softDeletes(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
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
        return ['operationId' => (string) Str::uuid(), 'type' => 'variation.create', 'targetId' => null, 'version' => null,
            'name' => 'Size', 'values' => [['id' => null, 'name' => 'Small'], ['id' => null, 'name' => 'Large']]];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/variation-templates/sync', $input); }
    private function existing(): array { return $this->sync($this->operation())->assertOk()->json('record'); }
    private function modify(array $record, string $type = 'variation.update'): array
    {
        $operation = ['operationId' => (string) Str::uuid(), 'type' => $type, 'targetId' => $record['id'], 'version' => $record['version']];
        if ($type === 'variation.update') $operation += ['name' => 'Edited size', 'values' => $record['values']];
        return $operation;
    }

    public function test_create_and_retry_commit_one_template_and_values()
    {
        $input = $this->operation(); $first = $this->sync($input)->assertOk();
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, VariationTemplate::count()); $this->assertSame(2, DB::table('variation_value_templates')->count());
        $this->assertSame(1, OfflineOperation::count());
        $input['name'] = 'Different'; $this->sync($input)->assertStatus(409);
    }

    public function test_update_preserves_ids_and_updates_existing_product_labels()
    {
        $record = $this->existing();
        DB::table('products')->insert(['id' => 1, 'business_id' => 1]);
        DB::table('product_variations')->insert(['product_id' => 1, 'variation_template_id' => $record['id'], 'name' => 'Size']);
        DB::table('variations')->insert(['product_id' => 1, 'variation_value_id' => $record['values'][0]['id'], 'name' => 'Small']);
        $input = $this->modify($record); $input['values'][0]['name'] = 'Mini'; $input['values'][] = ['id' => null, 'name' => 'Medium'];
        $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame('Edited size', DB::table('product_variations')->value('name'));
        $this->assertSame('Mini', DB::table('variations')->value('name'));
        $this->assertSame($record['values'][0]['id'], $first->json('record.values.0.id'));
        $this->assertSame(3, DB::table('variation_value_templates')->count());
    }

    public function test_delete_retries_once_and_refuses_templates_that_are_used()
    {
        $record = $this->existing();
        DB::table('product_variations')->insert(['product_id' => 1, 'variation_template_id' => $record['id'], 'name' => 'Size']);
        $input = $this->modify($record, 'variation.delete');
        $this->sync($input)->assertUnprocessable(); $this->assertSame(1, VariationTemplate::count());
        DB::table('product_variations')->delete();
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['deleted' => true]]);
        $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, VariationTemplate::count()); $this->assertSame(0, DB::table('variation_value_templates')->count());
    }

    public function test_validation_rejects_blank_duplicate_and_foreign_values_without_partial_updates()
    {
        $record = $this->existing(); $input = $this->modify($record);
        $bad = $input; $bad['values'][0]['id'] = 999; $this->sync($bad)->assertUnprocessable();
        $bad = $input; $bad['values'][0]['name'] = ''; $this->sync($bad)->assertUnprocessable();
        $bad = $input; $bad['values'][1]['name'] = 'small'; $this->sync($bad)->assertUnprocessable();
        $bad = $input; array_pop($bad['values']); $this->sync($bad)->assertUnprocessable();
        $this->assertSame('Size', VariationTemplate::first()->name); $this->assertSame(1, OfflineOperation::count());
    }

    public function test_sync_checks_current_version_business_account_and_permissions()
    {
        $record = $this->existing(); $input = $this->modify($record);
        VariationTemplate::first()->update(['name' => 'Server edit']);
        $this->sync($input)->assertStatus(409);
        VariationTemplate::first()->update(['business_id' => 2]); $this->sync($input)->assertNotFound();
        $this->withHeaders(['X-Offline-User' => '99']); $this->sync($input)->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11']);
        auth()->user()->shouldReceive('can')->with('product.update')->andReturn(false); $this->sync($input)->assertForbidden();
        $this->assertSame('Server edit', VariationTemplate::first()->name);
    }

    public function test_normal_table_keeps_the_first_three_columns_and_includes_a_valid_offline_record()
    {
        $record = $this->existing();
        $request = \Illuminate\Http\Request::create('/variation-templates', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $response = app(\App\Http\Controllers\VariationTemplateController::class)->index()->getData(true);
        $this->assertSame('Size', $response['data'][0][0]); $this->assertSame('Small, Large', $response['data'][0][1]);
        $this->assertStringContainsString('edit_variation_button', $response['data'][0][2]);
        $metadata = json_decode(base64_decode($response['data'][0][3]), true);
        $this->assertSame($record['version'], $metadata['version']);
    }
}
