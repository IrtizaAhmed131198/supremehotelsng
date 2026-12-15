<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('hms_housekeeping_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('hms_room_id');
            $table->uuid('creation_key');
            $table->string('type');
            $table->string('priority');
            $table->string('status')->default('new');
            $table->unsignedInteger('assignee_id')->nullable();
            $table->unsignedInteger('created_by');
            $table->dateTime('due_at');
            $table->unsignedInteger('expected_minutes')->nullable();
            $table->text('instructions')->nullable();
            $table->text('completion_notes')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['business_id', 'creation_key', 'hms_room_id'], 'hms_hk_task_creation');
            $table->index(['business_id', 'assignee_id', 'status'], 'hms_hk_task_assignee');
            $table->index(['business_id', 'hms_room_id', 'status'], 'hms_hk_task_room');
            $table->index(['business_id', 'due_at']);
        });
        Schema::create('hms_housekeeping_task_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('task_id');
            $table->unsignedInteger('actor_id');
            $table->string('action');
            $table->json('before')->nullable();
            $table->json('after');
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
            $table->index(['business_id', 'task_id', 'id'], 'hms_hk_task_history');
        });
    }

    public function down()
    {
        Schema::dropIfExists('hms_housekeeping_task_histories');
        Schema::dropIfExists('hms_housekeeping_tasks');
    }
};
