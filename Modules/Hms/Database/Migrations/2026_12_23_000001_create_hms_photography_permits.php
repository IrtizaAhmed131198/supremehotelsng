<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::table('hms_photography_settings',function(Blueprint $t){$t->unsignedInteger('service_variation_id')->nullable();});
        Schema::table('hms_photography_bookings',function(Blueprint $t){
            $t->unsignedInteger('sale_id')->nullable()->unique();
            $t->unsignedInteger('approved_by')->nullable();$t->dateTime('approved_at')->nullable();
            $t->unsignedInteger('exemption_approved_by')->nullable();$t->dateTime('exemption_approved_at')->nullable();
        });
        Schema::create('hms_photography_operations',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('booking_id');
            $t->unsignedInteger('actor_id');$t->uuid('operation_id');$t->string('fingerprint',64);
            $t->string('action',30);$t->text('reason');$t->json('result');$t->timestamp('created_at');
            $t->unique(['business_id','operation_id'],'hms_photo_operation_retry');$t->index('booking_id');
        });
        Schema::create('hms_photography_permits',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('booking_id')->unique();
            $t->string('reference',60)->unique();$t->string('state',20);$t->unsignedInteger('issued_by');
            $t->dateTime('issued_at');$t->json('snapshot');$t->unsignedInteger('version')->default(1);$t->timestamps();
            $t->index(['business_id','state']);
        });
    }
    public function down()
    {
        Schema::dropIfExists('hms_photography_permits');Schema::dropIfExists('hms_photography_operations');
        Schema::table('hms_photography_bookings',function(Blueprint $t){$t->dropUnique(['sale_id']);$t->dropColumn(['sale_id','approved_by','approved_at','exemption_approved_by','exemption_approved_at']);});
        Schema::table('hms_photography_settings',fn(Blueprint $t)=>$t->dropColumn('service_variation_id'));
    }
};
