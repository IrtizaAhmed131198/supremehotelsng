<?php
namespace Tests\Feature;
use App\{Business,OfflineOperation,Transaction,User};
use App\Services\OfflineExpenses;
use App\Utils\{CashRegisterUtil,ModuleUtil,TransactionUtil};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Event,Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineExpensesTest extends TestCase
{
    private $actor;
    protected function setUp():void
    {
        parent::setUp();$this->withoutMiddleware(\App\Http\Middleware\SetSessionData::class);$columns=new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class,'guardableColumns');$columns->setAccessible(true);$columns->setValue(null,[]);
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null]);DB::purge('sqlite');DB::connection()->getPdo()->sqliteCreateFunction('IF',fn($condition,$yes,$no)=>$condition?$yes:$no,3);
        Schema::create('business',function(Blueprint $t){$t->increments('id');$t->boolean('is_active')->default(true);$t->timestamps();});
        Schema::create('business_locations',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('name');$t->boolean('is_active')->default(true);});
        Schema::create('users',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('first_name');$t->string('last_name')->nullable();$t->string('surname')->nullable();$t->softDeletes();});
        Schema::create('expense_categories',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->integer('parent_id')->nullable();$t->string('name');$t->softDeletes();});
        Schema::create('tax_rates',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('name');$t->decimal('amount',22,4);$t->softDeletes();});
        Schema::create('contacts',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('name');$t->decimal('balance',22,4)->default(0);$t->softDeletes();});
        Schema::create('accounts',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->boolean('is_closed')->default(false);$t->softDeletes();});
        Schema::create('transactions',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->integer('created_by');$t->integer('location_id');$t->string('type');$t->string('status');$t->string('payment_status');$t->string('ref_no');$t->string('transaction_date');
            foreach(['expense_for','contact_id','expense_category_id','expense_sub_category_id','tax_id','recur_parent_id','recur_interval','recur_repetitions','subscription_repeat_on']as $key)$t->integer($key)->nullable();$t->string('recur_interval_type')->nullable();$t->boolean('is_recurring')->default(false);$t->string('document')->nullable();$t->text('additional_notes')->nullable();foreach(['final_total','total_before_tax','tax_amount']as $key)$t->decimal($key,22,4)->default(0);$t->timestamps();});
        Schema::create('transaction_payments',function(Blueprint $t){$t->increments('id');$t->integer('transaction_id');$t->foreign('transaction_id')->references('id')->on('transactions')->onDelete('cascade');$t->integer('business_id');$t->decimal('amount',22,4);$t->string('method');$t->boolean('is_return')->default(false);foreach(['account_id','created_by','payment_for']as $key)$t->integer($key)->nullable();foreach(['card_transaction_number','card_number','card_type','card_holder_name','card_month','card_year','card_security','cheque_number','bank_account_number','note','paid_on','payment_ref_no','transaction_no']as $key)$t->string($key)->nullable();$t->timestamps();});
        Schema::create('account_transactions',function(Blueprint $t){$t->increments('id');$t->integer('transaction_id');$t->timestamps();$t->softDeletes();});
        Schema::create('cash_register_transactions',function(Blueprint $t){$t->increments('id');$t->integer('transaction_id');$t->integer('cash_register_id');$t->timestamps();});
        Schema::create('cash_registers',function(Blueprint $t){$t->increments('id');$t->integer('business_id');$t->string('status');});
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();Business::create(['is_active'=>1]);
        foreach([1=>1,2=>2,3=>1]as $id=>$business){DB::table('business_locations')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Location '.$id]);DB::table('contacts')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Contact '.$id]);DB::table('expense_categories')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Category '.$id]);DB::table('accounts')->insert(['id'=>$id,'business_id'=>$business]);DB::table('tax_rates')->insert(['id'=>$id,'business_id'=>$business,'name'=>'Tax '.$id,'amount'=>10]);}
        DB::table('expense_categories')->insert(['id'=>4,'business_id'=>1,'parent_id'=>1,'name'=>'Subcategory']);DB::table('users')->insert(['id'=>11,'business_id'=>1,'first_name'=>'Test']);
        $this->actor=\Mockery::mock(User::class)->makePartial();$this->actor->setRawAttributes(['id'=>11,'business_id'=>1,'status'=>'active','allow_login'=>1]);$this->actor->setRelation('business',Business::find(1));$this->actor->shouldReceive('can')->andReturn(true)->byDefault();$this->actor->shouldReceive('permitted_locations')->andReturn([1])->byDefault();
        $this->be($this->actor);$this->withHeaders(['X-Offline-User'=>'11','X-Offline-Business'=>'1']);$this->withSession(['user'=>['id'=>11,'business_id'=>1],'business'=>['enabled_modules'=>['expenses'],'date_format'=>'d/m/Y','time_format'=>24],'currency'=>['decimal_separator'=>'.','thousand_separator'=>',']]);
        $modules=\Mockery::mock(ModuleUtil::class)->makePartial();$modules->shouldReceive('isSubscribed')->andReturn(true);$modules->shouldReceive('is_admin')->andReturn(false);$this->app->instance(ModuleUtil::class,$modules);
        $util=\Mockery::mock(TransactionUtil::class)->makePartial();$count=0;$util->shouldReceive('setAndGetReferenceCount')->andReturnUsing(function()use(&$count){return ++$count;});$util->shouldReceive('generateReferenceNumber')->andReturnUsing(fn($type,$number)=>'EXP-'.$number);$util->shouldReceive('activityLog')->andReturnNull();$util->shouldReceive('uploadFile')->andReturnNull();
        $util->shouldReceive('updatePaymentStatus')->andReturnUsing(function($id,$total)use($util){$status=$util->calculatePaymentStatus($id,$total);Transaction::whereKey($id)->update(['payment_status'=>$status]);return $status;});$this->app->instance(TransactionUtil::class,$util);
        $registers=\Mockery::mock(CashRegisterUtil::class)->makePartial();$registers->shouldNotReceive('addSellPayments');$this->app->instance(CashRegisterUtil::class,$registers);
        Event::fake([\App\Events\ExpenseCreatedOrModified::class,\App\Events\TransactionPaymentAdded::class,\App\Events\TransactionPaymentDeleted::class]);
    }
    private function input():array{return['operationId'=>(string)Str::uuid(),'type'=>'expense.create','form'=>['location_id'=>'1','transaction_date'=>'03/12/2026 10:00','expense_category_id'=>'1','expense_sub_category_id'=>'4','contact_id'=>'1','expense_for'=>'11','tax_id'=>'1','final_total'=>'110','payment'=>[['amount'=>'20','method'=>'cash','account_id'=>'1']]]];}
    private function sync(array $input){return $this->postJson('http://localhost/offline/expenses/sync',$input);}
    public function test_native_create_posts_payment_once_without_a_pos_register()
    {
        $input=$this->input();$first=$this->sync($input)->assertOk()->assertJson(['record'=>['final_total'=>110,'amount_paid'=>20,'payment_status'=>'partial']]);$this->sync($input)->assertOk()->assertExactJson($first->json());$this->assertSame(1,Transaction::count());$this->assertSame(1,DB::table('transaction_payments')->count());$this->assertSame(0,DB::table('cash_register_transactions')->count());
    }
    public function test_native_update_keeps_payments_clears_tax_and_retries_once()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$form=$record['form'];$form['final_total']='150';$form['tax_id']=null;$form['additional_notes']='Updated offline';
        $update=['operationId'=>(string)Str::uuid(),'type'=>'expense.update','targetId'=>$record['id'],'version'=>$record['version'],'form'=>$form];$first=$this->sync($update)->assertOk()->assertJson(['record'=>['final_total'=>150,'amount_paid'=>20,'tax_id'=>null,'additional_notes'=>'Updated offline']]);$this->sync($update)->assertOk()->assertExactJson($first->json());$this->assertSame(1,DB::table('transaction_payments')->count());
    }
    public function test_native_delete_removes_payments_and_accounts_and_retries_without_duplication()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');DB::table('account_transactions')->insert(['transaction_id'=>$record['id']]);$record=OfflineExpenses::record(Transaction::find($record['id']));
        $delete=['operationId'=>(string)Str::uuid(),'type'=>'expense.delete','targetId'=>$record['id'],'version'=>$record['version']];$first=$this->sync($delete)->assertOk()->assertJson(['record'=>['deleted'=>true]]);$this->sync($delete)->assertOk()->assertExactJson($first->json());$this->assertSame(0,Transaction::count());$this->assertSame(0,DB::table('transaction_payments')->count());$this->assertSame(0,\App\AccountTransaction::count());
    }
    public function test_foreign_references_overpayment_and_subcategory_mismatch_are_rejected()
    {
        foreach(['location_id','contact_id','tax_id','expense_category_id']as $field){$input=$this->input();$input['form'][$field]='2';$this->sync($input)->assertStatus(422);}
        $input=$this->input();$input['form']['location_id']='3';$this->sync($input)->assertForbidden();$input=$this->input();$input['form']['payment'][0]['amount']='111';$this->sync($input)->assertStatus(422);$input=$this->input();$input['form']['expense_category_id']='3';$this->sync($input)->assertStatus(422);$this->assertSame(0,Transaction::count());
    }
    public function test_changed_payments_and_closed_registers_block_stale_replay()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$delete=['operationId'=>(string)Str::uuid(),'type'=>'expense.delete','targetId'=>$record['id'],'version'=>$record['version']];DB::table('transaction_payments')->update(['amount'=>25]);$this->sync($delete)->assertStatus(409);
        DB::table('cash_registers')->insert(['id'=>1,'business_id'=>1,'status'=>'closed']);DB::table('cash_register_transactions')->insert(['transaction_id'=>$record['id'],'cash_register_id'=>1]);$delete['version']=OfflineExpenses::record(Transaction::find($record['id']))['version'];$this->sync($delete)->assertStatus(409);$this->assertSame(1,Transaction::count());
    }
    public function test_recurring_and_refund_fields_use_native_types()
    {
        $input=$this->input();$input['form']['is_recurring']=1;$input['form']['recur_interval']=2;$input['form']['recur_interval_type']='months';$input['form']['recur_repetitions']=5;$input['form']['subscription_repeat_on']=15;$this->sync($input)->assertOk()->assertJson(['record'=>['is_recurring'=>1]]);
        $input=$this->input();$input['form']['is_refund']=1;$this->sync($input)->assertOk()->assertJson(['record'=>['type'=>'expense_refund']]);
    }
    private function payment(array $record,array $payments):array{return['operationId'=>(string)Str::uuid(),'type'=>'expense.payment','targetId'=>$record['id'],'version'=>$record['version'],'form'=>['payment'=>$payments]];}
    public function test_native_add_payments_posts_split_payments_once_and_returns_fresh_balance()
    {
        $this->withSession(['business.id'=>1]);$record=$this->sync($this->input())->assertOk()->json('record');
        $input=$this->payment($record,[['amount'=>'30','method'=>'cash','account_id'=>'1','paid_on'=>'03/12/2026 11:00','note'=>'Offline extra payment'],['amount'=>'60','method'=>'cash','paid_on'=>'03/12/2026 12:00']]);
        $first=$this->sync($input)->assertOk()->assertJson(['record'=>['amount_paid'=>110,'payment_due'=>0,'payment_status'=>'paid']]);$this->sync($input)->assertOk()->assertExactJson($first->json());$this->assertSame(3,DB::table('transaction_payments')->count());$this->assertSame(0,DB::table('cash_register_transactions')->count());$this->assertNotSame($record['version'],$first->json('record.version'));
    }
    public function test_add_payment_validates_remaining_balance_account_credentials_and_current_version()
    {
        $this->withSession(['business.id'=>1]);$record=$this->sync($this->input())->assertOk()->json('record');$base=['amount'=>'10','method'=>'cash','paid_on'=>'03/12/2026 11:00'];
        foreach([['amount'=>'91'],['amount'=>'0'],['account_id'=>'2'],['card_number'=>'4111'],['method'=>'advance'],['paid_on'=>'']]as $change)$this->sync($this->payment($record,[array_replace($base,$change)]))->assertStatus(422);
        $this->assertSame(1,DB::table('transaction_payments')->count());DB::table('transaction_payments')->update(['amount'=>25]);$this->sync($this->payment($record,[$base]))->assertStatus(409);
    }
    public function test_add_payment_checks_permission_and_closed_original_register()
    {
        $record=$this->sync($this->input())->assertOk()->json('record');$payment=['amount'=>'10','method'=>'cash','paid_on'=>'03/12/2026 11:00'];
        DB::table('cash_registers')->insert(['id'=>1,'business_id'=>1,'status'=>'closed']);DB::table('cash_register_transactions')->insert(['transaction_id'=>$record['id'],'cash_register_id'=>1]);$record=OfflineExpenses::record(Transaction::find($record['id']));$this->sync($this->payment($record,[$payment]))->assertStatus(409);
        foreach(['all_expense.access','view_own_expense','purchase.payments','sell.payments','hms.add_booking_payment']as $permission)$this->actor->shouldReceive('can')->with($permission)->andReturn(false);$this->sync($this->payment($record,[$payment]))->assertForbidden();
    }
    public function test_native_payment_failure_rolls_back_the_whole_split_batch()
    {
        $this->withSession(['business.id'=>1]);$record=$this->sync($this->input())->assertOk()->json('record');$input=$this->payment($record,[['amount'=>'10','method'=>'cash','paid_on'=>'03/12/2026 11:00'],['amount'=>'10','method'=>'cash','paid_on'=>'invalid date']]);
        $this->sync($input)->assertStatus(422);$this->assertSame(1,DB::table('transaction_payments')->count());$this->assertEquals(20,DB::table('transaction_payments')->sum('amount'));$this->assertSame(1,OfflineOperation::count());
    }
}
