<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\Services\OfflineHrmSalesTargets;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Essentials\Entities\EssentialsUserSalesTarget;
use Tests\TestCase;

class OfflineHrmSalesTargetsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        Schema::create('business', function (Blueprint $table) { $table->increments('id'); $table->boolean('is_active')->default(true); $table->timestamps(); });
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->string('user_type')->default('user'); $table->boolean('allow_login')->default(true);
            $table->string('surname')->nullable(); $table->string('first_name'); $table->string('last_name')->nullable(); $table->string('username'); $table->string('email'); $table->timestamps(); $table->softDeletes();
        });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        Schema::create('essentials_user_sales_targets', function (Blueprint $table) {
            $table->increments('id'); $table->integer('user_id'); $table->decimal('target_start', 22, 4); $table->decimal('target_end', 22, 4); $table->decimal('commission_percent', 22, 4); $table->timestamps();
        });
        $business = Business::create(['is_active' => 1]);
        DB::table('users')->insert([['id' => 21, 'business_id' => 1, 'first_name' => 'Reception', 'username' => 'reception', 'email' => 'reception@example.test'],
            ['id' => 22, 'business_id' => 2, 'first_name' => 'Foreign', 'username' => 'foreign', 'email' => 'foreign@example.test']]);
        $actor = \Mockery::mock(User::class)->makePartial(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault(); $this->be($actor);
        $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.']]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('hasThePermissionInSubscription')->andReturn(false)->byDefault();
        $this->app->instance(ModuleUtil::class, $modules);
    }

    private function input(): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'hrm-sales-target.save', 'targetId' => 21,
            'version' => OfflineHrmSalesTargets::record(User::findOrFail(21))['version'],
            'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.'],
            'form' => ['edit_target' => [], 'sales_amount_start' => ['1,000', '0'], 'sales_amount_end' => ['2,000', '0'], 'commission' => ['5.5', '0']]];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/hrm-sales-targets/sync', $input); }

    public function test_native_logic_formats_numbers_skips_blank_ranges_and_retries_once()
    {
        $input = $this->input(); $response = $this->sync($input)->assertOk();
        $this->assertSame(1, EssentialsUserSalesTarget::count());
        $target = EssentialsUserSalesTarget::first();
        $this->assertEquals(1000, $target->target_start); $this->assertEquals(2000, $target->target_end); $this->assertEquals(5.5, $target->commission_percent);
        $this->assertStringContainsString('id="target_table"', $response->json('record.modal'));
        $this->assertStringNotContainsString('value="'.csrf_token().'"', $response->json('record.modal'));
        $this->sync($input)->assertOk()->assertExactJson($response->json());
        $this->assertSame(1, EssentialsUserSalesTarget::count()); $this->assertSame(1, OfflineOperation::count());
        $input['form']['commission'][0] = '9'; $this->sync($input)->assertStatus(409);
    }

    public function test_existing_ranges_update_and_remove_using_the_original_save_method()
    {
        $this->sync($this->input())->assertOk(); $target = EssentialsUserSalesTarget::first();
        $input = $this->input();
        $input['form'] = ['edit_target' => [$target->id => ['target_start' => '0', 'target_end' => '3,500', 'commission_percent' => '7']],
            'sales_amount_start' => ['3,501'], 'sales_amount_end' => ['9,000'], 'commission' => ['12']];
        $this->sync($input)->assertOk();
        $this->assertEquals(3500, $target->fresh()->target_end); $this->assertEquals(7, $target->fresh()->commission_percent); $this->assertSame(2, EssentialsUserSalesTarget::count());
        $remove = $this->input(); $remove['form'] = ['sales_amount_start' => [], 'sales_amount_end' => [], 'commission' => []];
        $this->sync($remove)->assertOk(); $this->assertSame(0, EssentialsUserSalesTarget::count());
    }

    public function test_versions_foreign_users_foreign_ranges_currency_and_identity_are_checked()
    {
        $input = $this->input(); EssentialsUserSalesTarget::create(['user_id' => 21, 'target_start' => 0, 'target_end' => 500, 'commission_percent' => 2]);
        $this->sync($input)->assertStatus(409);
        $input = $this->input(); $input['targetId'] = 22; $this->sync($input)->assertNotFound();
        $input = $this->input(); $input['form']['edit_target'][999] = ['target_start' => '0', 'target_end' => '100', 'commission_percent' => '2'];
        $this->sync($input)->assertUnprocessable();
        $input = $this->input(); $input['currency']['decimal_separator'] = ','; $this->sync($input)->assertStatus(409);
        $this->withHeaders(['X-Offline-User' => '99']); $this->sync($this->input())->assertForbidden();
        $this->assertSame(1, EssentialsUserSalesTarget::count()); $this->assertSame(0, OfflineOperation::count());
    }

    public function test_permission_and_bundle_match_the_original_user_list_and_modal()
    {
        $bundle = OfflineHrmSalesTargets::bundle(auth()->user());
        $this->assertCount(1, $bundle['records']); $this->assertSame(21, $bundle['records'][0]['id']);
        $this->assertStringContainsString('btn btn-xs btn-primary btn-modal', $bundle['records'][0]['action']);
        $this->assertStringContainsString('sales_amount_start[]', $bundle['records'][0]['modal']);
        auth()->user()->shouldReceive('can')->andReturn(false);
        $this->sync($this->input())->assertForbidden();
    }
}
