<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up()
    {
        Schema::create('hms_housekeeping_options', function (Blueprint $t) {
            $t->unsignedInteger('business_id')->primary(); $t->json('task_types'); $t->json('priorities');
            $t->unsignedInteger('default_due_minutes')->nullable(); $t->unsignedInteger('expected_minutes')->nullable();
            $t->boolean('notifications_enabled')->default(true); $t->boolean('qr_enabled')->default(false);
            $t->unsignedInteger('version')->default(1); $t->unsignedInteger('updated_by'); $t->timestamps();
        });
        Schema::create('hms_housekeeping_outbox', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->string('source_kind'); $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('source_version'); $t->string('event'); $t->string('reference');
            $t->unsignedInteger('attempts')->default(0); $t->timestamp('delivered_at')->nullable(); $t->timestamp('created_at');
            $t->unique(['business_id','source_kind','source_id','source_version','event'], 'hms_hk_outbox_event');
        });
        Schema::create('hms_housekeeping_room_qr', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('room_id')->unique(); $t->uuid('token')->unique();
            $t->unsignedInteger('version')->default(1); $t->timestamps();
        });
        Schema::create('hms_housekeeping_operations_audit', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedInteger('actor_id'); $t->string('action');
            $t->json('before')->nullable(); $t->json('after'); $t->text('reason'); $t->timestamp('created_at');
        });
    }
    public function down()
    {
        foreach (['hms_housekeeping_operations_audit','hms_housekeeping_room_qr','hms_housekeeping_outbox','hms_housekeeping_options'] as $table) Schema::dropIfExists($table);
    }
};
