<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('hms_service_tickets', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->string('kind');
            $t->unsignedBigInteger('hms_room_id'); $t->unsignedBigInteger('booking_id')->nullable();
            $t->unsignedBigInteger('task_id')->nullable(); $t->unsignedBigInteger('inspection_id')->nullable();
            $t->unsignedBigInteger('request_id')->nullable();
            $t->uuid('creation_key'); $t->string('fingerprint', 64);
            $t->string('category'); $t->text('description'); $t->string('priority');
            $t->string('source_department'); $t->string('availability_impact')->nullable();
            $t->unsignedInteger('reporter_id'); $t->unsignedInteger('assignee_id')->nullable();
            $t->string('status'); $t->unsignedInteger('version')->default(1);
            $t->dateTime('received_at'); $t->dateTime('due_at')->nullable();
            $t->dateTime('started_at')->nullable(); $t->dateTime('completed_at')->nullable();
            $t->dateTime('resolved_at')->nullable(); $t->dateTime('closed_at')->nullable();
            $t->text('resolution_notes')->nullable();
            $t->unsignedBigInteger('unavailable_id')->nullable(); $t->dateTime('block_released_at')->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'kind', 'creation_key'], 'hms_service_ticket_creation');
            $t->index(['business_id', 'kind', 'status'], 'hms_service_ticket_queue');
            $t->index(['business_id', 'assignee_id']); $t->index(['business_id', 'hms_room_id']);
        });
        Schema::create('hms_service_ticket_histories', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('ticket_id');
            $t->unsignedInteger('actor_id'); $t->string('action'); $t->json('before')->nullable();
            $t->json('after'); $t->text('notes')->nullable(); $t->timestamp('created_at');
            $t->index(['business_id', 'ticket_id', 'id'], 'hms_service_ticket_history');
        });
        Schema::create('hms_service_ticket_photos', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('ticket_id');
            $t->string('path'); $t->string('mime'); $t->unsignedInteger('uploaded_by'); $t->timestamp('created_at');
        });
        Schema::table('hms_room_unavailables', function (Blueprint $t) { $t->unsignedBigInteger('hms_maintenance_ticket_id')->nullable()->unique(); });
    }

    public function down()
    {
        Schema::table('hms_room_unavailables', fn (Blueprint $t) => $t->dropColumn('hms_maintenance_ticket_id'));
        foreach (['hms_service_ticket_photos', 'hms_service_ticket_histories', 'hms_service_tickets'] as $table) Schema::dropIfExists($table);
    }
};
