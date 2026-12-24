<?php
namespace Tests\Support;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
class PoolFinancialFixture
{
    public static function install(): void
    {
        if(!Schema::hasTable('system'))Schema::create('system',function(Blueprint $t){$t->string('key');$t->text('value')->nullable();});
        Schema::table('business',function(Blueprint $t){$t->text('custom_labels')->nullable();$t->text('ref_no_prefixes')->nullable();});
        Schema::table('business_locations',function(Blueprint $t){$t->integer('invoice_scheme_id')->default(1);$t->text('default_payment_accounts')->nullable();});
        Schema::table('transactions',function(Blueprint $t){
            foreach(['location_id','created_by','tax_id','hms_booking_id','hms_room_id','return_parent_id'] as $c)$t->integer($c)->nullable();
            foreach(['invoice_no','source','discount_type','payment_status','hms_room_number','additional_notes'] as $c)$t->text($c)->nullable();
            foreach(['final_total','total_before_tax','tax_amount','discount_amount'] as $c)$t->decimal($c,22,4)->default(0);
            $t->dateTime('transaction_date')->nullable();$t->boolean('is_suspend')->default(false);$t->boolean('is_direct_sale')->default(false);$t->decimal('rp_earned',22,4)->default(0);$t->timestamps();
        });
        Schema::create('invoice_schemes',function(Blueprint $t){$t->id();$t->integer('business_id');$t->boolean('is_default');$t->string('scheme_type');$t->string('prefix');$t->string('number_type');$t->integer('start_number');$t->integer('invoice_count');$t->integer('total_digits');$t->timestamps();});
        DB::table('invoice_schemes')->insert(['id'=>1,'business_id'=>1,'is_default'=>1,'scheme_type'=>'blank','prefix'=>'TEST-','number_type'=>'sequential','start_number'=>1,'invoice_count'=>0,'total_digits'=>5]);
        Schema::create('reference_counts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('ref_type');$t->integer('ref_count');$t->timestamps();});
        Schema::create('products',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->string('type');$t->boolean('enable_stock');$t->boolean('is_inactive');$t->softDeletes();});
        Schema::create('variations',function(Blueprint $t){$t->id();$t->integer('product_id');$t->string('sub_sku');$t->softDeletes();});
        Schema::create('product_locations',function(Blueprint $t){$t->integer('product_id');$t->integer('location_id');});
        DB::table('products')->insert(['id'=>1,'business_id'=>1,'name'=>'Test service','type'=>'single','enable_stock'=>0,'is_inactive'=>0]);DB::table('variations')->insert(['id'=>1,'product_id'=>1,'sub_sku'=>'TEST-SERVICE']);DB::table('product_locations')->insert(['product_id'=>1,'location_id'=>1]);
        Schema::create('transaction_sell_lines',function(Blueprint $t){$t->id();foreach(['transaction_id','product_id','variation_id'] as $c)$t->integer($c);foreach(['quantity','unit_price_before_discount','unit_price','unit_price_inc_tax','item_tax','quantity_returned'] as $c)$t->decimal($c,22,4)->default(0);$t->integer('tax_id')->nullable();$t->text('sell_line_note')->nullable();$t->timestamps();});
        Schema::create('transaction_payments',function(Blueprint $t){$t->id();foreach(['business_id','transaction_id','created_by','payment_for'] as $c)$t->integer($c);$t->integer('account_id')->nullable();$t->integer('parent_id')->nullable();$t->decimal('amount',22,4);$t->string('method');$t->boolean('is_return')->default(0);$t->dateTime('paid_on');$t->text('note')->nullable();$t->string('payment_ref_no');$t->timestamps();});
        Schema::create('accounts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->string('name');$t->boolean('is_closed')->default(false);$t->softDeletes();$t->timestamps();});
        DB::table('accounts')->insert(['id'=>1,'business_id'=>1,'name'=>'Test bank','is_closed'=>0]);
        Schema::create('account_transactions',function(Blueprint $t){$t->id();foreach(['account_id','created_by','transaction_id','transaction_payment_id'] as $c)$t->integer($c);$t->integer('transfer_transaction_id')->nullable();$t->string('type');$t->string('sub_type')->nullable();$t->dateTime('operation_date');$t->decimal('amount',22,4);$t->text('note')->nullable();$t->softDeletes();$t->timestamps();});
        Schema::create('hms_rooms',function(Blueprint $t){$t->id();$t->string('room_number');});DB::table('hms_rooms')->insert(['id'=>1,'room_number'=>'101']);
        Schema::create('hms_booking_lines',function(Blueprint $t){$t->id();$t->integer('transaction_id');$t->integer('hms_room_id');});DB::table('hms_booking_lines')->insert(['transaction_id'=>1,'hms_room_id'=>1]);
        Schema::create('hms_folio_receipts',function(Blueprint $t){$t->id();$t->integer('business_id');$t->integer('booking_id');$t->uuid('operation_id');$t->string('fingerprint');$t->text('result');$t->timestamps();});
        if(DB::getDriverName()==='sqlite')DB::connection()->getPdo()->sqliteCreateFunction('IF',fn($c,$yes,$no)=>$c?$yes:$no,3);
        // Other isolated suites use narrower native tables in the same PHP process.
        // Eloquent caches guardable columns by model class, not by connection/schema.
        // Re-read this fixture's real columns before creating native Pool sales.
        $columns=new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class,'guardableColumns');
        $columns->setAccessible(true);$columns->setValue(null,[]);
    }
}
