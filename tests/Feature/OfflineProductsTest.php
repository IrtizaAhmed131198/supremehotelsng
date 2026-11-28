<?php

namespace Tests\Feature;

use App\Business;
use App\OfflineOperation;
use App\Product;
use App\User;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class OfflineProductsTest extends TestCase
{
    public function test_workspace_renders_original_single_product_editor_without_creating_a_dummy_record()
    {
        $finder = app('view')->getFinder(); $finder->prependLocation(base_path('tests/fixtures/offline-layout')); $finder->flush();
        Schema::create('system', function (Blueprint $t) { $t->increments('id'); $t->string('key'); $t->text('value')->nullable(); });
        Schema::create('selling_price_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->boolean('is_active')->default(true); $t->softDeletes(); });
        Schema::create('warranties', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->integer('duration'); $t->string('duration_type'); });
        Schema::table('tax_rates', function (Blueprint $t) { $t->boolean('for_tax_group')->default(false); });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        Schema::table('business_locations', function (Blueprint $t) { $t->string('location_id')->nullable(); foreach (['receipt_printer_type', 'selling_price_group_id', 'default_payment_accounts', 'invoice_scheme_id', 'invoice_layout_id', 'sale_invoice_scheme_id'] as $field) $t->string($field)->nullable(); });
        Schema::table('categories', function (Blueprint $t) { $t->string('short_code')->nullable(); });
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.', 'symbol' => 'Rs'], 'business' => ['date_format' => 'd/m/Y', 'common_settings' => []]]);
        $workspace = new \App\Services\OfflineWorkspace();
        request()->setLaravelSession(session());
        (require database_path('migrations/2017_07_26_083429_create_permission_tables.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions(); $this->user->shouldReceive('checkPermissionTo')->andReturn(true);
        $html = $workspace->read(request(), ['path' => 'products/__record__/edit', 'params' => [], 'controller' => \App\Http\Controllers\ProductController::class], 'edit', [0]);
        $this->assertStringContainsString('product_add_form', $html); $this->assertStringContainsString('single_dpp', $html); $this->assertSame(0, Product::count());
    }
    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        // Use a separate in-memory database; never migrate or erase application records.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        foreach (['business', 'business_locations', 'units', 'brands', 'categories', 'tax_rates', 'customer_groups'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->increments('id');
                if ($name !== 'business') $table->integer('business_id');
                $table->string('name')->nullable(); $table->boolean('is_active')->default(1);
                $table->string('sku_prefix')->default('P'); $table->string('actual_name')->nullable(); $table->string('short_name')->nullable();
                $table->integer('base_unit_id')->nullable(); $table->integer('parent_id')->default(0);
                $table->string('category_type')->default('product'); $table->text('business_location')->nullable();
                $table->decimal('amount', 22, 4)->default(0);
                if ($name !== 'customer_groups') $table->softDeletes();
                $table->timestamps();
            });
        }
        Schema::create('products', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->integer('created_by');
            foreach (['name', 'sku', 'type', 'barcode_type', 'tax_type'] as $column) $table->string($column);
            $table->integer('unit_id'); $table->integer('brand_id')->nullable(); $table->integer('category_id')->nullable(); $table->integer('tax')->nullable();
            $table->integer('sub_category_id')->nullable();
            $table->string('weight')->nullable(); $table->boolean('not_for_selling')->default(false);
            $table->string('product_custom_field1')->nullable();
            $table->boolean('enable_stock'); $table->boolean('is_inactive')->default(0);
            $table->decimal('alert_quantity', 22, 4)->default(0); $table->text('product_description')->nullable(); $table->timestamps();
        });
        Schema::create('product_locations', function (Blueprint $table) { $table->integer('product_id'); $table->integer('location_id');
            $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade'); });
        Schema::create('product_variations', function (Blueprint $table) {
            $table->increments('id'); $table->integer('product_id'); $table->string('name'); $table->boolean('is_dummy'); $table->timestamps();
            $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
        });
        Schema::create('variations', function (Blueprint $table) {
            $table->increments('id'); $table->integer('product_id'); $table->integer('product_variation_id'); $table->string('name'); $table->string('sub_sku');
            foreach (['default_purchase_price', 'dpp_inc_tax', 'default_sell_price', 'sell_price_inc_tax', 'profit_percent'] as $column) $table->decimal($column, 22, 4);
            $table->softDeletes(); $table->timestamps();
            $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
        });
        Schema::create('variation_location_details', function (Blueprint $table) {
            $table->increments('id'); $table->integer('variation_id'); $table->integer('location_id'); $table->decimal('qty_available', 22, 4)->default(0);
            $table->foreign('variation_id')->references('id')->on('variations');
        });
        Schema::create('transactions', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id'); $table->string('type');
        });
        Schema::create('purchase_lines', function (Blueprint $table) {
            $table->increments('id'); $table->integer('transaction_id'); $table->integer('product_id');
            $table->decimal('quantity_sold')->default(0); $table->decimal('quantity_adjusted')->default(0);
        });
        Schema::create('transaction_sell_lines', function (Blueprint $table) {
            $table->increments('id'); $table->integer('transaction_id'); $table->integer('product_id');
        });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['id' => 1, 'name' => 'Test', 'is_active' => 1, 'sku_prefix' => 'P']);
        DB::table('business_locations')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Main'], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign']]);
        DB::table('units')->insert([['id' => 1, 'business_id' => 1, 'actual_name' => 'Piece', 'short_name' => 'pc'], ['id' => 2, 'business_id' => 2, 'actual_name' => 'Foreign', 'short_name' => 'x']]);
        DB::table('tax_rates')->insert(['id' => 1, 'business_id' => 1, 'name' => 'Tax', 'amount' => 10]);
        $this->user = Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $this->user->setRelation('business', $business);
        $this->user->shouldReceive('can')->andReturn(true)->byDefault();
        $this->user->shouldReceive('permitted_locations')->andReturn([1]);
        $this->be($this->user);
        $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $modules = Mockery::mock(ModuleUtil::class)->makePartial();
        $modules->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $modules->shouldReceive('isModuleInstalled')->andReturn(false);
        $this->app->instance(ModuleUtil::class, $modules);
        $products = Mockery::mock(ProductUtil::class)->makePartial();
        $products->shouldReceive('activityLog')->andReturnNull();
        $this->app->instance(ProductUtil::class, $products);
    }

    private function operation(): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'product.create', 'locationId' => 1,
            'payload' => ['name' => 'Offline tea', 'sku' => 'TEA-1', 'unit_id' => 1, 'tax_id' => 1,
                'selling_price' => 220, 'purchase_price' => 110, 'enable_stock' => true,
                'description' => 'Hello <b>world</b>', 'alert_quantity' => 3, 'barcode_type' => 'C39']];
    }
    private function sync(array $operation) { return $this->postJson('http://localhost/offline/catalogue/sync', $operation); }

    private function editOperation(): array
    {
        $created = $this->sync($this->operation())->assertOk()->json('record');
        $operation = $this->operation();
        $operation['type'] = 'product.update';
        $operation['payload']['product_id'] = $created['id'];
        $operation['payload']['version'] = $created['version'];
        $operation['payload']['name'] = 'Edited tea';
        $operation['payload']['selling_price'] = 330;
        return $operation;
    }

    private function deleteOperation(): array
    {
        $created = $this->sync($this->operation())->assertOk()->json('record');
        return ['operationId' => (string) Str::uuid(), 'type' => 'product.delete', 'locationId' => 1,
            'payload' => ['product_id' => $created['id'], 'version' => $created['version'], 'name' => $created['name']]];
    }

    public function test_offline_delete_removes_the_product_once_and_cleans_its_stock_details()
    {
        $operation = $this->deleteOperation();
        DB::table('variation_location_details')->insert(['variation_id' => DB::table('variations')->value('id'), 'location_id' => 1, 'qty_available' => 0]);
        $first = $this->sync($operation)->assertOk()->assertJson(['record' => ['deleted' => true]]);
        $this->sync($operation)->assertOk()->assertExactJson($first->json());
        foreach (['products', 'variations', 'product_variations', 'variation_location_details', 'product_locations'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertSame(2, OfflineOperation::count());
    }

    public function test_offline_delete_rejects_purchases_transfers_sold_opening_stock_and_adjustments()
    {
        $operation = $this->deleteOperation();
        foreach ([['purchase', 0, 0], ['purchase_transfer', 0, 0], ['opening_stock', 1, 0], ['opening_stock', 0, 1]] as [$type, $sold, $adjusted]) {
            DB::table('purchase_lines')->delete(); DB::table('transactions')->delete();
            DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => $type]);
            DB::table('purchase_lines')->insert(['transaction_id' => 1, 'product_id' => $operation['payload']['product_id'], 'quantity_sold' => $sold, 'quantity_adjusted' => $adjusted]);
            $this->sync($operation)->assertUnprocessable()->assertJsonValidationErrors('product_id');
            $this->assertSame(1, Product::count()); $this->assertSame(1, OfflineOperation::count());
        }
    }

    public function test_offline_delete_rechecks_sales_added_after_the_product_was_downloaded()
    {
        $operation = $this->deleteOperation();
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'sell']);
        DB::table('transaction_sell_lines')->insert(['transaction_id' => 1, 'product_id' => $operation['payload']['product_id']]);
        $this->sync($operation)->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertSame(1, Product::count());
    }

    public function test_offline_delete_checks_version_permission_location_and_business()
    {
        $operation = $this->deleteOperation();
        $bad = $operation; $bad['locationId'] = 2;
        $this->sync($bad)->assertForbidden();
        $bad = $operation; $bad['payload']['version'] = str_repeat('a', 64);
        $this->sync($bad)->assertStatus(409);
        $this->user->shouldReceive('can')->with('product.delete')->andReturn(false, true);
        $this->sync($operation)->assertForbidden();
        Product::first()->update(['business_id' => 2]);
        $this->sync($operation)->assertNotFound();
        $this->assertSame(1, Product::count()); $this->assertSame(1, OfflineOperation::count());
    }

    public function test_list_snapshot_version_matches_the_sync_version_without_exposing_the_snapshot()
    {
        $this->sync($this->operation())->assertOk();
        $row = Product::with('offlineSnapshot')->first();
        $this->assertSame(\App\Services\OfflineCatalogue::productVersion($row), \App\Services\OfflineCatalogue::productVersion($row->offlineSnapshot, false));
        $this->assertArrayNotHasKey('offline_snapshot', $row->toArray());
    }

    public function test_offline_edit_updates_the_same_product_and_variation_and_retries_once()
    {
        $operation = $this->editOperation();
        $variationId = DB::table('variations')->value('id');
        DB::table('variation_location_details')->insert(['variation_id' => $variationId, 'location_id' => 1, 'qty_available' => 17]);
        $first = $this->sync($operation)->assertOk()->assertJson(['record' => ['name' => 'Edited tea']]);
        $this->sync($operation)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Product::count());
        $this->assertSame(1, DB::table('variations')->count());
        $this->assertEquals($variationId, DB::table('variations')->value('id'));
        $this->assertEquals(330, DB::table('variations')->value('sell_price_inc_tax'));
        $this->assertEquals(17, DB::table('variation_location_details')->value('qty_available'));
        $this->assertSame(2, OfflineOperation::count());
        $this->assertNotSame($operation['payload']['version'], $first->json('record.version'));
    }

    public function test_offline_edit_preserves_concurrent_server_changes_and_creates_no_ledger_entry()
    {
        $operation = $this->editOperation();
        Product::first()->update(['name' => 'Server edit']);
        $this->sync($operation)->assertStatus(409);
        $this->assertSame('Server edit', Product::first()->name);
        $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(220, DB::table('variations')->value('sell_price_inc_tax'));
    }

    public function test_offline_edit_rechecks_permissions_business_location_and_validation()
    {
        $operation = $this->editOperation();
        $bad = $operation; $bad['locationId'] = 2;
        $this->sync($bad)->assertForbidden();
        $bad = $operation; $bad['payload']['unit_id'] = 2;
        $this->sync($bad)->assertUnprocessable()->assertJsonValidationErrors('unit_id');
        $bad = $operation; $bad['payload']['name'] = '';
        $this->sync($bad)->assertUnprocessable()->assertJsonValidationErrors('name');
        $bad = $operation; $bad['payload']['selling_price'] = -1;
        $this->sync($bad)->assertUnprocessable()->assertJsonValidationErrors('selling_price');
        $this->user->shouldReceive('can')->with('product.update')->andReturn(false);
        $this->sync($operation)->assertForbidden();
        $this->assertSame('Offline tea', Product::first()->name);
        $this->assertSame(1, OfflineOperation::count());
    }

    public function test_offline_edit_rejects_a_product_that_moved_to_another_business()
    {
        $operation = $this->editOperation();
        Product::first()->update(['business_id' => 2]);
        $this->sync($operation)->assertNotFound();
        $this->assertSame(1, OfflineOperation::count());
    }

    public function test_offline_edit_detects_price_changes_even_without_product_timestamp_changes()
    {
        $operation = $this->editOperation();
        DB::table('variations')->update(['sell_price_inc_tax' => 999]);
        $this->sync($operation)->assertStatus(409);
        $this->assertEquals(999, DB::table('variations')->value('sell_price_inc_tax'));
    }

    public function test_offline_edit_preserves_other_location_assignments_and_existing_images()
    {
        $operation = $this->editOperation();
        Schema::table('products', fn (Blueprint $table) => $table->string('image')->nullable());
        DB::table('business_locations')->insert(['id' => 3, 'business_id' => 1, 'name' => 'Other branch']);
        DB::table('product_locations')->insert(['product_id' => $operation['payload']['product_id'], 'location_id' => 3]);
        DB::table('products')->update(['image' => 'existing.jpg']);
        $this->assertSame('existing.jpg', DB::table('products')->value('image'));
        $operation['payload']['version'] = \App\Services\OfflineCatalogue::productVersion(Product::first());
        $this->sync($operation)->assertOk();
        $this->assertSame('existing.jpg', Product::first()->image);
        $this->assertEquals([1, 3], Product::first()->product_locations()->orderBy('business_locations.id')->pluck('business_locations.id')->all());
    }

    public function test_product_creation_preserves_prices_description_and_stock_settings()
    {
        $this->sync($this->operation())->assertOk()->assertJson(['accepted' => true, 'record' => ['description' => 'Hello world']]);
        $variation = DB::table('variations')->first();
        $this->assertEquals(100, $variation->default_purchase_price);
        $this->assertEquals(110, $variation->dpp_inc_tax);
        $this->assertEquals(200, $variation->default_sell_price);
        $this->assertEquals(220, $variation->sell_price_inc_tax);
        $this->assertEquals(100, $variation->profit_percent);
        $this->assertSame('C39', Product::first()->barcode_type);
        $this->assertSame(0, DB::table('variation_location_details')->count());
    }
    public function test_retry_creates_exactly_one_product_and_returns_the_same_result()
    {
        $operation = $this->operation();
        $first = $this->sync($operation)->assertOk();
        $this->sync($operation)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Product::count()); $this->assertSame(1, OfflineOperation::count());
    }
    public function test_duplicate_sku_can_be_corrected_without_losing_the_operation()
    {
        $this->sync($this->operation())->assertOk();
        $other = $this->operation();
        $this->sync($other)->assertUnprocessable()->assertJsonValidationErrors('sku');
        $other['payload']['sku'] = 'CORRECTED'; $this->sync($other)->assertOk();
        $this->assertSame(2, Product::count());
    }
    public function test_download_returns_searchable_details_without_purchase_costs()
    {
        $this->sync($this->operation())->assertOk();
        $response = $this->getJson('http://localhost/offline/catalogue/products?location_id=1')->assertOk();
        $this->assertSame('TEA-1', $response->json('records.0.sku'));
        $this->assertSame('Hello world', $response->json('records.0.description'));
        $this->assertArrayNotHasKey('dpp_inc_tax', $response->json('records.0.variations.0'));
        $this->getJson('http://localhost/offline/catalogue/products?location_id=2')->assertForbidden();
    }
    public function test_foreign_reference_and_changed_account_are_rejected()
    {
        $operation = $this->operation(); $operation['payload']['unit_id'] = 2;
        $this->sync($operation)->assertUnprocessable()->assertJsonValidationErrors('unit_id');
        $this->withHeaders(['X-Offline-User' => '99']);
        $this->sync($this->operation())->assertForbidden();
        $this->assertSame(0, Product::count());
    }
    public function test_current_product_permissions_are_required_for_download_and_sync()
    {
        $this->user->shouldReceive('can')->with('product.view')->andReturn(false);
        $this->getJson('http://localhost/offline/catalogue/products?location_id=1')->assertForbidden();
        $this->user->shouldReceive('can')->with('product.create')->andReturn(false);
        $this->sync($this->operation())->assertForbidden();
    }
    public function test_product_templates_compile()
    {
        foreach (['product/index', 'product/create', 'product/edit', 'product/partials/edit_single_product_form_part', 'product/partials/quick_add_product', 'layouts/partials/offline'] as $view) {
            $compiled = app('blade.compiler')->compileString(file_get_contents(resource_path('views/'.$view.'.blade.php')));
            $this->assertNotEmpty(token_get_all($compiled, TOKEN_PARSE));
        }
        foreach (['product/index', 'product/create'] as $view) {
            $source = file_get_contents(resource_path('views/'.$view.'.blade.php'));
            $this->assertStringNotContainsString('offline-products-panel', $source);
            $this->assertStringNotContainsString('online-products-content', $source);
        }
    }
    public function test_original_form_fields_and_barcode_are_saved_without_extra_controls()
    {
        $operation = $this->operation();
        $operation['payload']['barcode'] = 'BAR-NEW';
        $operation['payload']['extras'] = ['weight' => '2', 'not_for_selling' => true, 'product_custom_field1' => 'Original field'];
        $this->sync($operation)->assertOk();
        $this->assertSame('BAR-NEW', DB::table('variations')->value('sub_sku'));
        $this->assertSame('Original field', Product::first()->product_custom_field1);
        $this->assertTrue((bool) Product::first()->not_for_selling);
    }
    public function test_original_product_response_is_unchanged_except_private_cache_headers()
    {
        $request = \Illuminate\Http\Request::create('/products');
        $request->setUserResolver(fn () => $this->user);
        $response = (new \App\Http\Middleware\OfflineProductResponse)->handle($request, fn () => response('<h1>Original Products</h1>'));
        $this->assertSame('<h1>Original Products</h1>', $response->getContent());
        $this->assertSame('11', $response->headers->get('X-Offline-User'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
