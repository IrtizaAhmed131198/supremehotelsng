<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('offline_operations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('user_id');
            $table->uuid('operation_id');
            $table->string('fingerprint', 64);
            $table->json('result');
            $table->timestamps();
            $table->unique(['business_id', 'user_id', 'operation_id'], 'offline_operation_owner_unique');
        });
    }

    public function down()
    {
        Schema::dropIfExists('offline_operations');
    }
};
