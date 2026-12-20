<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up()
    {
        Schema::table('hms_pool_facilities',function(Blueprint $t){$t->unsignedInteger('service_variation_id')->nullable();$t->boolean('allow_walkins')->default(false);});
        Schema::table('hms_pool_bookings',function(Blueprint $t){$t->unsignedInteger('sale_id')->nullable()->unique();$t->unsignedInteger('credit_id')->nullable()->unique();$t->dateTime('completed_at')->nullable();});
        Schema::create('hms_pool_attendances',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id')->index();$t->unsignedBigInteger('booking_id')->index();
            $t->unsignedInteger('adults');$t->unsignedInteger('children');$t->unsignedInteger('exited_adults')->default(0);$t->unsignedInteger('exited_children')->default(0);
            $t->string('pass_reference',100)->nullable();$t->dateTime('admitted_at');$t->unsignedInteger('admitted_by');$t->dateTime('last_exit_at')->nullable();$t->unsignedInteger('last_exit_by')->nullable();$t->timestamps();
        });
        Schema::create('hms_pool_operations',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id');$t->unsignedBigInteger('booking_id');$t->unsignedInteger('actor_id');
            $t->uuid('operation_id');$t->string('action',30);$t->string('fingerprint',64);$t->json('result');$t->timestamp('created_at');$t->unique(['business_id','operation_id'],'hms_pool_operation_retry');
        });
    }
    public function down()
    {
        Schema::dropIfExists('hms_pool_operations');Schema::dropIfExists('hms_pool_attendances');
        Schema::table('hms_pool_bookings',function(Blueprint $t){$t->dropUnique(['sale_id']);$t->dropUnique(['credit_id']);$t->dropColumn(['sale_id','credit_id','completed_at']);});
        Schema::table('hms_pool_facilities',fn(Blueprint $t)=>$t->dropColumn(['service_variation_id','allow_walkins']));
    }
};
