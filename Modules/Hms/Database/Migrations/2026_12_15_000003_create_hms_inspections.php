<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('hms_housekeeping_policies', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id')->unique();
            $t->boolean('allow_self_inspection'); $t->boolean('require_ready_checkin');
            $t->unsignedInteger('checkout_due_minutes'); $t->unsignedInteger('version')->default(1);
            $t->unsignedInteger('updated_by'); $t->timestamps();
        });
        Schema::create('hms_housekeeping_checklists', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->uuid('template_key');
            $t->unsignedInteger('revision'); $t->string('name');
            $t->unsignedBigInteger('room_type_id')->nullable(); $t->json('items');
            $t->boolean('active')->default(true); $t->unsignedInteger('created_by'); $t->timestamps();
            $t->unique(['business_id', 'template_key', 'revision'], 'hms_hk_checklist_revision');
        });
        Schema::create('hms_housekeeping_inspections', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('hms_room_id'); $t->unsignedInteger('task_version');
            $t->unsignedInteger('inspector_id'); $t->json('checklist'); $t->json('results');
            $t->json('policy_snapshot');
            $t->string('decision'); $t->text('comments'); $t->timestamp('created_at');
            $t->unique(['task_id', 'task_version']); $t->index(['business_id', 'created_at']);
        });
        Schema::create('hms_housekeeping_release_receipts', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->string('source_key');
            $t->unsignedBigInteger('hms_room_id'); $t->unsignedBigInteger('task_id'); $t->timestamp('created_at');
            $t->unique(['business_id', 'source_key', 'hms_room_id'], 'hms_hk_release_source');
        });
        Schema::create('hms_housekeeping_policy_histories', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('business_id'); $t->unsignedInteger('actor_id');
            $t->json('before')->nullable(); $t->json('after'); $t->timestamp('created_at');
        });
        Schema::table('hms_housekeeping_tasks', function (Blueprint $t) {
            $t->json('inspection_snapshot')->nullable();
            $t->string('inspection_decision')->nullable();
            $t->unsignedInteger('inspector_id')->nullable();
        });
        // Standard starter checklist from the implementation plan; editable by versioned revisions.
        if (Schema::hasTable('business') && Schema::hasColumn('business', 'owner_id')) {
            foreach (\Illuminate\Support\Facades\DB::table('hms_room_types')->whereNull('deleted_at')->distinct()->pluck('business_id') as $businessId) {
                $ownerId = \Illuminate\Support\Facades\DB::table('business')->where('id', $businessId)->value('owner_id');
                if (!$ownerId) continue;
                \Illuminate\Support\Facades\DB::table('hms_housekeeping_checklists')->insert([
                    'business_id' => $businessId, 'template_key' => (string)\Illuminate\Support\Str::uuid(), 'revision' => 1,
                    'name' => 'Standard room inspection', 'room_type_id' => null,
                    'items' => json_encode(['Bed and linen', 'Bathroom', 'Towels', 'Toiletries', 'Floor and waste', 'Dusting', 'Air conditioning', 'TV and lights', 'Minibar (where applicable)', 'Door and lock']),
                    'active' => true, 'created_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down()
    {
        Schema::table('hms_housekeeping_tasks', fn (Blueprint $t) => $t->dropColumn(['inspection_snapshot', 'inspection_decision', 'inspector_id']));
        foreach (['hms_housekeeping_policy_histories', 'hms_housekeeping_release_receipts', 'hms_housekeeping_inspections', 'hms_housekeeping_checklists', 'hms_housekeeping_policies'] as $table) Schema::dropIfExists($table);
    }
};
