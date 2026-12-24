<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up()
    {
        Schema::table('hms_photography_bookings',function(Blueprint $t){$t->json('operational_snapshot')->nullable();$t->decimal('current_total',18,4)->nullable();$t->unsignedInteger('credit_id')->nullable();});
        Schema::create('hms_photography_sessions',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('booking_id')->unique();
            $t->unsignedInteger('people');$t->unsignedInteger('crew');$t->json('equipment');
            $t->dateTime('started_at');$t->dateTime('ended_at')->nullable();$t->unsignedInteger('started_by');$t->unsignedInteger('ended_by')->nullable();
            $t->json('contract');$t->json('exit_calculation')->nullable();$t->timestamps();
            $t->index(['business_id','ended_at']);
        });
        Schema::create('hms_photography_fees',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('booking_id')->index();
            $t->string('kind',20);$t->decimal('amount',18,4);$t->json('snapshot');$t->unsignedInteger('sale_id')->nullable()->unique();
            $t->unsignedInteger('credit_id')->nullable();$t->unsignedInteger('created_by');$t->timestamps();
        });
        Schema::create('hms_photography_amendments',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('booking_id')->index();
            $t->string('kind',20);$t->json('before');$t->json('after');$t->unsignedInteger('approved_by');$t->text('reason');$t->timestamps();
        });
        Schema::create('hms_photography_incidents',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('venue_id')->index();
            $t->unsignedBigInteger('booking_id')->nullable();$t->dateTime('occurred_at');$t->string('category',80);
            $t->text('description');$t->text('evidence_note')->nullable();$t->string('state',20);$t->unsignedInteger('reported_by');
            $t->text('resolution')->nullable();$t->unsignedInteger('resolved_by')->nullable();$t->dateTime('resolved_at')->nullable();
            $t->uuid('operation_id');$t->string('fingerprint',64);$t->unsignedInteger('version')->default(1);$t->timestamps();
            $t->unique(['business_id','operation_id'],'hms_photo_incident_retry');
        });
    }
    public function down()
    {
        foreach(['incidents','amendments','fees','sessions'] as $table)Schema::dropIfExists('hms_photography_'.$table);
        Schema::table('hms_photography_bookings',fn(Blueprint $t)=>$t->dropColumn(['operational_snapshot','current_total','credit_id']));
    }
};
