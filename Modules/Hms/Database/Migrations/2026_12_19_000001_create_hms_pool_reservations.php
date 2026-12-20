<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('hms_pool_facilities', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id(); $t->unsignedInteger('business_id')->index(); $t->unsignedInteger('location_id');
            $t->string('name'); $t->unsignedInteger('capacity'); $t->unsignedInteger('slot_capacity');
            $t->string('opens', 5); $t->string('closes', 5); $t->json('weekdays'); $t->json('visitor_types');
            $t->unsignedInteger('slot_minutes'); $t->unsignedInteger('buffer_minutes');
            $t->boolean('active'); $t->unsignedInteger('version')->default(1); $t->timestamps();
        });
        Schema::create('hms_pool_rates', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id(); $t->unsignedInteger('business_id')->index(); $t->unsignedBigInteger('facility_id')->index();
            $t->string('name'); $t->string('visitor_type', 20); $t->string('mode', 20);
            $t->decimal('adult_price', 18, 4); $t->decimal('child_price', 18, 4); $t->decimal('group_price', 18, 4);
            $t->unsignedInteger('min_people'); $t->unsignedInteger('max_people');
            $t->date('effective_from'); $t->date('effective_to'); $t->unsignedInteger('tax_id')->nullable();
            $t->decimal('service_percent', 7, 4); $t->boolean('complimentary'); $t->string('complimentary_reason')->nullable();
            $t->boolean('active')->default(true); $t->unsignedInteger('version')->default(1); $t->timestamps();
        });
        Schema::create('hms_pool_bookings', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('facility_id');
            $t->unsignedInteger('contact_id'); $t->unsignedInteger('stay_id')->nullable(); $t->unsignedBigInteger('rate_id');
            $t->string('visitor_type', 20); $t->date('operating_date');
            // Pool instants are UTC; operating_date belongs to the business timezone.
            $t->dateTime('starts_at'); $t->dateTime('ends_at'); $t->dateTime('buffered_end');
            $t->unsignedInteger('adults'); $t->unsignedInteger('children'); $t->unsignedInteger('people');
            $t->decimal('total', 18, 4); $t->string('status', 24); $t->string('payment_status', 24);
            $t->json('snapshot'); $t->string('source', 80); $t->text('notes')->nullable();
            $t->uuid('creation_key'); $t->string('fingerprint', 64); $t->unsignedInteger('created_by');
            $t->dateTime('policy_ack_at'); $t->unsignedInteger('version')->default(1); $t->timestamps();
            $t->unique(['business_id', 'creation_key'], 'hms_pool_booking_retry');
            $t->index(['facility_id', 'status', 'starts_at'], 'hms_pool_capacity');
        });
        Schema::create('hms_pool_closures', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('facility_id')->index();
            $t->dateTime('starts_at'); $t->dateTime('ends_at'); $t->text('reason'); $t->unsignedInteger('created_by');
            $t->timestamps();
        });
        Schema::create('hms_pool_audits', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('facility_id')->index();
            $t->unsignedInteger('actor_id'); $t->string('action'); $t->json('details'); $t->timestamp('created_at');
        });
    }

    public function down()
    {
        foreach (['audits', 'closures', 'bookings', 'rates', 'facilities'] as $table) Schema::dropIfExists('hms_pool_'.$table);
    }
};
