<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedInteger('hms_booking_id')->nullable()->index();
            $table->unsignedInteger('hms_room_id')->nullable();
            $table->string('hms_room_number')->nullable();
        });
        Schema::create('hms_folio_receipts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('booking_id');
            $table->uuid('operation_id');
            $table->string('fingerprint', 64);
            $table->text('result');
            $table->timestamps();
            $table->unique(['business_id', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hms_folio_receipts');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['hms_booking_id']);
            $table->dropColumn(['hms_booking_id', 'hms_room_id', 'hms_room_number']);
        });
    }
};
