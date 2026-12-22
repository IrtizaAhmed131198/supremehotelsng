<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        // Settings are versioned, business scoped documents. Rates/exemptions are
        // append-only revisions; bookings also retain their entire pricing contract.
        Schema::create('hms_photography_settings', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id(); $t->unsignedInteger('business_id');
            $t->string('kind', 20); $t->string('name', 150); $t->unsignedInteger('location_id')->nullable();
            $t->json('config'); $t->boolean('active'); $t->unsignedInteger('sort_order')->default(0);
            $t->unsignedInteger('version')->default(1); $t->timestamps();
            $t->index(['business_id', 'kind', 'active'], 'hms_photo_setup');
        });
        Schema::create('hms_photography_bookings', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id(); $t->unsignedInteger('business_id');
            $t->unsignedBigInteger('category_id'); $t->unsignedInteger('contact_id');
            $t->unsignedInteger('stay_id')->nullable(); $t->string('visitor_type', 20);
            $t->date('operating_date'); $t->dateTime('starts_at'); $t->dateTime('ends_at');
            $t->unsignedInteger('people'); $t->unsignedInteger('crew'); $t->json('equipment');
            $t->decimal('total', 18, 4); $t->string('status', 24); $t->string('payment_status', 24);
            $t->json('snapshot'); $t->text('activity'); $t->text('notes')->nullable();
            $t->uuid('creation_key'); $t->string('fingerprint', 64); $t->unsignedInteger('created_by');
            $t->dateTime('policy_ack_at'); $t->unsignedInteger('version')->default(1); $t->timestamps();
            $t->unique(['business_id', 'creation_key'], 'hms_photo_retry');
            $t->index(['business_id', 'operating_date', 'status'], 'hms_photo_calendar');
        });
        Schema::create('hms_photography_booking_venues', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id(); $t->unsignedBigInteger('booking_id'); $t->unsignedBigInteger('venue_id');
            $t->dateTime('starts_at'); $t->dateTime('buffered_end'); $t->unsignedInteger('people');
            $t->unique(['booking_id', 'venue_id'], 'hms_photo_booking_venue');
            $t->index(['venue_id', 'starts_at'], 'hms_photo_overlap');
        });
        Schema::create('hms_photography_audits', function (Blueprint $t) {
            $t->engine = 'InnoDB'; $t->id(); $t->unsignedInteger('business_id');
            $t->unsignedInteger('actor_id'); $t->unsignedBigInteger('setting_id')->nullable();
            $t->unsignedBigInteger('booking_id')->nullable(); $t->string('action', 40);
            $t->json('details'); $t->timestamp('created_at');
            $t->index(['business_id', 'setting_id'], 'hms_photo_audit');
        });
    }

    public function down()
    {
        foreach (['audits', 'booking_venues', 'bookings', 'settings'] as $table) Schema::dropIfExists('hms_photography_'.$table);
    }
};
