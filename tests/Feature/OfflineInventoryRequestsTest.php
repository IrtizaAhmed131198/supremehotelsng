<?php
namespace Tests\Feature;

use App\{Business, InventoryRequest, OfflineOperation, User};
use App\Services\OfflineInventoryRequests;
use App\Utils\{ModuleUtil, ProductUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineInventoryRequestsTest extends TestCase
{
    private array $guardableColumns = [];
    protected function setUp(): void
    {
        parent::setUp();
        // Eloquent caches table columns statically; these minimal schemas must not affect other fixture databases.
        $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $property->setAccessible(true); $this->guardableColumns = $property->getValue(); $property->setValue(null, []);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('surname')->nullable(); $t->string('first_name'); $t->string('last_name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('products', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->string('type'); $t->integer('category_id')->nullable(); $t->boolean('is_inactive')->default(false); $t->boolean('enable_stock')->default(true); $t->timestamps(); });
        Schema::create('product_locations', function (Blueprint $t) { $t->integer('product_id'); $t->integer('location_id'); });
        Schema::create('variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->integer('product_variation_id')->default(1); $t->string('name'); $t->string('sub_sku'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('variation_location_details', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->integer('product_variation_id')->default(1); $t->integer('variation_id'); $t->integer('location_id'); $t->decimal('qty_available', 22, 4)->default(0); $t->timestamps(); });
        Schema::create('inventory_requests', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('request_number')->unique(); $t->integer('source_location_id'); $t->integer('destination_location_id'); $t->integer('requested_by'); $t->integer('approved_by')->nullable(); $t->integer('accepted_by')->nullable(); $t->string('status'); $t->text('notes')->nullable(); $t->text('rejection_reason')->nullable(); $t->timestamps(); });
        Schema::create('inventory_request_lines', function (Blueprint $t) { $t->increments('id'); $t->integer('inventory_request_id'); $t->integer('product_id'); $t->integer('variation_id'); $t->decimal('quantity_requested', 22, 4); $t->decimal('quantity_approved', 22, 4)->default(0); $t->decimal('quantity_received', 22, 4)->default(0); $t->timestamps(); });
        Schema::create('transactions', function (Blueprint $t) { $t->increments('id'); foreach (['business_id', 'location_id', 'created_by'] as $f) $t->integer($f); foreach (['type', 'status', 'payment_status', 'ref_no'] as $f) $t->string($f); $t->dateTime('transaction_date'); $t->decimal('total_before_tax')->default(0); $t->decimal('final_total')->default(0); $t->integer('transfer_parent_id')->nullable(); $t->timestamps(); });
        foreach (['transaction_sell_lines', 'purchase_lines'] as $name) Schema::create($name, function (Blueprint $t) use ($name) { $t->increments('id'); foreach (['transaction_id', 'product_id', 'variation_id'] as $f) $t->integer($f); $t->decimal('quantity', 22, 4); $t->decimal('item_tax')->default(0); foreach ($name === 'purchase_lines' ? ['purchase_price', 'purchase_price_inc_tax'] : ['unit_price', 'unit_price_inc_tax'] as $f) $t->decimal($f)->default(0); $t->timestamps(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]);
        DB::table('business_locations')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Source'], ['id' => 2, 'business_id' => 1, 'name' => 'Destination'], ['id' => 3, 'business_id' => 2, 'name' => 'Foreign']]);
        DB::table('users')->insert(['id' => 11, 'business_id' => 1, 'first_name' => 'Actor']);
        DB::table('products')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Tea', 'type' => 'single', 'category_id' => 1], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign', 'type' => 'single', 'category_id' => 1]]);
        DB::table('product_locations')->insert([['product_id' => 1, 'location_id' => 1], ['product_id' => 2, 'location_id' => 3]]);
        DB::table('variations')->insert([['id' => 1, 'product_id' => 1, 'name' => 'DUMMY', 'sub_sku' => 'TEA'], ['id' => 2, 'product_id' => 2, 'name' => 'DUMMY', 'sub_sku' => 'FOREIGN']]);
        DB::table('variation_location_details')->insert(['product_id' => 1, 'variation_id' => 1, 'location_id' => 1, 'qty_available' => 10]);
        $actor = \Mockery::mock(User::class)->makePartial(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'first_name' => 'Actor', 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault(); $actor->shouldReceive('permitted_locations')->andReturn([1, 2])->byDefault();
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'business' => ['date_format' => 'd/m/Y', 'time_format' => 24], 'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.', 'symbol' => 'Rs']]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $this->app->instance(ModuleUtil::class, $modules);
        $controller = \Mockery::mock(\App\Http\Controllers\InventoryRequestController::class, [app(ProductUtil::class), app(TransactionUtil::class), $modules])->makePartial(); $controller->shouldReceive('notifyInventoryRequestUsers')->andReturnNull(); $this->app->instance(\App\Http\Controllers\InventoryRequestController::class, $controller);
    }
    protected function tearDown(): void
    {
        try { parent::tearDown(); }
        finally { $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $property->setAccessible(true); $property->setValue(null, $this->guardableColumns); }
    }
    private function createInput(): array { return ['operationId' => (string) Str::uuid(), 'type' => 'inventory.create', 'form' => ['source_location_id' => 1, 'destination_location_id' => 2, 'notes' => 'Kitchen request', 'products' => [['product_id' => 1, 'variation_id' => 1, 'quantity' => 4]]]]; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/inventory-requests/sync', $input); }
    private function existing(): array { return $this->sync($this->createInput())->assertOk()->json('record'); }
    private function change(array $record, string $action, array $form = []): array { return ['operationId' => (string) Str::uuid(), 'type' => 'inventory.'.$action, 'targetId' => $record['id'], 'version' => $record['version'], 'form' => $form]; }
    private function approve(array $record, float $qty = 4): array { return $this->sync($this->change($record, 'approve', ['status' => 'Approved', 'approved_lines' => [1 => $qty]]))->assertOk()->json('record'); }
    public function test_create_retry_and_changed_operation_id_are_idempotent_without_stock_changes()
    {
        $input = $this->createInput(); $first = $this->sync($input)->assertOk()->assertJson(['record' => ['status' => 'Pending Approval']]); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, InventoryRequest::count()); $this->assertSame(1, OfflineOperation::count()); $this->assertSame(0, DB::table('transactions')->count()); $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
        $input['form']['notes'] = 'Changed'; $this->sync($input)->assertStatus(409);
    }
    public function test_pending_update_delete_and_delete_retry_preserve_ownership_and_versions()
    {
        $record = $this->existing(); $form = $this->createInput()['form']; $form['products'][0]['quantity'] = 2; $form['notes'] = 'Edited';
        $updated = $this->sync($this->change($record, 'update', $form))->assertOk()->assertJson(['record' => ['notes' => 'Edited']])->json('record');
        $this->assertEquals(2, $updated['lines'][0]['quantity_requested']); $this->sync($this->change($record, 'delete'))->assertStatus(409);
        $input = $this->change($updated, 'delete'); $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(0, InventoryRequest::count()); $this->assertSame(0, DB::table('inventory_request_lines')->count());
    }
    public function test_review_rejection_partial_quantities_and_unrelated_lines_are_validated()
    {
        $record = $this->existing();
        foreach ([['status' => 'Approved', 'approved_lines' => [999 => 1]], ['status' => 'Approved', 'approved_lines' => [1 => 5]], ['status' => 'Approved', 'approved_lines' => [1 => 0]], ['status' => 'Rejected', 'rejection_reason' => '']] as $form) $this->sync($this->change($record, 'approve', $form))->assertUnprocessable();
        $partial = $this->approve($record, 2); $this->assertSame('Partially Approved', $partial['status']); $this->sync($this->change($partial, 'delete'))->assertStatus(409);
        $other = $this->existing(); $this->sync($this->change($other, 'approve', ['status' => 'Rejected', 'rejection_reason' => 'Reserved']))->assertOk()->assertJson(['record' => ['status' => 'Rejected', 'rejection_reason' => 'Reserved']]);
        $this->assertSame(0, DB::table('transactions')->count());
    }
    public function test_acceptance_transfers_stock_and_creates_transfer_lines_exactly_once()
    {
        $record = $this->approve($this->existing()); $input = $this->change($record, 'accept'); $first = $this->sync($input)->assertOk()->assertJson(['record' => ['status' => 'Completed']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(2, DB::table('transactions')->count()); $this->assertSame(1, DB::table('transaction_sell_lines')->count()); $this->assertSame(1, DB::table('purchase_lines')->count());
        $this->assertEquals(6, DB::table('variation_location_details')->where('location_id', 1)->value('qty_available')); $this->assertEquals(4, DB::table('variation_location_details')->where('location_id', 2)->value('qty_available'));
        $this->assertEquals(4, DB::table('inventory_request_lines')->value('quantity_received'));
        $this->sync($this->change($first->json('record'), 'accept'))->assertStatus(409); $this->assertSame(2, DB::table('transactions')->count());
    }
    public function test_changed_stock_before_acceptance_rolls_back_status_and_creates_no_transactions()
    {
        $record = $this->approve($this->existing()); DB::table('variation_location_details')->where('location_id', 1)->update(['qty_available' => 1]);
        $this->sync($this->change($record, 'accept'))->assertUnprocessable(); $this->assertSame('Approved', InventoryRequest::first()->status); $this->assertSame(0, DB::table('transactions')->count()); $this->assertSame(2, OfflineOperation::count());
    }
    public function test_identity_business_locations_product_variations_and_permissions_are_checked()
    {
        $input = $this->createInput(); $input['form']['destination_location_id'] = 3; $this->sync($input)->assertForbidden();
        $input = $this->createInput(); $input['form']['products'][0]['variation_id'] = 2; $this->sync($input)->assertUnprocessable();
        $input = $this->createInput(); $input['form']['destination_location_id'] = 1; $this->sync($input)->assertUnprocessable();
        $record = $this->existing(); $this->withHeaders(['X-Offline-User' => '99']); $this->sync($this->change($record, 'delete'))->assertForbidden(); $this->withHeaders(['X-Offline-User' => '11']);
        auth()->user()->shouldReceive('can')->with('inventory_request.approve')->andReturn(false); $this->sync($this->change($record, 'approve', ['status' => 'Rejected', 'rejection_reason' => 'Denied']))->assertForbidden();
        InventoryRequest::first()->update(['business_id' => 2]); $this->sync($this->change($record, 'delete'))->assertNotFound();
    }
    public function test_current_location_scope_is_rechecked_and_picker_contains_only_owned_source_variations()
    {
        $batch = OfflineInventoryRequests::productsBatch(auth()->user(), 0); $this->assertSame(1, $batch['recordsFiltered']); $this->assertSame(1, $batch['data'][0]['offline_meta']['product_id']);
        $record = $this->existing(); auth()->user()->shouldReceive('permitted_locations')->andReturn([2]);
        $this->sync($this->change($record, 'approve', ['status' => 'Rejected', 'rejection_reason' => 'No access']))->assertForbidden();
        $this->assertSame(0, OfflineInventoryRequests::productsBatch(auth()->user(), 0)['recordsFiltered']);
    }
    public function test_original_list_supplies_full_snapshot_and_preserves_existing_actions_without_delete_button()
    {
        $record = $this->existing(); $request = \Illuminate\Http\Request::create('/inventory-requests', 'GET', ['draw' => 1, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']); $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $response = app(\App\Http\Controllers\InventoryRequestController::class)->index()->getData(true); $this->assertArrayNotHasKey('error', $response, json_encode($response));
        $this->assertStringContainsString('Approve / Reject', $response['data'][0]['action']); $this->assertStringNotContainsString('delete', $response['data'][0]['action']);
        $this->assertSame($record['version'], json_decode(base64_decode($response['data'][0]['offline_meta']), true)['version']);
    }
    public function test_original_review_and_detail_templates_render_without_dummy_database_records()
    {
        Schema::create('system', function (Blueprint $t) { $t->increments('id'); $t->string('key'); $t->text('value')->nullable(); });
        Schema::create('selling_price_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->softDeletes(); });
        Schema::table('business_locations', function (Blueprint $t) { $t->string('location_id')->nullable(); foreach (['receipt_printer_type', 'selling_price_group_id', 'default_payment_accounts', 'invoice_scheme_id', 'invoice_layout_id', 'sale_invoice_scheme_id'] as $f) $t->string($f)->nullable(); });
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        $finder = app('view')->getFinder(); $finder->prependLocation(base_path('tests/fixtures/offline-layout')); $finder->flush(); request()->setLaravelSession(session());
        foreach (['edit', 'show'] as $method) {
            $html = app(\App\Services\OfflineWorkspace::class)->read(request(), ['path' => 'inventory-requests/__record__', 'params' => [], 'controller' => \App\Http\Controllers\InventoryRequestController::class], $method, [0]);
            $this->assertStringContainsString('__IR_NUMBER__', $html); $this->assertStringContainsString('offline-inventory-lines:start', $html);
        }
        $this->assertSame(0, InventoryRequest::count());
    }
    public function test_multi_variation_review_uses_owned_variation_keys_independently_of_numeric_sort_order()
    {
        DB::table('products')->where('id', 1)->update(['type' => 'variable']); DB::table('variations')->where('id', 2)->update(['product_id' => 1, 'name' => 'Black']);
        DB::table('variations')->insert(['id' => 10, 'product_id' => 1, 'name' => 'Green', 'sub_sku' => 'GREEN']);
        foreach ([2, 10] as $id) DB::table('variation_location_details')->insert(['product_id' => 1, 'variation_id' => $id, 'location_id' => 1, 'qty_available' => 5]);
        $input = $this->createInput(); $input['form']['products'] = [['product_id' => 1, 'variation_id' => 2, 'quantity' => 2], ['product_id' => 1, 'variation_id' => 10, 'quantity' => 1]];
        $record = $this->sync($input)->assertOk()->json('record'); $this->sync($this->change($record, 'approve', ['status' => 'Approved', 'approved_lines' => [2 => 2, 10 => 1]]))->assertOk()->assertJson(['record' => ['status' => 'Approved']]);
    }
    public function test_pending_status_does_not_allow_deleting_a_request_with_an_existing_transfer()
    {
        $record = $this->existing(); DB::table('transactions')->insert(['business_id' => 1, 'location_id' => 1, 'created_by' => 11, 'type' => 'sell_transfer', 'status' => 'final', 'payment_status' => 'paid', 'ref_no' => 'REQ-TR-'.$record['id'], 'transaction_date' => now()]);
        $this->sync($this->change($record, 'delete'))->assertStatus(409); $this->assertSame(1, InventoryRequest::count());
    }
    public function test_failed_transfer_rolls_back_source_deduction_and_can_retry_the_same_operation()
    {
        $record = $this->approve($this->existing()); $input = $this->change($record, 'accept');
        $products = \Mockery::mock(ProductUtil::class)->makePartial(); $products->shouldReceive('updateProductQuantity')->andThrow(new \RuntimeException('Destination temporarily unavailable'));
        $controller = \Mockery::mock(\App\Http\Controllers\InventoryRequestController::class, [$products, app(TransactionUtil::class), app(ModuleUtil::class)])->makePartial(); $controller->shouldReceive('notifyInventoryRequestUsers')->andReturnNull(); $this->app->instance(\App\Http\Controllers\InventoryRequestController::class, $controller);
        $this->sync($input)->assertStatus(500); $this->assertSame('Approved', InventoryRequest::first()->status); $this->assertSame(0, DB::table('transactions')->count()); $this->assertEquals(10, DB::table('variation_location_details')->where('location_id', 1)->value('qty_available'));
        $this->assertEquals(0, DB::table('inventory_request_lines')->value('quantity_received')); $this->assertFalse(DB::table('product_locations')->where('product_id', 1)->where('location_id', 2)->exists());
        $controller = \Mockery::mock(\App\Http\Controllers\InventoryRequestController::class, [app(ProductUtil::class), app(TransactionUtil::class), app(ModuleUtil::class)])->makePartial(); $controller->shouldReceive('notifyInventoryRequestUsers')->andReturnNull(); $this->app->instance(\App\Http\Controllers\InventoryRequestController::class, $controller);
        $this->sync($input)->assertOk(); $this->assertSame(2, DB::table('transactions')->count());
    }
    public function test_normal_pending_update_and_delete_use_the_same_guarded_backend_without_new_buttons()
    {
        $record = $this->existing(); $request = \Illuminate\Http\Request::create('/inventory-requests/'.$record['id'], 'PUT', $this->createInput()['form'] + ['version' => $record['version']]); $request->setLaravelSession(session());
        $controller = app(\App\Http\Controllers\InventoryRequestController::class); $updated = $controller->update($request, $record['id'])->getData(true); $this->assertTrue($updated['accepted']);
        $request = \Illuminate\Http\Request::create('/inventory-requests/'.$record['id'], 'DELETE', ['version' => $updated['record']['version']]); $request->setLaravelSession(session());
        $deleted = $controller->destroy($request, $record['id'])->getData(true); $this->assertTrue($deleted['record']['deleted']); $this->assertSame(0, InventoryRequest::count());
    }
}
