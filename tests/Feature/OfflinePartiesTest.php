<?php

namespace Tests\Feature;

use App\{Business, Contact, CustomerGroup, OfflineOperation, User};
use App\Services\OfflineParties;
use App\Utils\{ContactUtil, ModuleUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflinePartiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]); DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('IF', fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        Schema::create('system', function (Blueprint $t) { $t->increments('id'); $t->string('key'); $t->text('value')->nullable(); });
        Schema::create('business', function (Blueprint $t) { $t->increments('id'); $t->boolean('is_active')->default(true); $t->unsignedInteger('currency_id')->default(1); $t->text('ref_no_prefixes')->nullable(); $t->timestamps(); });
        // SetSessionData refreshes currency on every request, including prepared sessions.
        Schema::create('currencies',function(Blueprint $t){$t->id();$t->string('code');$t->string('symbol');$t->string('thousand_separator');$t->string('decimal_separator');});
        DB::table('currencies')->insert(['id'=>1,'code'=>'NGN','symbol'=>'N','thousand_separator'=>',','decimal_separator'=>'.']);
        Schema::create('business_locations', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->string('location_id')->nullable(); $t->boolean('is_active')->default(true); foreach (['receipt_printer_type', 'selling_price_group_id', 'default_payment_accounts', 'invoice_scheme_id', 'invoice_layout_id', 'sale_invoice_scheme_id'] as $field) $t->string($field)->nullable(); });
        Schema::create('customer_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('created_by'); $t->string('name'); $t->decimal('amount')->default(0); $t->string('price_calculation_type'); $t->integer('selling_price_group_id')->nullable(); $t->timestamps(); });
        Schema::create('selling_price_groups', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->softDeletes(); });
        Schema::create('users', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('crm_contact_id')->nullable(); $t->boolean('allow_login')->default(true); $t->timestamps(); $t->softDeletes(); });
        Schema::create('contacts', function (Blueprint $t) {
            $t->increments('id'); $t->integer('business_id'); $t->integer('created_by'); $t->integer('customer_group_id')->nullable(); $t->integer('business_location_id')->nullable(); $t->boolean('is_default')->default(false); $t->boolean('is_export')->default(false);
            foreach (explode(',', 'type,contact_type,contact_status,name,contact_id,first_name,last_name,middle_name,prefix,supplier_business_name,mobile,email,dob,city,state,country,zip_code,address_line_1,address_line_2,tax_number,export_custom_field_1,pay_term_type') as $field) $t->string($field)->nullable();
            foreach (range(1, 10) as $i) $t->string('custom_field'.$i)->nullable(); $t->decimal('balance')->default(0); $t->decimal('total_rp')->default(0);
            $t->integer('pay_term_number')->nullable(); $t->decimal('credit_limit')->nullable(); $t->text('shipping_custom_field_details')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('user_contact_access', function (Blueprint $t) { $t->integer('user_id'); $t->integer('contact_id'); });
        Schema::create('reference_counts', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->string('ref_type'); $t->integer('ref_count'); $t->timestamps(); });
        Schema::create('transactions', function (Blueprint $t) { $t->increments('id'); $t->integer('business_id'); $t->integer('contact_id'); $t->integer('location_id')->nullable(); $t->integer('created_by')->nullable(); $t->string('type'); $t->string('status')->nullable(); $t->string('payment_status')->nullable(); $t->string('ref_no')->nullable(); $t->dateTime('transaction_date')->nullable(); $t->decimal('total_before_tax')->default(0); $t->decimal('final_total')->default(0); $t->timestamps(); });
        Schema::create('transaction_payments', function (Blueprint $t) { $t->increments('id'); $t->integer('transaction_id'); $t->decimal('amount'); $t->boolean('is_return')->default(false); });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        $business = Business::create(['is_active' => 1]); DB::table('business_locations')->insert(['business_id' => 1, 'name' => 'Main']);
        DB::table('users')->insert([['id' => 11, 'business_id' => 1], ['id' => 12, 'business_id' => 1], ['id' => 99, 'business_id' => 2]]);
        $actor = \Mockery::mock(User::class)->makePartial(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]); $actor->setRelation('business', $business);
        $actor->shouldReceive('can')->andReturn(true)->byDefault(); $actor->shouldReceive('checkPermissionTo')->andReturn(true); $actor->shouldReceive('permitted_locations')->andReturn([1]); $actor->shouldReceive('hasRole')->andReturn(true);
        $this->be($actor); $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']); $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'business' => ['date_format' => 'd/m/Y', 'thousand_separator' => ',', 'decimal_separator' => '.', 'currency_precision' => 2]]);
        $this->withSession(['currency' => ['thousand_separator' => ',', 'decimal_separator' => '.', 'symbol' => 'Rs']]);
        $modules = \Mockery::mock(ModuleUtil::class)->makePartial(); $modules->shouldReceive('isSubscribed')->andReturn(true); $modules->shouldReceive('notAllowedInDemo')->andReturnNull(); $modules->shouldReceive('getModuleData')->andReturn([]); $this->app->instance(ModuleUtil::class, $modules);
        $contacts = \Mockery::mock(ContactUtil::class)->makePartial(); $contacts->shouldReceive('activityLog')->andReturnNull(); $this->app->instance(ContactUtil::class, $contacts);
    }
    private function operation(string $kind = 'customer'): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => $kind === 'group' ? 'customerGroup.create' : 'party.create', 'kind' => $kind, 'targetId' => null, 'version' => null,
            'form' => $kind === 'group' ? ['name' => 'Retail', 'amount' => 5, 'price_calculation_type' => 'percentage'] : ['type' => $kind, 'first_name' => 'Ali', 'last_name' => 'Khan', 'contact_type_radio' => 'individual', 'mobile' => '03001234567', 'opening_balance' => 0, 'assigned_to_users' => [12]]];
    }
    private function sync(array $input) { return $this->postJson('http://localhost/offline/parties/sync', $input); }
    private function change(array $record, string $action, string $kind = 'customer'): array { return ['operationId' => (string) Str::uuid(), 'type' => ($kind === 'group' ? 'customerGroup' : 'party').'.'.$action, 'kind' => $kind, 'targetId' => $record['id'], 'version' => $record['version']]; }
    public function test_customer_and_supplier_create_retries_do_not_duplicate_contacts_assignments_or_balances()
    {
        foreach (['customer', 'supplier'] as $kind) {
            $input = $this->operation($kind); $input['form']['opening_balance'] = 100; $first = $this->sync($input)->assertOk()->assertJson(['record' => ['type' => $kind, 'name' => 'Ali Khan', 'opening_balance' => 100, 'assigned_to_users' => [12]]]);
            $this->sync($input)->assertOk()->assertExactJson($first->json()); $input['form']['mobile'] = 'new'; $this->sync($input)->assertStatus(409);
        }
        $this->assertSame(2, Contact::count()); $this->assertSame(2, DB::table('transactions')->count()); $this->assertSame(2, OfflineOperation::count());
    }
    public function test_contact_edit_updates_original_fields_and_can_clear_assigned_users()
    {
        $record = $this->sync($this->operation())->assertOk()->json('record'); $form = $this->operation()['form'];
        $form['first_name'] = 'Edited'; $form['assigned_to_users'] = []; $form['credit_limit'] = 200; $form['dob'] = '1990-03-21'; $form['shipping_custom_field_details'] = ['shipping_custom_field_1' => 'Gate'];
        $input = $this->change($record, 'update') + ['form' => $form]; $first = $this->sync($input)->assertOk()->assertJson(['record' => ['name' => 'Edited Khan', 'assigned_to_users' => [], 'credit_limit' => 200, 'dob' => '1990-03-21']]);
        $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(1, Contact::count());
    }
    public function test_opening_balance_edit_preserves_payments_and_retries_one_transaction()
    {
        $input = $this->operation(); $input['form']['opening_balance'] = 100; $record = $this->sync($input)->assertOk()->json('record');
        DB::table('transaction_payments')->insert(['transaction_id' => DB::table('transactions')->value('id'), 'amount' => 30]);
        $this->sync($this->change($record, 'update') + ['form' => $input['form']])->assertStatus(409);
        $record = OfflineParties::contactRecord(Contact::first()); $input = $this->change($record, 'update') + ['form' => array_merge($input['form'], ['opening_balance' => 80])];
        $first = $this->sync($input)->assertOk()->assertJson(['record' => ['opening_balance' => 80]]); $this->sync($input)->assertOk()->assertExactJson($first->json());
        $this->assertSame(1, DB::table('transactions')->count()); $this->assertEquals(110, DB::table('transactions')->value('final_total'));
    }
    public function test_required_contact_values_ids_group_business_and_assignments_are_validated()
    {
        foreach ([['mobile' => ''], ['first_name' => ''], ['credit_limit' => -1], ['email' => 'invalid'], ['assigned_to_users' => [99]], ['customer_group_id' => 999], ['dob' => 'not-date']] as $extra) { $input = $this->operation(); $input['form'] = array_merge($input['form'], $extra); $this->sync($input)->assertUnprocessable(); }
        $input = $this->operation(); $input['form']['contact_id'] = 'CUSTOM'; $this->sync($input)->assertOk(); $input['operationId'] = (string) Str::uuid(); $this->sync($input)->assertUnprocessable();
        $this->assertSame(1, Contact::count());
    }
    public function test_contact_delete_checks_default_transactions_then_soft_deletes_and_replays()
    {
        $record = $this->sync($this->operation())->assertOk()->json('record'); Contact::first()->update(['is_default' => 1]); $record = OfflineParties::contactRecord(Contact::first());
        $this->sync($this->change($record, 'delete'))->assertUnprocessable(); Contact::first()->update(['is_default' => 0]);
        DB::table('transactions')->insert(['business_id' => 1, 'contact_id' => $record['id'], 'type' => 'sell']); $record = OfflineParties::contactRecord(Contact::first()); $this->sync($this->change($record, 'delete'))->assertUnprocessable();
        DB::table('transactions')->delete(); $record = OfflineParties::contactRecord(Contact::first()); $input = $this->change($record, 'delete'); $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json()); $this->assertSame(0, Contact::count()); $this->assertSame(1, Contact::withTrashed()->count());
    }
    public function test_group_crud_and_referenced_group_protection_without_deleted_at_column()
    {
        $input = $this->operation('group'); $first = $this->sync($input)->assertOk(); $this->sync($input)->assertOk()->assertExactJson($first->json()); $record = $first->json('record');
        $record = $this->sync($this->change($record, 'update', 'group') + ['form' => ['name' => 'Wholesale', 'amount' => -10, 'price_calculation_type' => 'percentage']])->assertOk()->json('record');
        $contact = $this->operation(); $contact['form']['customer_group_id'] = $record['id']; $this->sync($contact)->assertOk(); $delete = $this->change($record, 'delete', 'group'); $this->sync($delete)->assertUnprocessable();
        Contact::first()->update(['customer_group_id' => null]); $first = $this->sync($delete)->assertOk(); $this->sync($delete)->assertOk()->assertExactJson($first->json()); $this->assertSame(0, CustomerGroup::count());
    }
    public function test_group_selling_price_group_must_be_active_and_belong_to_current_business()
    {
        DB::table('selling_price_groups')->insert([['id' => 1, 'business_id' => 1, 'name' => 'Valid', 'is_active' => true], ['id' => 2, 'business_id' => 2, 'name' => 'Foreign', 'is_active' => true], ['id' => 3, 'business_id' => 1, 'name' => 'Inactive', 'is_active' => false]]);
        $input = $this->operation('group'); $input['form']['price_calculation_type'] = 'selling_price_group';
        foreach ([2, 3, null] as $id) { $input['form']['selling_price_group_id'] = $id; $this->sync($input)->assertUnprocessable(); }
        $input['form']['selling_price_group_id'] = 1; $this->sync($input)->assertOk()->assertJson(['record' => ['selling_price_group_id' => 1, 'amount' => 0]]);
    }
    public function test_identity_permissions_ownership_and_current_record_version_are_checked()
    {
        $record = $this->sync($this->operation())->assertOk()->json('record'); $input = $this->change($record, 'delete'); Contact::first()->update(['mobile' => 'changed']); $this->sync($input)->assertStatus(409);
        $this->withHeaders(['X-Offline-User' => '99']); $this->sync($input)->assertForbidden(); $this->withHeaders(['X-Offline-User' => '11']);
        auth()->user()->shouldReceive('can')->with('customer.delete')->andReturn(false); auth()->user()->shouldReceive('can')->with('customer.view_own')->andReturn(false); $this->sync($input)->assertForbidden();
        $group = $this->operation('group'); auth()->user()->shouldReceive('can')->with('customer.create')->andReturn(false); $this->sync($group)->assertForbidden();
    }
    public function test_original_group_datatable_retains_numeric_columns_and_valid_metadata()
    {
        $record = $this->sync($this->operation('group'))->assertOk()->json('record'); $request = \Illuminate\Http\Request::create('/customer-group', 'GET', ['draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']); $request->setLaravelSession(session()); $this->app->instance('request', $request);
        $data = app(\App\Http\Controllers\CustomerGroupController::class)->index()->getData(true); $this->assertArrayNotHasKey('error', $data, json_encode($data)); $this->assertSame('Retail', $data['data'][0][0]);
        $this->assertSame($record['version'], json_decode(base64_decode($data['data'][0][4]), true)['version']);
    }
    public function test_original_contact_forms_render_in_hidden_configuration_without_added_controls()
    {
        config(['constants.enable_contact_assign' => false]);
        $controller = app(\App\Http\Controllers\ContactController::class); $method = new \ReflectionMethod($controller, 'offlineMarkup'); $method->setAccessible(true);
        foreach (['supplier', 'customer'] as $kind) { $markup = $method->invoke($controller, 1, $kind); $this->assertStringContainsString('contact_add_form', $markup['create']); $this->assertStringContainsString('contact_edit_form', $markup['edit']); $this->assertSame($kind, $markup['kind']); }
    }
    public function test_original_contact_datatables_return_full_record_versions_for_both_lists()
    {
        foreach (['customer', 'supplier'] as $kind) {
            $record = $this->sync($this->operation($kind))->assertOk()->json('record');
            $request = \Illuminate\Http\Request::create('/contacts', 'GET', ['type' => $kind, 'draw' => 1, 'start' => 0, 'length' => 10], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']); $request->setLaravelSession(session()); $this->app->instance('request', $request);
            $data = app(\App\Http\Controllers\ContactController::class)->index()->getData(true); $this->assertArrayNotHasKey('error', $data, json_encode($data));
            $this->assertSame($record['version'], json_decode(base64_decode($data['data'][0]['offline_meta']), true)['version']);
        }
    }
    public function test_workspace_batches_compare_stamps_and_return_only_changed_rows_with_owned_ids()
    {
        $group = $this->sync($this->operation('group'))->assertOk()->json('record');
        $workspace = \Mockery::mock(\App\Services\OfflineWorkspace::class)->makePartial();
        $workspace->shouldReceive('modules')->andReturn(['customer-group' => ['path' => 'customer-group', 'controller' => \App\Http\Controllers\CustomerGroupController::class, 'params' => [], 'collection' => 'customerGroup-records', 'meta' => 4]]);
        $this->app->instance(\App\Services\OfflineWorkspace::class, $workspace);
        $endpoint = 'http://localhost/offline/workspace/state'; $original = app('request');
        $first = $this->postJson($endpoint, ['cursors' => ['customer-group' => 0]])->assertOk()->json('modules.customer-group');
        $this->assertTrue($first['complete']); $this->assertSame([(string) $group['id']], $first['ids']); $this->assertCount(1, $first['entries']);
        $stamp = $first['entries'][0]['stamp'];
        $this->postJson($endpoint, ['cursors' => ['customer-group' => 0], 'known' => ['customer-group' => [$group['id'] => $stamp]]])->assertOk()->assertJsonPath('modules.customer-group.entries', []);
        CustomerGroup::first()->update(['amount' => 19]);
        $changed = $this->postJson($endpoint, ['cursors' => ['customer-group' => 0], 'known' => ['customer-group' => [$group['id'] => $stamp]]])->assertOk()->json('modules.customer-group.entries'); $this->assertCount(1, $changed); $this->assertNotSame($stamp, $changed[0]['stamp']);
        $this->withHeaders(['X-Offline-User' => '99']); $this->postJson($endpoint, ['cursors' => ['customer-group' => 0]])->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11']); $this->postJson($endpoint, ['cursors' => ['users' => 0]])->assertForbidden();
    }
    public function test_bulk_contact_snapshots_match_single_record_versions_including_opening_balance_and_assignments()
    {
        $input = $this->operation(); $input['form']['opening_balance'] = 150; $record = $this->sync($input)->assertOk()->json('record');
        $snapshots = OfflineParties::contactRecords([$record['id']], 1); $this->assertEquals($record, $snapshots[$record['id']]); $this->assertSame($record['version'], $snapshots[$record['id']]['version']);
        $this->assertSame([], OfflineParties::contactRecords([$record['id']], 2));
    }
}
