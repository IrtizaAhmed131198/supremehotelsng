<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up()
    {
        Schema::table('hms_pool_facilities',function(Blueprint $t){$t->boolean('notifications_enabled')->default(false);$t->unsignedInteger('session_warning_minutes')->nullable();});
        Schema::table('hms_pool_bookings',fn(Blueprint $t)=>$t->boolean('walkin')->nullable());
        Schema::table('hms_pool_closures',function(Blueprint $t){$t->unsignedInteger('version')->default(1);$t->dateTime('released_at')->nullable();$t->unsignedInteger('released_by')->nullable();$t->text('release_reason')->nullable();$t->unsignedBigInteger('inspection_id')->nullable();$t->unsignedBigInteger('inspection_after_id')->nullable();});
        Schema::create('hms_pool_checklists',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id');$t->string('kind',20);$t->unsignedInteger('revision');$t->string('name',150);$t->json('items');$t->unsignedInteger('valid_minutes');$t->unsignedInteger('created_by');$t->text('reason');$t->dateTime('created_at');$t->unique(['facility_id','kind','revision'],'hms_pool_checklist_revision');
        });
        Schema::create('hms_pool_safety_logs',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id')->index();$t->unsignedBigInteger('checklist_id');$t->string('kind',20);$t->date('operating_date');$t->json('snapshot');$t->json('results');$t->boolean('passed');$t->boolean('critical_failure');$t->boolean('supervisor');$t->text('notes');$t->text('evidence')->nullable();$t->unsignedInteger('created_by');$t->dateTime('performed_at');$t->dateTime('valid_until');
        });
        Schema::create('hms_pool_incidents',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id')->index();$t->unsignedBigInteger('booking_id')->nullable();$t->string('severity',20);$t->string('title',150);$t->text('details');$t->text('evidence')->nullable();$t->dateTime('happened_at');$t->dateTime('created_at');$t->unsignedInteger('created_by');$t->string('status',20)->default('open');$t->unsignedInteger('version')->default(1);$t->text('corrective_action')->nullable();$t->dateTime('resolved_at')->nullable();$t->unsignedInteger('resolved_by')->nullable();
        });
        Schema::create('hms_pool_holds',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id')->index();$t->string('source_kind',20);$t->unsignedBigInteger('source_id')->nullable();$t->text('reason');$t->dateTime('opened_at');$t->unsignedInteger('created_by');$t->unsignedInteger('version')->default(1);$t->dateTime('released_at')->nullable();$t->unsignedInteger('released_by')->nullable();$t->text('release_reason')->nullable();$t->unsignedBigInteger('inspection_id')->nullable();$t->unsignedBigInteger('inspection_after_id')->nullable();
        });
        Schema::create('hms_pool_safety_receipts',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id');$t->uuid('operation_id');$t->string('fingerprint',64);$t->string('action',30);$t->json('result');$t->unsignedInteger('actor_id');$t->dateTime('created_at');$t->unique(['business_id','operation_id'],'hms_pool_safety_retry');
        });
        Schema::create('hms_pool_outbox',function(Blueprint $t){
            $t->engine='InnoDB';$t->id();$t->unsignedInteger('business_id');$t->unsignedBigInteger('facility_id');$t->string('source_kind',20);$t->unsignedBigInteger('source_id');$t->unsignedInteger('source_version');$t->string('event',40);$t->string('reference',80);$t->unsignedInteger('attempts')->default(0);$t->dateTime('created_at');$t->dateTime('delivered_at')->nullable();$t->unique(['source_kind','source_id','source_version','event'],'hms_pool_outbox_event');
        });
    }
    public function down()
    {
        foreach(['outbox','safety_receipts','holds','incidents','safety_logs','checklists'] as $table)Schema::dropIfExists('hms_pool_'.$table);
        Schema::table('hms_pool_closures',fn(Blueprint $t)=>$t->dropColumn(['version','released_at','released_by','release_reason','inspection_id','inspection_after_id']));
        Schema::table('hms_pool_bookings',fn(Blueprint $t)=>$t->dropColumn('walkin'));
        Schema::table('hms_pool_facilities',fn(Blueprint $t)=>$t->dropColumn(['notifications_enabled','session_warning_minutes']));
    }
};
