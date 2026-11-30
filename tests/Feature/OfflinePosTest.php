<?php
namespace Tests\Feature;

use App\{Business, OfflineOperation, Transaction, TransactionSellLine, User};
use App\Services\{OfflinePos, OfflinePosData};
use App\Utils\{BusinessUtil, CashRegisterUtil, ContactUtil, ModuleUtil, NotificationUtil, ProductUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Event, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

/** Real POS controller and stock writes; payment/mapping adapters are isolated from external modules. */
class OfflinePosTest extends TestCase
{
    private array $guardableColumns;
    private $actor;
    private $transactions;
    private bool $failMapping = false;
    protected function setUp(): void
    {
        parent::setUp(); Event::fake();
        $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $property->setAccessible(true); $this->guardableColumns = $property->getValue(); $property->setValue(null, []);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']); DB::purge('sqlite');
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->text('pos_settings')->nullable(); $t->timestamps(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('contacts', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->string('type')->default('customer'); $t->string('contact_status')->default('active'); $t->string('mobile')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('cash_registers', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('user_id'); $t->integer('location_id'); $t->string('status'); $t->timestamps(); });
        Schema::create('products', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->string('type')->default('single'); $t->integer('unit_id')->default(1); $t->boolean('enable_stock')->default(true); $t->boolean('is_inactive')->default(false); $t->boolean('not_for_selling')->default(false); $t->integer('preparation_time_in_minutes')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('product_locations', function (Blueprint $t) { $t->integer('product_id'); $t->integer('location_id'); });
        Schema::create('variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->softDeletes(); $t->timestamps(); });
        Schema::create('variation_location_details', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->integer('variation_id'); $t->integer('location_id'); $t->decimal('qty_available', 22, 4)->default(0); $t->timestamps(); });
        Schema::create('transactions', function (Blueprint $t) { $t->increments('id'); foreach (['business_id', 'location_id', 'contact_id', 'created_by'] as $f) $t->integer($f); $t->string('type')->default('sell'); $t->boolean('is_direct_sale')->default(false); $t->boolean('is_suspend')->default(false); $t->string('sub_type')->nullable(); $t->string('sub_status')->nullable(); $t->string('status'); $t->string('invoice_no'); $t->string('payment_status')->default('due'); $t->decimal('final_total', 22, 4); $t->dateTime('transaction_date'); $t->timestamps(); });
        Schema::create('transaction_sell_lines', function (Blueprint $t) { $t->increments('id'); foreach (['transaction_id', 'product_id', 'variation_id'] as $f) $t->integer($f); foreach (['quantity', 'unit_price', 'unit_price_inc_tax', 'quantity_returned'] as $f) $t->decimal($f, 22, 4)->default(0); $t->timestamps(); });
        Schema::create('transaction_payments', function (Blueprint $t) { $t->increments('id'); $t->integer('transaction_id'); $t->decimal('amount', 22, 4); $t->boolean('is_return')->default(false); $t->timestamps(); });
        Schema::create('cash_register_transactions', function (Blueprint $t) { $t->increments('id'); $t->integer('transaction_id'); $t->integer('cash_register_id'); $t->decimal('amount', 22, 4); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1, 'pos_settings' => '{}']);
        DB::table('business_locations')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Main'], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign']]);
        DB::table('contacts')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Customer'], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign']]);
        DB::table('cash_registers')->insert(['id' => 1, 'business_id' => 1, 'user_id' => 11, 'location_id' => 1, 'status' => 'open']);
        DB::table('products')->insert(['id' => 1, 'business_id' => 1, 'name' => 'Tea']); DB::table('product_locations')->insert(['product_id' => 1, 'location_id' => 1]); DB::table('variations')->insert(['id' => 1, 'product_id' => 1]);
        DB::table('variation_location_details')->insert(['product_id' => 1, 'variation_id' => 1, 'location_id' => 1, 'qty_available' => 10]);
        $actor = \Mockery::mock(User::class)->makePartial(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'first_name' => 'Actor', 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', $business); $actor->shouldReceive('can')->andReturn(true)->byDefault(); $actor->shouldReceive('permitted_locations')->andReturn([1])->byDefault(); $this->actor = $actor;
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'business' => ['date_format' => 'd/m/Y', 'time_format' => 24, 'transaction_edit_days' => 30, 'accounting_method' => 'fifo'], 'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.', 'symbol' => 'Rs']]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('isQuotaAvailable')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $modules->shouldReceive('isModuleEnabled')->andReturn(false); $modules->shouldReceive('getModuleData')->andReturn([]); $this->app->instance(ModuleUtil::class, $modules);
        $contact = \Mockery::mock(ContactUtil::class)->makePartial(); $contact->shouldReceive('getCustomerGroup')->andReturnNull(); $this->app->instance(ContactUtil::class, $contact);
        $businessUtil = \Mockery::mock(BusinessUtil::class)->makePartial(); $businessUtil->shouldReceive('getDetails')->andReturn($business); $businessUtil->shouldReceive('defaultPosSettings')->andReturn([]); $this->app->instance(BusinessUtil::class, $businessUtil);
        $notify = \Mockery::mock(NotificationUtil::class)->makePartial(); $notify->shouldReceive('autoSendNotification')->andReturnNull(); $this->app->instance(NotificationUtil::class, $notify);
        $products = \Mockery::mock(ProductUtil::class)->makePartial(); $products->shouldReceive('payment_types')->andReturn(['cash' => 'Cash', 'card' => 'Card']); $this->app->instance(ProductUtil::class, $products);
        $transactions = \Mockery::mock(TransactionUtil::class)->makePartial(); $this->transactions = $transactions;
        $transactions->shouldReceive('isCustomerCreditLimitExeeded')->andReturn(false); $transactions->shouldReceive('uploadFile')->andReturnNull(); $transactions->shouldReceive('isModuleEnabled')->andReturn(false); $transactions->shouldReceive('activityLog')->andReturnNull(); $transactions->shouldReceive('isReturnExist')->andReturn(false)->byDefault();
        $transactions->shouldReceive('createSellTransaction')->byDefault()->andReturnUsing(fn ($business, $input) => Transaction::create(['business_id' => $business, 'location_id' => $input['location_id'], 'contact_id' => $input['contact_id'], 'created_by' => 11, 'status' => $input['status'], 'invoice_no' => 'INV-'.(Transaction::count() + 1), 'final_total' => $input['final_total'], 'transaction_date' => now()]));
        $transactions->shouldReceive('updateSellTransaction')->andReturnUsing(function ($id, $business, $input) { $sale = Transaction::findOrFail($id); $sale->update(['status' => $input['status'], 'final_total' => $input['final_total']]); return $sale; });
        $transactions->shouldReceive('createOrUpdateSellLines')->andReturnUsing(function ($sale, $lines, $location = null, $returnDeleted = false, $statusBefore = null) {
            foreach ($lines as $line) if ($statusBefore === 'final' && !empty($line['transaction_sell_lines_id'])) {
                $old = $sale->sell_lines()->findOrFail($line['transaction_sell_lines_id']);
                // Keep the fixture's line persistence small while using the native stock adjustment.
                (new ProductUtil())->decreaseProductQuantity($line['product_id'], $line['variation_id'], $location, (float) $line['quantity'], (float) $old->quantity);
            }
            $sale->sell_lines()->delete(); foreach ($lines as $line) $sale->sell_lines()->create(['product_id' => $line['product_id'], 'variation_id' => $line['variation_id'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'unit_price_inc_tax' => $line['unit_price_inc_tax']]); return [];
        });
        $transactions->shouldReceive('createOrUpdatePaymentLines')->andReturnUsing(function ($sale, $lines) { $sale->payment_lines()->delete(); foreach ($lines as $line) $sale->payment_lines()->create(['amount' => $line['amount'], 'is_return' => $line['is_return'] ?? 0]); });
        $transactions->shouldReceive('updatePaymentStatus')->andReturn('paid');
        $transactions->shouldReceive('mapPurchaseSell')->andReturnUsing(function () { if ($this->failMapping) throw new \RuntimeException('Mapping failed after stock deduction'); }); $transactions->shouldReceive('adjustMappingPurchaseSell')->andReturnNull();
        $transactions->shouldReceive('deleteSale')->andReturnUsing(function ($business, $id) { $sale = Transaction::findOrFail($id); if ($sale->status === 'final') foreach ($sale->sell_lines as $line) DB::table('variation_location_details')->where('variation_id', $line->variation_id)->increment('qty_available', $line->quantity); $sale->sell_lines()->delete(); $sale->payment_lines()->delete(); DB::table('cash_register_transactions')->where('transaction_id', $id)->delete(); $sale->delete(); return ['success' => true]; });
        $this->app->instance(TransactionUtil::class, $transactions);
        $register = \Mockery::mock(CashRegisterUtil::class)->makePartial(); $register->shouldReceive('addSellPayments')->andReturnUsing(function ($sale, $payments) { DB::table('cash_register_transactions')->insert(['transaction_id' => $sale->id, 'cash_register_id' => 1, 'amount' => $sale->final_total]); });
        $register->shouldReceive('updateSellPayments')->andReturnUsing(function ($status, $sale, $payments) { DB::table('cash_register_transactions')->where('transaction_id', $sale->id)->update(['amount' => $sale->final_total]); }); $this->app->instance(CashRegisterUtil::class, $register);
    }
    protected function tearDown(): void
    {
        try { parent::tearDown(); } finally { $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $property->setAccessible(true); $property->setValue(null, $this->guardableColumns); }
    }
    private function input($quantity = 2): array { return ['operationId' => (string) Str::uuid(), 'type' => 'pos.create', 'registerId' => 1, 'form' => ['location_id' => 1, 'contact_id' => 1, 'status' => 'final', 'tax_rate_id' => null, 'discount_type' => 'fixed', 'discount_amount' => 0, 'final_total' => $quantity * 5, 'products' => [['product_id' => 1, 'variation_id' => 1, 'quantity' => $quantity, 'unit_price' => 5, 'unit_price_inc_tax' => 5, 'enable_stock' => 0, 'product_type' => 'single']], 'payment' => [['method' => 'cash', 'amount' => $quantity * 5]]]]; }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/pos/sync', $input); }
    public function test_existing_pos_engine_creates_sale_stock_and_register_payment_exactly_once()
    {
        $this->withoutExceptionHandling();
        $input = $this->input(); $first = $this->sync($input)->assertOk()->assertJson(['accepted' => true, 'record' => ['invoice_no' => 'INV-1']]);
        $this->withExceptionHandling();
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Transaction::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(8, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(1, DB::table('cash_register_transactions')->count()); $this->assertEquals(10, DB::table('transaction_payments')->sum('amount'));
        $input['form']['payment'][0]['amount'] = 9; $this->sync($input)->assertStatus(409);
    }
    public function test_duplicate_delete_restores_stock_and_removes_register_payments_once()
    {
        $record = $this->sync($this->input())->assertOk()->json('record'); $input = ['operationId' => (string) Str::uuid(), 'type' => 'pos.delete', 'registerId' => 1, 'targetId' => $record['id'], 'version' => $record['version'], 'form' => []];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['deleted' => true]]); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(0, Transaction::count()); $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(0, DB::table('cash_register_transactions')->count());
    }
    public function test_sale_or_payment_changes_are_conflicts_instead_of_overwriting_newer_data()
    {
        $record = $this->sync($this->input())->assertOk()->json('record'); DB::table('transaction_payments')->where('transaction_id', $record['id'])->where('is_return', false)->update(['amount' => 7]);
        $input = $this->input(); $input['type'] = 'pos.update'; $input['targetId'] = $record['id']; $input['version'] = $record['version'];
        $this->sync($input)->assertStatus(409); $this->assertEquals(7, DB::table('transaction_payments')->sum('amount'));
    }
    public function test_stock_changed_since_download_prevents_final_sale_but_allows_a_draft()
    {
        DB::table('variation_location_details')->update(['qty_available' => 1]); $input = $this->input(); $this->sync($input)->assertStatus(422); $this->assertSame(0, Transaction::count());
        $input['form']['status'] = 'draft'; $this->sync($input)->assertOk(); $this->assertEquals(1, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_failure_after_stock_deduction_rolls_back_sale_payments_and_operation_then_can_retry()
    {
        $this->failMapping = true; $input = $this->input(); $this->sync($input)->assertStatus(500); $this->assertSame(0, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(0, DB::table('cash_register_transactions')->count());
        $this->failMapping = false; $this->sync($input)->assertOk(); $this->assertEquals(8, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_closed_register_wrong_identity_and_unassigned_location_are_rejected()
    {
        $input = $this->input(); $input['form']['location_id'] = 2; $this->sync($input)->assertStatus(403);
        $input = $this->input(); $input['form']['contact_id'] = 2; $this->sync($input)->assertStatus(422);
        DB::table('cash_registers')->update(['status' => 'close']); $this->sync($this->input())->assertStatus(409);
        $this->withHeaders(['X-Offline-User' => '22'])->sync($this->input())->assertStatus(403); $this->assertSame(0, Transaction::count());
    }
    public function test_totals_and_payment_credentials_are_validated_before_the_engine_writes_anything()
    {
        $input = $this->input(); $input['form']['final_total'] = 1; $this->sync($input)->assertStatus(422)->assertJsonValidationErrors('final_total');
        $input = $this->input(); $input['form']['payment'][0]['card_security'] = 'secret'; $this->sync($input)->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame(0, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_credentials_are_stripped_from_original_cached_payment_inputs_and_records()
    {
        $html = '<input name="payment[0][card_number]" value="private-pan"><input name="payment[0][card_security]" value="private-cvv"><input name="payment[0][amount]" value="10">';
        $safe = OfflinePosData::sanitizePayments($html); $this->assertStringNotContainsString('private-', $safe); $this->assertStringContainsString('value="10"', $safe);
    }
    public function test_existing_draft_can_be_edited_and_finalized_without_duplicate_stock_or_payments()
    {
        $draft = $this->input(); $draft['form']['status'] = 'draft'; $record = $this->sync($draft)->assertOk()->json('record');
        $update = $this->input(3); $update['type'] = 'pos.update'; $update['targetId'] = $record['id']; $update['version'] = $record['version'];
        $first = $this->sync($update)->assertOk()->assertJson(['record' => ['status' => 'final', 'final_total' => 15]]); $this->sync($update)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertEquals(7, DB::table('variation_location_details')->value('qty_available')); $this->assertEquals(15, DB::table('transaction_payments')->sum('amount'));
    }
    public function test_unrelated_sell_line_and_payment_ids_cannot_be_replayed_into_another_sale()
    {
        $record = $this->sync($this->input())->assertOk()->json('record'); $update = $this->input(); $update['type'] = 'pos.update'; $update['targetId'] = $record['id']; $update['version'] = $record['version'];
        $update['form']['products'][0]['transaction_sell_lines_id'] = 999; $this->sync($update)->assertStatus(422);
        unset($update['form']['products'][0]['transaction_sell_lines_id']); $update['form']['payment'][0]['payment_id'] = 999; $this->sync($update)->assertStatus(422);
        $this->assertSame(1, OfflineOperation::count()); $this->assertEquals(8, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_reusable_payment_and_recent_sale_templates_keep_original_markup()
    {
        Schema::create('users', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('first_name'); $t->string('last_name')->nullable(); $t->string('referral_code')->nullable(); $t->softDeletes(); });
        DB::table('users')->insert(['id' => 11, 'business_id' => 1, 'first_name' => 'Staff', 'referral_code' => 'REF-123']);
        Schema::create('units', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('short_name'); $t->boolean('allow_decimal')->default(false); $t->softDeletes(); });
        DB::table('units')->insert(['id' => 1, 'business_id' => 1, 'short_name' => 'Pc']);
        Schema::create('tax_rates', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->decimal('amount')->default(0); $t->boolean('for_tax_group')->default(false); $t->softDeletes(); });
        $expenses = \Mockery::mock(\App\Http\Controllers\ExpenseController::class); $expenses->shouldReceive('create')->andReturn('<form id="add_expense_modal_form">Expense</form>'); $this->app->instance(\App\Http\Controllers\ExpenseController::class, $expenses);
        $register = \Mockery::mock(\App\Http\Controllers\CashRegisterController::class); $register->shouldReceive('getRegisterDetails')->andReturn('<div>Register details</div>'); $register->shouldReceive('getCloseRegister')->with(1)->andReturn('<form>Closing</form>'); $this->app->instance(\App\Http\Controllers\CashRegisterController::class, $register);
        Schema::create('customer_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->decimal('amount')->default(0); $t->string('price_calculation_type'); $t->integer('selling_price_group_id')->nullable(); });
        session(['business.pos_settings' => json_encode(['enable_cash_denomination_on' => 'disabled'])]);
        $request = \Illuminate\Http\Request::create('http://localhost/sub/offline/workspace/templates'); $request->setLaravelSession(session()); $request->setUserResolver(fn () => $this->actor);
        $templates = OfflinePosData::templates($request);
        $this->assertSame(1, $templates['registerId']); $this->assertArrayHasKey(1, $templates['payments']);
        $this->assertStringContainsString('payment[__POS_PAYMENT__][amount]', $templates['payments'][1]); $this->assertStringContainsString('payment_types_dropdown', $templates['payments'][1]);
        $this->assertStringContainsString('delete-sale', $templates['recentRow']); $this->assertStringContainsString('__POS_ID__', $templates['recentRow']);
        $this->assertSame('REF-123', $templates['referrals'][0]['code']);
        $this->assertStringContainsString('Expense', $templates['modals']['expense:1']);
        $this->assertStringContainsString('__POS_PRODUCT__', $templates['quickProductRows'][1]);
        $this->assertStringContainsString('products[__POS_ROW__][quantity]', $templates['quickProductRows'][1]);
        $config = OfflinePosData::config($this->actor, ['id' => 1, 'business_id' => 1, 'name' => 'Walk-In Customer', 'customer_group_id' => 3, 'password' => 'never-download']);
        $this->assertSame('Walk-In Customer', $config['defaultCustomer']['name']);
        $this->assertSame(3, $config['defaultCustomer']['customer_group_id']);
        $this->assertArrayNotHasKey('password', $config['defaultCustomer']);
        $this->assertNull(OfflinePosData::config($this->actor, ['id' => 2, 'business_id' => 2, 'name' => 'Foreign'])['defaultCustomer']);
    }
    public function test_offline_expense_retries_are_idempotent_and_register_closing_is_bound_to_its_owner()
    {
        Schema::table('transactions', function (Blueprint $t) { $t->string('ref_no')->nullable(); });
        Schema::table('cash_registers', function (Blueprint $t) { $t->decimal('closing_amount')->nullable(); $t->integer('total_card_slips')->nullable(); $t->integer('total_cheques')->nullable(); $t->text('closing_note')->nullable(); $t->dateTime('closed_at')->nullable(); $t->text('denominations')->nullable(); });
        $this->transactions->shouldReceive('payment_types')->andReturn(['cash' => 'Cash']);
        $this->transactions->shouldReceive('createExpense')->once()->andReturnUsing(fn ($request) => Transaction::create(['business_id' => 1, 'location_id' => $request->location_id, 'contact_id' => 1, 'created_by' => 11, 'type' => 'expense', 'status' => 'final', 'invoice_no' => '', 'ref_no' => 'EXP-1', 'final_total' => $request->final_total, 'transaction_date' => now()]));
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'posExpense.create', 'registerId' => 1, 'form' => ['location_id' => 1, 'final_total' => '5', 'transaction_date' => '28/11/2026 09:00', 'payment' => [['method' => 'cash', 'amount' => '5']]]];
        $first = $this->postJson('http://localhost/offline/pos/expenses/sync', $input)->assertOk()->assertJson(['accepted' => true, 'record' => ['ref_no' => 'EXP-1']]);
        $this->postJson('http://localhost/offline/pos/expenses/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, DB::table('cash_register_transactions')->count());
        $changed = $input; $changed['form']['final_total'] = '9'; $this->postJson('http://localhost/offline/pos/expenses/sync', $changed)->assertStatus(409);
        $closing = ['operationId' => (string) Str::uuid(), 'type' => 'posRegister.close', 'registerId' => 1, 'form' => ['closing_amount' => '20', 'total_card_slips' => 0, 'total_cheques' => 0, 'user_id' => 22]];
        $this->postJson('http://localhost/offline/pos/register/close', $closing)->assertStatus(403);
        $closing['form']['user_id'] = 11;
        $result = $this->postJson('http://localhost/offline/pos/register/close', $closing)->assertOk()->assertJson(['record' => ['id' => 1, 'closed' => true]]);
        $this->postJson('http://localhost/offline/pos/register/close', $closing)->assertOk()->assertExactJson($result->json());
        $this->assertSame('close', DB::table('cash_registers')->value('status')); $this->assertSame(2, OfflineOperation::count());
    }
    public function test_offline_expenses_reject_credentials_and_other_business_locations_before_any_write()
    {
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'posExpense.create', 'registerId' => 1, 'form' => ['location_id' => 2, 'final_total' => '5', 'transaction_date' => '28/11/2026 09:00']];
        $this->postJson('http://localhost/offline/pos/expenses/sync', $input)->assertStatus(403);
        $input['form']['location_id'] = 1; $input['form']['payment'] = [['method' => 'cash', 'amount' => '5', 'card_security' => 'secret']];
        $this->transactions->shouldReceive('payment_types')->andReturn(['cash' => 'Cash']);
        $this->postJson('http://localhost/offline/pos/expenses/sync', $input)->assertStatus(422);
        $this->assertSame(0, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_formatted_zero_reward_fields_do_not_reject_a_normal_offline_checkout()
    {
        $input = $this->input(); $input['form']['rp_redeemed'] = '0'; $input['form']['rp_redeemed_amount'] = '0.00';
        $this->sync($input)->assertOk();
        $input = $this->input(); $input['form']['rp_redeemed_amount'] = '1.00'; $this->sync($input)->assertStatus(422);
        $this->assertSame(1, Transaction::count());
    }
    public function test_selected_pos_product_snapshot_uses_its_assigned_location_stock()
    {
        $record = OfflinePosData::selectedProduct($this->actor, 1, 1);
        $this->assertSame('1:1', $record['id']); $this->assertSame(1, $record['product_id']); $this->assertSame(1, $record['business_id']);
        $this->assertSame(10.0, $record['qty_available']);
        $this->assertNull(OfflinePosData::selectedProduct($this->actor, 1, 2));
        $this->assertNull(OfflinePosData::selectedProduct($this->actor, 999, 1));
        DB::table('products')->where('id', 1)->update(['is_inactive' => 1]);
        $this->assertNull(OfflinePosData::selectedProduct($this->actor, 1, 1));
    }
    public function test_legacy_payment_account_mappings_accept_cash_but_explicitly_disabled_methods_stay_disabled()
    {
        Schema::table('business_locations', function (Blueprint $t) { $t->text('default_payment_accounts')->nullable(); });
        $products = new ProductUtil(); $this->app->instance(ProductUtil::class, $products);
        DB::table('business_locations')->where('id', 1)->update(['default_payment_accounts' => json_encode(['cash' => ['account' => null], 'card' => ['account' => null]])]);
        $this->assertArrayHasKey('cash', $products->payment_types(1));
        $this->sync($this->input())->assertOk();
        DB::table('business_locations')->where('id', 1)->update(['default_payment_accounts' => json_encode(['cash' => ['is_enabled' => '0'], 'card' => ['is_enabled' => '1']])]);
        $this->assertArrayNotHasKey('cash', $products->payment_types(1)); $this->assertArrayHasKey('card', $products->payment_types(1));
        $this->sync($this->input())->assertStatus(422)->assertJsonValidationErrors('payment');
        DB::table('business_locations')->where('id', 1)->update(['default_payment_accounts' => json_encode(['cash' => ['is_enabled' => '0'], 'card' => ['is_enabled' => '0']])]);
        $this->assertSame([], $products->payment_types(1)); $this->assertSame(1, Transaction::count());
    }
    public function test_existing_final_sale_edits_adjust_only_stock_difference_and_retry_without_new_invoice()
    {
        $created = $this->sync($this->input(4))->assertOk()->json('record');
        $update = $this->input(6); $update['type'] = 'pos.update'; $update['targetId'] = $created['id']; $update['version'] = $created['version'];
        $update['form']['products'][0]['transaction_sell_lines_id'] = $created['lines'][0]['id'];
        $update['form']['payment'][0]['payment_id'] = $created['payments'][0]['id'];
        $first = $this->sync($update)->assertOk(); $this->sync($update)->assertOk()->assertExactJson($first->json());
        $this->assertEquals(4, DB::table('variation_location_details')->value('qty_available'));
        $record = $first->json('record'); $reduce = $this->input(3); $reduce['type'] = 'pos.update'; $reduce['targetId'] = $record['id']; $reduce['version'] = $record['version'];
        $reduce['form']['products'][0]['transaction_sell_lines_id'] = $record['lines'][0]['id'];
        $reduce['form']['payment'][0]['payment_id'] = $record['payments'][0]['id'];
        $this->sync($reduce)->assertOk()->assertJson(['record' => ['invoice_no' => $created['invoice_no']]]);
        $this->assertEquals(7, DB::table('variation_location_details')->value('qty_available'));
        $this->assertSame(1, Transaction::count()); $this->assertSame(1, DB::table('transaction_payments')->where('is_return', false)->count());
        $this->assertEquals(15, DB::table('transaction_payments')->sum('amount')); $this->assertSame(1, DB::table('cash_register_transactions')->count());
    }
    private function prepareListActions(): void
    {
        Schema::create('units', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('short_name'); $t->boolean('allow_decimal')->default(false); $t->softDeletes(); });
        DB::table('units')->insert(['id' => 1, 'business_id' => 1, 'short_name' => 'Pc']);
        Schema::table('transactions', function (Blueprint $t) {
            $t->unsignedInteger('return_parent_id')->nullable(); $t->string('invoice_token')->nullable(); $t->boolean('is_quotation')->default(false); $t->unsignedInteger('tax_id')->nullable();
            foreach (['shipping_details', 'shipping_address', 'shipping_status', 'delivered_to', 'delivery_person', 'shipping_custom_field_1', 'shipping_custom_field_2', 'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5'] as $field) $t->text($field)->nullable();
        });
        $sells = \Mockery::mock(\App\Http\Controllers\SellController::class);
        $sells->shouldReceive('show')->andReturn('<div>Original sale details</div>');
        $sells->shouldReceive('editShipping')->andReturn('<form id="edit_shipping_form"><input name="shipping_status" value="packed"></form>');
        $this->app->instance(\App\Http\Controllers\SellController::class, $sells);
        $payments = \Mockery::mock(\App\Http\Controllers\TransactionPaymentController::class);
        $payments->shouldReceive('show')->andReturn('<div>Original payment modal</div>'); $payments->shouldReceive('viewPayment')->andReturn('<div>Original single payment</div>');
        $this->app->instance(\App\Http\Controllers\TransactionPaymentController::class, $payments);
        $returns = \Mockery::mock(\App\Http\Controllers\SellReturnController::class); $returns->shouldReceive('add')->andReturn('<html><form id="sell_return_form">Original return form</form></html>');
        $this->app->instance(\App\Http\Controllers\SellReturnController::class, $returns);
        $notifications = \Mockery::mock(\App\Http\Controllers\NotificationController::class);
        $notifications->shouldReceive('getTemplate')->andReturn('<form id="send_notification_form">Original notification form</form>');
        $this->app->instance(\App\Http\Controllers\NotificationController::class, $notifications);
    }
    public function test_offline_quotation_create_uses_native_quotation_flags_once_without_stock_register_or_payment()
    {
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        Schema::table('transactions', function (Blueprint $t) { $t->boolean('is_quotation')->default(false); });
        DB::table('cash_registers')->delete();
        $this->transactions->shouldReceive('createSellTransaction')->withArgs(fn ($business, $input) => !empty($input['is_direct_sale']) && $input['status'] === 'draft' && $input['sub_status'] === 'quotation' && $input['is_quotation'] == 1)->once()->andReturnUsing(fn ($business, $input) => Transaction::create(['business_id' => $business, 'location_id' => $input['location_id'], 'contact_id' => $input['contact_id'], 'created_by' => 11, 'is_direct_sale' => 1, 'type' => 'sell', 'status' => 'draft', 'sub_status' => 'quotation', 'is_quotation' => 1, 'invoice_no' => 'QUO-1', 'final_total' => $input['final_total'], 'transaction_date' => now()]));
        $input = $this->input(); unset($input['registerId']); $input['type'] = 'quotation.create'; $input['form']['status'] = 'quotation';
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['accepted' => true, 'record' => ['status' => 'draft', 'sub_status' => 'quotation', 'is_quotation' => 1]]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
        $this->assertSame(0, DB::table('transaction_payments')->count()); $this->assertSame(0, DB::table('cash_register_transactions')->count());
    }
    public function test_offline_quotation_rejects_wrong_status_credentials_and_revoked_permission()
    {
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        $input = $this->input(); unset($input['registerId']); $input['type'] = 'quotation.create';
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(422);
        $input['form']['status'] = 'draft'; $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(422);
        $input['form']['status'] = 'quotation'; $input['form']['payment'][0]['card_security'] = 'secret';
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(422);
        $this->actor->shouldReceive('can')->with('direct_sell.access')->andReturn(false);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(403);
        $this->assertSame(0, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
    }
    private function quotationFixture(): Transaction
    {
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        if (!Schema::hasColumn('transactions', 'is_quotation')) Schema::table('transactions', fn (Blueprint $t) => $t->boolean('is_quotation')->default(false));
        $this->transactions->shouldReceive('canBeEdited')->andReturn(true)->byDefault();
        return Transaction::create(['business_id' => 1, 'location_id' => 1, 'contact_id' => 1, 'created_by' => 11, 'is_direct_sale' => 1, 'type' => 'sell', 'status' => 'draft', 'sub_status' => 'quotation', 'is_quotation' => 1, 'invoice_no' => 'Q-EDIT', 'final_total' => 10, 'transaction_date' => now()])->fresh();
    }
    public function test_offline_quotation_update_replays_once_and_preserves_draft_stock_and_payments()
    {
        $sale = $this->quotationFixture(); $input = $this->input(3); unset($input['registerId']);
        $input['type'] = 'quotation.update'; $input['targetId'] = $sale->id; $input['version'] = OfflinePos::record($sale)['version']; $input['form']['status'] = 'quotation';
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['id' => $sale->id, 'status' => 'draft', 'sub_status' => 'quotation', 'final_total' => 15]]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(0, DB::table('transaction_payments')->count());
        $input['operationId'] = (string) Str::uuid(); $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(409);
    }
    public function test_offline_pos_quotation_edit_preserves_native_pos_flag_and_never_posts_stock_or_payments()
    {
        $sale = $this->quotationFixture(); $sale->is_direct_sale = 0; $sale->save(); $sale = $sale->fresh();
        $input = $this->input(3); unset($input['registerId']); $input['type'] = 'quotation.update'; $input['targetId'] = $sale->id; $input['version'] = OfflinePos::record($sale)['version']; $input['form']['status'] = 'quotation';
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['status' => 'draft', 'sub_status' => 'quotation', 'final_total' => 15]]);
        $this->assertEquals(0, $sale->fresh()->is_direct_sale);
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
        $this->assertSame(0, DB::table('transaction_payments')->count()); $this->assertSame(0, DB::table('cash_register_transactions')->count());
    }
    public function test_offline_quotation_conversion_uses_native_status_and_is_idempotent()
    {
        $sale = $this->quotationFixture();
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'quotation.convert', 'targetId' => $sale->id, 'version' => OfflinePos::record($sale)['version']];
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['id' => $sale->id, 'status' => 'draft', 'sub_status' => 'proforma']]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertFalse(\App\Services\OfflineQuotations::scope(Transaction::query(), $this->actor)->whereKey($sale->id)->exists());
        $this->assertSame(1, OfflineOperation::count()); $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_unsent_quotation_update_and_conversion_commit_together_once()
    {
        $sale = $this->quotationFixture(); $input = $this->input(3); unset($input['registerId']);
        $input['type'] = 'quotation.update'; $input['targetId'] = $sale->id; $input['version'] = OfflinePos::record($sale)['version']; $input['form']['status'] = 'quotation'; $input['convertToProforma'] = true;
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['sub_status' => 'proforma', 'final_total' => 15]]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertSame(1, OfflineOperation::count());
    }
    public function test_offline_quotation_delete_retries_without_duplicate_deletion_or_stock_changes()
    {
        $sale = $this->quotationFixture();
        $native = \Mockery::mock(TransactionUtil::class)->makePartial(); $native->shouldReceive('isReturnExist')->andReturn(false); $native->shouldReceive('activityLog')->once(); $this->app->instance(TransactionUtil::class, $native);
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'quotation.delete', 'targetId' => $sale->id, 'version' => OfflinePos::record($sale)['version']];
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['id' => $sale->id, 'deleted' => true]]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertNull(Transaction::find($sale->id)); $this->assertSame(1, OfflineOperation::count()); $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_offline_quotation_actions_check_scope_permissions_and_document_status()
    {
        $sale = $this->quotationFixture();
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'quotation.delete', 'targetId' => $sale->id, 'version' => str_repeat('0', 64)];
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(409);
        foreach (['business_id' => 2, 'location_id' => 2, 'sub_status' => 'proforma', 'status' => 'final', 'type' => 'sales_order'] as $field => $value) {
            $old = $sale->$field; $sale->$field = $value; $sale->save(); $input['version'] = OfflinePos::record($sale->fresh())['version'];
            $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(404); $sale->$field = $old; $sale->save();
        }
        $this->actor->shouldReceive('can')->with('quotation.view_all')->andReturn(false);
        $sale->created_by = 22; $sale->save(); $input['version'] = OfflinePos::record($sale->fresh())['version'];
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(404);
        $this->actor->shouldReceive('can')->with('quotation.delete')->andReturn(false);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(403);
        $this->assertSame(1, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_offline_quotation_actions_preserve_paid_and_expired_records()
    {
        $sale = $this->quotationFixture();
        DB::table('transaction_payments')->insert(['transaction_id' => $sale->id, 'amount' => 5]);
        $input = ['operationId' => (string) Str::uuid(), 'type' => 'quotation.convert', 'targetId' => $sale->id, 'version' => OfflinePos::record($sale->fresh())['version']];
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(409);
        $input['type'] = 'quotation.delete'; $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(409);
        DB::table('transaction_payments')->delete(); $this->transactions->shouldReceive('canBeEdited')->andReturn(false);
        $input = $this->input(3); unset($input['registerId']); $input['type'] = 'quotation.update'; $input['targetId'] = $sale->id; $input['version'] = OfflinePos::record($sale->fresh())['version']; $input['form']['status'] = 'quotation';
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(409);
        $this->assertSame(0, OfflineOperation::count()); $this->assertEquals(10, $sale->fresh()->final_total);
    }
    public function test_unsent_quotation_create_and_proforma_conversion_are_atomic_and_idempotent()
    {
        $this->quotationFixture()->delete();
        $this->transactions->shouldReceive('createSellTransaction')->withArgs(fn ($business, $input) => $input['sub_status'] === 'quotation')->once()->andReturnUsing(fn ($business, $input) => Transaction::create(['business_id' => $business, 'location_id' => 1, 'contact_id' => 1, 'created_by' => 11, 'is_direct_sale' => 1, 'type' => 'sell', 'status' => 'draft', 'sub_status' => 'quotation', 'is_quotation' => 1, 'invoice_no' => 'Q-CONVERT', 'final_total' => 10, 'transaction_date' => now()]));
        $input = $this->input(); unset($input['registerId']); $input['type'] = 'quotation.create'; $input['form']['status'] = 'quotation'; $input['convertToProforma'] = true;
        $first = $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['sub_status' => 'proforma', 'status' => 'draft']]);
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertSame(1, OfflineOperation::count());
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available'));
    }
    public function test_existing_quotation_lines_can_remain_after_location_unassignment_but_new_lines_cannot()
    {
        $sale = $this->quotationFixture();
        $line = $sale->sell_lines()->create(['product_id' => 1, 'variation_id' => 1, 'quantity' => 2, 'unit_price' => 5, 'unit_price_inc_tax' => 5]);
        DB::table('product_locations')->delete();
        $input = $this->input(3); unset($input['registerId']); $input['type'] = 'quotation.update'; $input['targetId'] = $sale->id; $input['version'] = OfflinePos::record($sale->fresh())['version']; $input['form']['status'] = 'quotation';
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertStatus(422);
        $input['form']['products'][0]['transaction_sell_lines_id'] = $line->id;
        $this->postJson('http://localhost/offline/drafts/sync', $input)->assertOk()->assertJson(['record' => ['sub_status' => 'quotation', 'final_total' => 15]]);
        $this->assertEquals(10, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(0, DB::table('transaction_payments')->count());
    }
    private function actionInput(array $record, string $type, array $form): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => $type, 'targetId' => $record['id'], 'version' => $record['version'], 'form' => $form];
    }
    private function syncAction(array $input) { return $this->postJson('http://localhost/offline/pos/actions/sync', $input); }
    public function test_offline_shipping_updates_only_shipping_and_retries_without_duplicate_financial_writes()
    {
        $this->prepareListActions(); $record = $this->sync($this->input())->assertOk()->json('record');
        $input = $this->actionInput($record, 'posShipping.update', ['shipping_status' => 'packed', 'shipping_address' => 'New address', 'shipping_note' => 'Packed offline']);
        $first = $this->syncAction($input)->assertOk()->assertJson(['accepted' => true, 'record' => ['shipping_status' => 'packed']]);
        $this->syncAction($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, Transaction::count()); $this->assertEquals(8, DB::table('variation_location_details')->value('qty_available'));
        $this->assertEquals(10, DB::table('transaction_payments')->sum('amount'));
        $this->assertStringContainsString('Original payment modal', $first->json('record.action_views.payments'));
        $stale = $input; $stale['operationId'] = (string) Str::uuid(); $this->syncAction($stale)->assertStatus(409);
    }
    public function test_invoice_url_is_prepared_without_mutating_during_download_and_activated_once_on_sync()
    {
        $this->prepareListActions(); $record = $this->sync($this->input())->assertOk()->json('record');
        $request = \Illuminate\Http\Request::create('http://localhost/pos'); $request->setLaravelSession(session()); $request->setUserResolver(fn () => $this->actor);
        $views = \App\Services\OfflinePosActions::views($request, Transaction::find($record['id']));
        $this->assertStringContainsString('__OFFLINE_INVOICE_TOKEN__', $views['action_views']['invoice']); $this->assertNull(Transaction::find($record['id'])->invoice_token);
        $token = (string) Str::uuid(); $input = $this->actionInput($record, 'posInvoice.prepare', ['token' => $token]);
        $first = $this->syncAction($input)->assertOk(); $this->syncAction($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame($token, Transaction::find($record['id'])->invoice_token); $this->assertStringContainsString($token, $first->json('record.action_views.invoice'));
    }
    public function test_notification_delivery_has_a_durable_claim_and_never_replays_a_failed_external_send()
    {
        $this->prepareListActions(); $record = $this->sync($this->input())->assertOk()->json('record');
        $controller = $this->app->make(\App\Http\Controllers\NotificationController::class);
        $controller->shouldReceive('send')->once()->andReturn(['success' => 0]);
        $input = $this->actionInput($record, 'posNotification.send', ['notification_type' => ['email'], 'to_email' => 'customer@example.test', 'subject' => 'Your sale', 'email_body' => 'Saved offline']);
        $this->syncAction($input)->assertStatus(409); $this->syncAction($input)->assertStatus(409);
        $this->assertSame('needs_review', OfflineOperation::where('operation_id', $input['operationId'])->first()->result['state']);
        $this->assertSame(1, Transaction::count());
    }
    public function test_successful_notification_retries_return_receipt_without_sending_again()
    {
        $this->prepareListActions(); $record = $this->sync($this->input())->assertOk()->json('record');
        $this->app->make(\App\Http\Controllers\NotificationController::class)->shouldReceive('send')->once()->andReturn(['success' => 1]);
        $input = $this->actionInput($record, 'posNotification.send', ['notification_type' => ['sms'], 'mobile_number' => '123', 'sms_body' => 'Sale saved']);
        $first = $this->syncAction($input)->assertOk(); $this->syncAction($input)->assertOk()->assertExactJson($first->json());
    }
    public function test_return_queue_checks_owned_lines_original_prices_quantities_and_duplicate_replay()
    {
        $this->prepareListActions(); $record = $this->sync($this->input(4))->assertOk()->json('record');
        $this->transactions->shouldReceive('addSellReturn')->once()->andReturnUsing(function ($input, $business, $user) {
            $this->assertEquals(5, $this->transactions->num_uf($input['products'][0]['unit_price_inc_tax']));
            $line = TransactionSellLine::findOrFail($input['products'][0]['sell_line_id']); $line->quantity_returned = 2; $line->save();
            DB::table('variation_location_details')->increment('qty_available', 2);
            return Transaction::create(['business_id' => $business, 'location_id' => 1, 'contact_id' => 1, 'created_by' => $user, 'type' => 'sell_return', 'status' => 'final', 'invoice_no' => 'RET-1', 'final_total' => 10, 'transaction_date' => now(), 'return_parent_id' => $input['transaction_id']]);
        });
        $input = $this->actionInput($record, 'posReturn.create', ['transaction_id' => $record['id'], 'transaction_date' => '28/11/2026 09:00', 'discount_type' => 'fixed', 'discount_amount' => 0,
            'products' => [['sell_line_id' => $record['lines'][0]['id'], 'quantity' => 2, 'unit_price_inc_tax' => 999]]]);
        $input['returnVersion'] = \App\Services\OfflinePosActions::returnVersion(Transaction::find($record['id']));
        $foreign = $input; $foreign['form']['products'][0]['sell_line_id'] = 999; $this->syncAction($foreign)->assertStatus(422);
        $over = $input; $over['form']['products'][0]['quantity'] = 5; $this->syncAction($over)->assertStatus(422);
        $first = $this->syncAction($input)->assertOk(); $this->syncAction($input)->assertOk()->assertExactJson($first->json());
        $this->assertEquals(8, DB::table('variation_location_details')->value('qty_available')); $this->assertSame(1, Transaction::where('type', 'sell_return')->count());
        $this->assertEquals(2, TransactionSellLine::first()->quantity_returned);
        $staleReturn = $input; $staleReturn['operationId'] = (string) Str::uuid(); $staleReturn['version'] = $first->json('record.version');
        $this->syncAction($staleReturn)->assertStatus(409);
    }
    public function test_sale_actions_recheck_permissions_and_cannot_target_another_business()
    {
        $this->prepareListActions(); $record = $this->sync($this->input())->assertOk()->json('record');
        $foreign = Transaction::create(['business_id' => 2, 'location_id' => 2, 'contact_id' => 2, 'created_by' => 22, 'status' => 'final', 'invoice_no' => 'FOREIGN', 'final_total' => 10, 'transaction_date' => now()]);
        $input = $this->actionInput($record, 'posShipping.update', ['shipping_status' => 'packed']); $input['targetId'] = $foreign->id;
        $this->syncAction($input)->assertStatus(404);
        foreach (['access_shipping', 'access_own_shipping', 'access_commission_agent_shipping'] as $permission) $this->actor->shouldReceive('can')->with($permission)->andReturn(false);
        $this->app->make(BusinessUtil::class)->shouldReceive('is_admin')->andReturn(false);
        $input['targetId'] = $record['id']; $this->syncAction($input)->assertStatus(403); $this->assertNull(Transaction::find($record['id'])->shipping_status);
    }
    public function test_prepared_payment_views_redact_credentials_without_altering_online_records()
    {
        $record = $this->sync($this->input())->assertOk()->json('record');
        Schema::create('users', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->softDeletes(); });
        Schema::table('transaction_payments', function (Blueprint $t) { $t->string('method')->nullable(); $t->string('card_number')->nullable(); $t->string('card_security')->nullable(); });
        DB::table('transaction_payments')->where('transaction_id', $record['id'])->update(['method' => 'card', 'card_number' => 'private-card', 'card_security' => 'private-security']);
        $id = DB::table('transaction_payments')->value('id'); $request = \Illuminate\Http\Request::create('http://localhost/payments/view-payment/'.$id);
        $request->setLaravelSession(session()); $request->setUserResolver(fn () => $this->actor); $request->headers->set('X-Requested-With', 'XMLHttpRequest'); $request->attributes->set('offline_template', true);
        $view = OfflinePos::invoke($request, fn () => $this->app->make(\App\Http\Controllers\TransactionPaymentController::class)->viewPayment($id));
        $this->assertNull($view->getData()['single_payment_line']->card_number); $this->assertNull($view->getData()['single_payment_line']->card_security);
        $this->assertSame('private-card', DB::table('transaction_payments')->value('card_number'));
    }
}
