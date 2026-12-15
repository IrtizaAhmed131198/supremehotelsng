<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        // No backfill: absent state explicitly means Unverified, including newly created rooms.
        Schema::create('hms_housekeeping_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('hms_room_id')->unique();
            $table->string('status')->default('unverified');
            $table->boolean('dnd')->default(false);
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });
        Schema::create('hms_housekeeping_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('hms_room_id');
            $table->unsignedInteger('actor_id');
            $table->string('action');
            $table->string('from_status');
            $table->string('to_status');
            $table->boolean('from_dnd');
            $table->boolean('to_dnd');
            $table->unsignedInteger('version');
            $table->text('reason');
            $table->timestamp('created_at');
            $table->index(['business_id', 'hms_room_id', 'id'], 'hms_hk_history_room');
        });
    }

    public function down()
    {
        Schema::dropIfExists('hms_housekeeping_histories');
        Schema::dropIfExists('hms_housekeeping_states');
    }
};
