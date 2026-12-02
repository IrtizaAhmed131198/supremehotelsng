<?php
namespace Tests\Feature;

use App\{Business, OfflineOperation, Transaction, User};
use App\Services\OfflinePurchases;
use App\Utils\{ModuleUtil, TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflinePurchasesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $guardable = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'); $guardable->setAccessible(true); $guardable->setValue(null, []);
        $this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); });
        Schema::create('contacts', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->decimal('balance', 22, 4)->default(0); $t->string('type')->default('supplier'); $t->string('contact_status')->default('active'); $t->softDeletes(); });
        Schema::create('products', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->boolean('is_inactive')->default(false); $t->softDeletes(); });
        Schema::create('variations', function (Blueprint $t) { $t->increments('id'); $t->integer('product_id'); $t->softDeletes(); });
        Schema::create('product_locations', function (Blueprint $t) { $t->integer('product_id'); $t->integer('location_id'); });
        Schema::create('transactions', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('type'); $t->string('status'); $t->string('ref_no'); $t->timestamps(); });
        Schema::table('transactions', function (Blueprint $t) { $t->integer('contact_id')->nullable(); $t->decimal('final_total', 22, 4)->default(0); $t->string('payment_status')->nullable(); });
        Schema::create('transaction_payments', function (Blueprint $t) {
            $t->increments('id'); $t->integer('transaction_id'); $t->integer('business_id'); $t->decimal('amount', 22, 4); $t->string('method'); $t->boolean('is_return')->default(false);
            foreach (['card_transaction_number', 'card_number', 'card_type', 'card_holder_name', 'card_month', 'card_year', 'card_security', 'cheque_number', 'bank_account_number', 'note', 'paid_on', 'payment_ref_no', 'transaction_no'] as $field) $t->string($field)->nullable();
            foreach (['created_by', 'payment_for', 'account_id'] as $field) $t->integer($field)->nullable(); $t->timestamps();
        });
        Schema::create('accounts', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->boolean('is_closed')->default(false); $t->softDeletes(); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        Business::create(['is_active' => 1]);
        foreach ([1 => 1, 2 => 2, 3 => 1] as $id => $business) {
            DB::table('business_locations')->insert(['id' => $id, 'business_id' => $business]);
            DB::table('contacts')->insert(['id' => $id, 'business_id' => $business]);
            DB::table('products')->insert(['id' => $id, 'business_id' => $business]);
            DB::table('variations')->insert(['id' => $id, 'product_id' => $id]);
            DB::table('product_locations')->insert(['product_id' => $id, 'location_id' => $id]);
            DB::table('accounts')->insert(['id' => $id, 'business_id' => $business]);
        }
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', Business::find(1));
        $actor->shouldReceive('can')->andReturn(true); $actor->shouldReceive('permitted_locations')->andReturn([1]);
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'business' => ['enabled_modules' => ['purchases'], 'common_settings' => ['enable_purchase_order' => 1, 'enable_purchase_requisition' => 1]], 'currency' => ['decimal_separator' => '.', 'thousand_separator' => ',']]);
        $this->withSession(['business.date_format' => 'd/m/Y', 'business.time_format' => 24]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $this->app->instance(ModuleUtil::class, $modules);
        $util = \Mockery::mock(TransactionUtil::class)->makePartial(); $util->shouldReceive('purchaseCurrencyDetails')->andReturn((object) ['decimal_separator' => '.', 'thousand_separator' => ',']); $this->app->instance(TransactionUtil::class, $util);
        $referenceCount = 0;
        $util->shouldReceive('setAndGetReferenceCount')->andReturnUsing(function () use (&$referenceCount) { return ++$referenceCount; });
        $util->shouldReceive('generateReferenceNumber')->andReturnUsing(fn ($type, $count) => 'PAY-'.$count);
        \Illuminate\Support\Facades\Event::fake([\App\Events\TransactionPaymentAdded::class, \App\Events\TransactionPaymentDeleted::class]);
        foreach (OfflinePurchases::MODULES as [$controller, $type]) {
            $engine = \Mockery::mock($controller)->makePartial();
            $engine->shouldReceive('store')->andReturnUsing(function ($request) use ($type) {
                $record = Transaction::create(['business_id' => 1, 'type' => $type, 'status' => 'ordered', 'ref_no' => 'P-1']);
                if ($type === 'purchase') {
                    $record->contact_id = $request->input('contact_id'); $record->final_total = $request->input('final_total'); $record->save();
                    app(TransactionUtil::class)->createOrUpdatePaymentLines($record, $request->input('payment'));
                    $record->payment_status = app(TransactionUtil::class)->calculatePaymentStatus($record->id, $record->final_total); $record->save();
                }
                $request->attributes->set('offline_purchase_id', $record->id);
                return redirect('/purchases');
            });
            $this->app->instance($controller, $engine);
        }
    }
    private function input(string $module = 'purchases'): array
    {
        return ['operationId' => (string) Str::uuid(), 'module' => $module, 'form' => ['location_id' => '1', 'contact_id' => '1', 'status' => 'received', 'exchange_rate' => '1', 'transaction_date' => '02/12/2026 10:00', 'total_before_tax' => '20', 'final_total' => '20', 'purchases' => [['product_id' => '1', 'variation_id' => '1', 'quantity' => '2', 'purchase_price' => '10', 'purchase_price_inc_tax' => '10']]]];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/purchases/sync', $input); }
    public function test_each_module_calls_its_native_engine_once_and_retries_return_the_same_identity()
    {
        foreach (array_keys(OfflinePurchases::MODULES) as $module) {
            $input = $this->input($module); $first = $this->sync($input)->assertOk()->assertJson(['accepted' => true]);
            $this->sync($input)->assertOk()->assertExactJson($first->json());
            $input['form']['final_total'] = '30'; $this->sync($input)->assertStatus(409);
        }
        $this->assertSame(3, Transaction::count()); $this->assertSame(3, OfflineOperation::count());
    }
    public function test_foreign_and_unassigned_references_are_rejected_without_writes()
    {
        foreach (['contact_id' => '2', 'location_id' => '2'] as $field => $value) { $input = $this->input(); $input['form'][$field] = $value; $this->sync($input)->assertStatus(422); }
        $input = $this->input(); $input['form']['location_id'] = '3'; $this->sync($input)->assertForbidden();
        $input = $this->input(); $input['form']['purchases'][0]['product_id'] = '2'; $input['form']['purchases'][0]['variation_id'] = '2'; $this->sync($input)->assertStatus(422);
        $this->assertSame(0, Transaction::count()); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_linked_lines_payments_and_invalid_quantities_do_not_replay()
    {
        foreach (['quantity' => '-1', 'purchase_order_line_id' => 12, 'purchase_price' => '-1'] as $field => $value) { $input = $this->input(); $input['form']['purchases'][0][$field] = $value; $this->sync($input)->assertStatus(422); }
        $input = $this->input(); $input['form']['payment'] = [['amount' => '-10', 'method' => 'cash']]; $this->sync($input)->assertStatus(422);
        $input = $this->input(); $input['form']['purchase_order_ids'] = [123]; $this->sync($input)->assertStatus(422);
        $this->assertSame(0, Transaction::count());
    }
    public function test_wrong_identity_and_disabled_modules_are_rejected()
    {
        $this->withHeaders(['X-Offline-User' => '12'])->sync($this->input())->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11'])->withSession(['business' => ['enabled_modules' => [], 'common_settings' => []]])->sync($this->input())->assertForbidden();
        $this->assertSame(0, OfflineOperation::count());
    }
    public function test_missing_native_confirmation_does_not_create_a_ledger_acceptance()
    {
        $engine = \Mockery::mock(\App\Http\Controllers\PurchaseController::class)->makePartial(); $engine->shouldReceive('store')->andReturn(redirect('/purchases'));
        $this->app->instance(\App\Http\Controllers\PurchaseController::class, $engine);
        $this->sync($this->input())->assertStatus(422); $this->assertSame(0, OfflineOperation::count());
    }
    public function test_partial_and_full_payments_use_native_posting_and_duplicate_retries_post_once()
    {
        foreach ([10 => 'partial', 20 => 'paid'] as $amount => $status) {
            $input = $this->input(); $input['form']['payment'] = [['amount' => (string) $amount, 'method' => 'cash', 'account_id' => 1, 'note' => 'Paid offline']];
            $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json());
            $record = Transaction::findOrFail($first->json('record.id'));
            $this->assertSame($status, $record->payment_status); $this->assertCount(1, $record->payment_lines); $this->assertEquals($amount, $record->payment_lines->first()->amount);
            $input['form']['payment'][0]['amount'] = '5'; $this->sync($input)->assertStatus(409);
        }
        $this->assertSame(2, DB::table('transaction_payments')->count());
    }
    public function test_payment_methods_accounts_credentials_and_existing_ids_are_validated()
    {
        foreach ([['method' => 'invented'], ['account_id' => 2], ['card_security' => '123'], ['payment_id' => 9], ['is_return' => 1]] as $invalid) {
            $input = $this->input(); $input['form']['payment'] = [array_merge(['amount' => '10', 'method' => 'cash'], $invalid)]; $this->sync($input)->assertStatus(422);
        }
        DB::table('accounts')->where('id', 1)->update(['is_closed' => 1]);
        $input = $this->input(); $input['form']['payment'] = [['amount' => '10', 'method' => 'cash', 'account_id' => 1]]; $this->sync($input)->assertStatus(422);
        $input = $this->input('purchase-order'); $input['form']['payment'] = [['amount' => '10', 'method' => 'cash']]; $this->sync($input)->assertStatus(422);
        $this->assertSame(0, DB::table('transaction_payments')->count());
    }
    public function test_split_cash_and_bank_payment_preserves_references_and_posts_once()
    {
        $input = $this->input(); $input['form']['payment'] = [
            ['amount' => '5', 'method' => 'cash', 'paid_on' => '02/12/2026 10:00'],
            ['amount' => '15', 'method' => 'bank_transfer', 'account_id' => 1, 'bank_account_number' => 'BANK-REF-77', 'note' => 'Supplier transfer'],
        ];
        $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(2, DB::table('transaction_payments')->count());
        $this->assertSame('paid', Transaction::findOrFail($first->json('record.id'))->payment_status);
        $this->assertSame('BANK-REF-77', DB::table('transaction_payments')->where('method', 'bank_transfer')->value('bank_account_number'));
    }
}
