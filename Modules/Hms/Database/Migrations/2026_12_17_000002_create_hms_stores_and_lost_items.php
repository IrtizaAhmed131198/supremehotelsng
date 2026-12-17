<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('hms_supply_items', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedInteger('location_id'); $t->unsignedInteger('variation_id'); $t->unsignedInteger('unit_id');
            $t->string('mode'); $t->decimal('minimum_qty', 22, 4)->default(0); $t->unsignedInteger('version')->default(1); $t->unsignedInteger('created_by'); $t->timestamps();
            $t->unique(['business_id', 'location_id', 'variation_id'], 'hms_supply_item_unique');
        });
        Schema::create('hms_supply_balances', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('item_id'); $t->string('state'); $t->unsignedInteger('custodian_id')->default(0); $t->decimal('quantity', 22, 4)->default(0);
            $t->unique(['item_id', 'state', 'custodian_id'], 'hms_supply_balance_unique');
        });
        Schema::create('hms_supply_movements', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('item_id'); $t->uuid('operation_key'); $t->string('fingerprint', 64);
            $t->string('action'); $t->decimal('quantity', 22, 4); $t->string('from_state')->nullable(); $t->string('to_state')->nullable(); $t->unsignedInteger('custodian_id')->default(0);
            $t->unsignedBigInteger('room_id')->nullable(); $t->unsignedBigInteger('task_id')->nullable(); $t->unsignedInteger('native_transaction_id')->nullable()->unique();
            $t->unsignedInteger('actor_id'); $t->text('reason'); $t->json('snapshot'); $t->timestamp('created_at');
            $t->unique(['business_id', 'operation_key']); $t->index(['business_id', 'item_id', 'id']);
        });
        Schema::create('hms_lost_items', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->uuid('creation_key'); $t->string('fingerprint', 64);
            $t->text('description'); $t->unsignedBigInteger('room_id')->nullable(); $t->unsignedBigInteger('task_id')->nullable(); $t->string('found_place'); $t->dateTime('found_at');
            $t->unsignedInteger('finder_id'); $t->string('storage_location'); $t->unsignedInteger('guest_id')->nullable(); $t->text('notes')->nullable();
            $t->string('status')->default('found'); $t->unsignedInteger('version')->default(1); $t->string('photo_path')->nullable(); $t->string('photo_mime')->nullable();
            $t->string('recipient')->nullable(); $t->text('handover_evidence')->nullable(); $t->dateTime('released_at')->nullable(); $t->unsignedInteger('released_by')->nullable(); $t->timestamps();
            $t->unique(['business_id', 'creation_key']);
        });
        Schema::create('hms_lost_item_histories', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('item_id'); $t->unsignedInteger('actor_id'); $t->string('action');
            $t->json('before')->nullable(); $t->json('after'); $t->text('reason'); $t->timestamp('created_at'); $t->index(['business_id', 'item_id', 'id']);
        });
    }
    public function down()
    {
        foreach (['hms_lost_item_histories', 'hms_lost_items', 'hms_supply_movements', 'hms_supply_balances', 'hms_supply_items'] as $table) Schema::dropIfExists($table);
    }
};
