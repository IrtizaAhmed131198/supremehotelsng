<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Hms\Entities\HmsHousekeepingTask;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Services\HousekeepingService;
use Modules\Hms\Services\HousekeepingTaskService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HousekeepingTasksTest extends TestCase
{
    private $service;
    private $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'housekeeping_tasks_test', 'database.connections.housekeeping_tasks_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('housekeeping_tasks_test');
        Schema::create('hms_room_types', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->integer('hms_floor_id')->nullable(); $t->string('type')->default('Standard'); $t->softDeletes(); });
        Schema::create('hms_rooms', function (Blueprint $t) { $t->id(); $t->integer('hms_room_type_id'); $t->string('room_number'); $t->softDeletes(); });
        Schema::create('hms_floors', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('name'); });
        Schema::create('transactions', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('type'); $t->string('status'); $t->timestamp('check_in')->nullable(); $t->timestamp('check_out')->nullable(); });
        Schema::create('hms_booking_lines', function (Blueprint $t) { $t->id(); $t->integer('transaction_id'); $t->integer('hms_room_id'); });
        Schema::create('hms_room_unavailables', function (Blueprint $t) { $t->id(); $t->integer('hms_rooms_id'); $t->date('date_from'); $t->date('date_to'); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('user_type')->default('user'); $t->string('status')->default('active'); $t->boolean('allow_login')->default(true); $t->string('username'); $t->string('first_name'); $t->string('last_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        foreach (['roles', 'permissions'] as $table) Schema::create($table, function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('guard_name'); $t->timestamps(); });
        Schema::create('model_has_roles', function (Blueprint $t) { $t->integer('role_id'); $t->integer('model_id'); $t->string('model_type'); });
        Schema::create('model_has_permissions', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('model_id'); $t->string('model_type'); });
        Schema::create('role_has_permissions', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('role_id'); });
        foreach (['2026_12_15_000001_create_hms_housekeeping_foundation', '2026_12_15_000002_create_hms_housekeeping_tasks'] as $migration) (require base_path('Modules/Hms/Database/Migrations/'.$migration.'.php'))->up();
        DB::table('hms_room_types')->insert([['id' => 1, 'business_id' => 1], ['id' => 2, 'business_id' => 2]]);
        DB::table('hms_rooms')->insert([['id' => 1, 'hms_room_type_id' => 1, 'room_number' => '101'], ['id' => 2, 'hms_room_type_id' => 1, 'room_number' => '102'], ['id' => 3, 'hms_room_type_id' => 2, 'room_number' => '201']]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hms.housekeeping_tasks_own', 'hms.housekeeping_tasks_update_own', 'access_all_locations'] as $permission) \Spatie\Permission\Models\Permission::create(['name' => $permission, 'guard_name' => 'web']);
        foreach ([10, 11] as $id) {
            $staff = new User();
            $staff->forceFill(['id' => $id, 'business_id' => 1, 'username' => 'cleaner'.$id, 'first_name' => 'Cleaner '.$id])->save();
            $staff->givePermissionTo(['hms.housekeeping_tasks_own', 'hms.housekeeping_tasks_update_own', 'access_all_locations']);
        }
        $this->service = new HousekeepingTaskService(new HousekeepingService());
        $this->manager = $this->actor(5);
    }

    private function actor($id, $own = false)
    {
        return new class($id, $own) {
            public $business_id = 1;
            public $id;
            public $own;
            public function __construct($id, $own) { $this->id = $id; $this->own = $own; }
            public function can($permission) { return !$this->own || in_array($permission, ['superadmin', 'hms.housekeeping_tasks_own', 'hms.housekeeping_tasks_update_own']); }
            public function permitted_locations($businessId) { return 'all'; }
        };
    }

    private function input(array $replace = [])
    {
        return array_replace(['rooms' => [1], 'creation_key' => (string)Str::uuid(), 'type' => 'checkout', 'priority' => 'normal', 'due_at' => now()->addHour()->format('Y-m-d\TH:i'), 'expected_minutes' => 30, 'instructions' => 'Clean bathroom and linen', 'assignee_id' => 10], $replace);
    }

    private function change($task, $action, $actor = null)
    {
        $this->service->transition($actor ?: $this->actor(10, true), 1, $task->id, ['action' => $action, 'version' => $task->fresh()->version, 'notes' => 'Work verified']);
    }

    private function rejected(callable $action, $status)
    {
        try { $action(); $this->fail('Expected rejection'); }
        catch (HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
    }

    public function test_multiple_rooms_and_exact_retry_create_separate_tasks_once()
    {
        $input = $this->input(['rooms' => [1, 2]]);
        $tasks = $this->service->create($this->manager, 1, $input);
        $this->service->create($this->manager, 1, $input);
        $this->assertCount(2, $tasks);
        $this->assertSame(2, HmsHousekeepingTask::count());
        $this->assertSame(2, DB::table('hms_housekeeping_task_histories')->count());
        $this->assertSame(2, HmsHousekeepingState::where('status', 'dirty')->count());
        $this->rejected(fn () => $this->service->create($this->manager, 1, array_replace($input, ['priority' => 'urgent'])), 409);
        $this->rejected(fn () => $this->service->create($this->manager, 1, $this->input()), 422);
    }

    public function test_worker_flow_stops_at_inspection_and_rejects_replay()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        $this->rejected(fn () => $this->change($task, 'complete'), 422);
        $this->change($task, 'accept');
        $this->change($task, 'start');
        $this->assertSame('cleaning', HmsHousekeepingState::first()->status);
        $version = $task->fresh()->version;
        $this->change($task, 'complete');
        $this->assertSame('awaiting_inspection', HmsHousekeepingState::first()->status);
        $this->assertNotNull($task->fresh()->completed_at);
        $this->assertSame(4, DB::table('hms_housekeeping_task_histories')->count());
        $this->rejected(fn () => $this->service->transition($this->actor(10, true), 1, $task->id, ['action' => 'complete', 'version' => $version, 'notes' => 'Retry']), 409);
        $this->rejected(fn () => (new HousekeepingService())->transition($this->manager, 1, 1, ['action' => 'dirty', 'version' => HmsHousekeepingState::first()->version, 'reason' => 'Bypass inspection']), 422);
    }

    public function test_own_scope_and_supervisor_permissions_are_enforced()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        $this->assertSame([$task->id], $this->service->visible($this->actor(10, true), 1)->pluck('id')->all());
        $this->assertSame([], $this->service->visible($this->actor(11, true), 1)->pluck('id')->all());
        try { $this->change($task, 'accept', $this->actor(11, true)); $this->fail('Ownership required'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertSame(1, $task->fresh()->version); }
        $this->rejected(fn () => $this->change($task, 'accept', $this->manager), 403);
        $this->rejected(fn () => $this->service->create($this->actor(10, true), 1, $this->input(['rooms' => [2]])), 403);
    }

    public function test_bulk_reassignment_is_atomic_and_preserves_original_work()
    {
        $tasks = $this->service->create($this->manager, 1, $this->input(['rooms' => [1, 2]]));
        $this->change($tasks[0], 'accept'); $this->change($tasks[0], 'start');
        $items = $tasks->map(fn ($task) => ['id' => $task->id, 'version' => $task->fresh()->version])->all();
        $bad = $items; $bad[1]['version'] = 999;
        $this->rejected(fn () => $this->service->assign($this->manager, 1, ['tasks' => $bad, 'assignee_id' => 11, 'notes' => 'Shift change']), 409);
        $this->assertSame(2, HmsHousekeepingTask::where('assignee_id', 10)->count());
        $this->service->assign($this->manager, 1, ['tasks' => $items, 'assignee_id' => 11, 'notes' => 'Shift change']);
        $this->assertSame(2, HmsHousekeepingTask::where('assignee_id', 11)->count());
        $this->assertNull($tasks[0]->fresh()->started_at);
        $event = DB::table('hms_housekeeping_task_histories')->where('task_id', $tasks[0]->id)->where('action', 'assigned')->first();
        $this->assertNotNull(json_decode($event->before, true)['started_at']);
        $this->assertSame(10, json_decode($event->before, true)['assignee_id']);
        $this->assertSame('dirty', HmsHousekeepingState::where('hms_room_id', 1)->first()->status);
        $this->assertSame([], $this->service->visible($this->actor(10, true), 1)->pluck('id')->all());
    }

    public function test_dnd_and_checkout_occupancy_block_start_without_losing_task()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        $this->change($task, 'accept');
        HmsHousekeepingState::query()->update(['dnd' => true]);
        $this->rejected(fn () => $this->change($task, 'start'), 422);
        HmsHousekeepingState::query()->update(['dnd' => false]);
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now()]);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $this->rejected(fn () => $this->change($task, 'start'), 422);
        $this->assertSame('accepted', $task->fresh()->status);
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
    }

    public function test_cancellation_editing_and_manual_release_guard()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        $this->service->edit($this->manager, 1, $task->id, ['version' => 1, 'priority' => 'urgent', 'due_at' => now()->addHours(2)->format('Y-m-d\TH:i'), 'instructions' => 'Changed instructions', 'notes' => 'Guest priority']);
        $this->assertSame('urgent', $task->fresh()->priority);
        $this->rejected(fn () => (new HousekeepingService())->transition($this->manager, 1, 1, ['action' => 'release', 'version' => HmsHousekeepingState::first()->version, 'reason' => 'Premature release']), 422);
        $this->change($task, 'cancel', $this->manager);
        $this->assertSame('cancelled', $task->fresh()->status);
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->assertSame(3, DB::table('hms_housekeeping_task_histories')->count());
    }

    public function test_failed_history_rolls_back_task_and_room_and_other_tenant_rooms_are_rejected()
    {
        try { $this->service->create($this->manager, 1, $this->input(['rooms' => [1,3]])); $this->fail('Foreign business rejected'); }
        catch (HttpException $e) { $this->assertSame(404, $e->getStatusCode()); }
        $this->assertSame(0, HmsHousekeepingTask::count());
        Schema::drop('hms_housekeeping_task_histories');
        try { $this->service->create($this->manager, 1, $this->input()); $this->fail('Audit required'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertSame(0, HmsHousekeepingTask::count()); $this->assertSame(0, HmsHousekeepingState::count()); }
    }

    public function test_staff_must_be_active_and_authorised_and_task_routes_compile()
    {
        User::where('id', 10)->update(['status' => 'inactive']);
        try { $this->service->create($this->manager, 1, $this->input()); $this->fail('Inactive staff rejected'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertSame(0, HmsHousekeepingTask::count()); }
        $this->assertStringContainsString('/hms/housekeeping/my-tasks', route('hms.housekeeping.tasks.mine'));
        foreach (['index', 'create', 'show', 'actions'] as $view) {
            $compiled = app('blade.compiler')->compileString(file_get_contents(app('view')->getFinder()->find('hms::housekeeping.tasks.'.$view)));
            $this->assertStringNotContainsString('@lang', $compiled);
            $this->assertStringNotContainsString('@selected', $compiled);
        }
    }

    public function test_staff_permission_revocation_and_mixed_room_batch_do_not_leave_partial_work()
    {
        User::findOrFail(10)->revokePermissionTo('hms.housekeeping_tasks_update_own');
        $this->rejected(fn () => $this->service->create($this->manager, 1, $this->input()), 422);
        $this->assertSame(0, HmsHousekeepingTask::count());
        $this->service->create($this->manager, 1, $this->input(['rooms' => [2], 'assignee_id' => 11]));
        $this->rejected(fn () => $this->service->create($this->manager, 1, $this->input(['rooms' => [1, 2], 'assignee_id' => 11])), 422);
        $this->assertSame(1, HmsHousekeepingTask::count());
        $this->assertFalse(HmsHousekeepingState::where('hms_room_id', 1)->exists());
    }

    public function test_actual_task_views_render_with_theme_and_staff_actions()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        $this->actingAs(User::findOrFail(10));
        Schema::create('system', function (Blueprint $t) { $t->string('key'); $t->text('value')->nullable(); });
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        app()->instance(\App\Utils\ModuleUtil::class, $module);
        app('view')->share('errors', new \Illuminate\Support\ViewErrorBag());
        // Render the real screens, navigation and widget, using only a minimal outer layout.
        $layout = tempnam(sys_get_temp_dir(), 'hk-layout-');
        file_put_contents($layout, "@yield('content')");
        app('view')->composer('layouts.app', fn ($view) => $view->setPath($layout));
        $request = \Illuminate\Http\Request::create('/hms/housekeeping/my-tasks');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('user.business_id', 1);
        $request->setUserResolver(fn () => $this->actor(10, true));
        app()->instance('request', $request);
        try {
            $controller = new \Modules\Hms\Http\Controllers\HousekeepingTaskController();
            $html = $controller->mine($request, $this->service)->getContent();
            $this->assertStringContainsString($task->reference, $html);
            $this->assertStringContainsString('Accept Task', $html);
            $this->assertStringContainsString('tw-from-indigo-600', $html);
            $this->assertStringContainsString('tw-rounded-xl', $html);
            $this->assertStringNotContainsString('Assign Selected Tasks', $html);
            $html = $controller->show($request, $this->service, $task->id)->getContent();
            $this->assertStringContainsString('Clean bathroom and linen', $html);
            $this->assertStringContainsString('Accept Task', $html);
            $this->assertStringContainsString('Created', $html);
            $admin = User::findOrFail(11);
            $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#1', 'guard_name' => 'web']));
            $this->actingAs($admin);
            $html = $controller->create($request, $this->service, new HousekeepingService())->getContent();
            $this->assertStringContainsString('Create Tasks', $html);
            $this->assertStringContainsString('rooms[]', $html);
            $html = $controller->index($request, $this->service)->getContent();
            $this->assertStringContainsString('Assign Selected Tasks', $html);
            $html = $controller->show($request, $this->service, $task->id)->getContent();
            $this->assertStringContainsString('Edit Task', $html);
            $this->assertStringContainsString('Assign / Reassign', $html);
        } finally { unlink($layout); }
    }

    private function inspectionFixtures()
    {
        (require base_path('Modules/Hms/Database/Migrations/2026_12_15_000003_create_hms_inspections.php'))->up();
        Schema::create('business', function (Blueprint $t) { $t->id(); });
        DB::table('business')->insert(['id' => 1]);
        Schema::table('transactions', function (Blueprint $t) { $t->timestamps(); $t->integer('hms_booking_id')->nullable(); $t->boolean('is_suspend')->default(false); $t->integer('return_parent_id')->nullable(); $t->integer('location_id')->nullable(); $t->integer('contact_id')->nullable(); $t->decimal('final_total')->default(0); });
        $service = app(\Modules\Hms\Services\HousekeepingInspectionService::class);
        $service->savePolicy($this->manager, 1, ['version' => 0, 'allow_self_inspection' => false, 'require_ready_checkin' => true, 'checkout_due_minutes' => 30]);
        $service->saveChecklist($this->manager, 1, ['name' => 'Standard inspection', 'items' => "Bed and linen\nBathroom", 'active' => true]);
        return $service;
    }

    private function completedTask()
    {
        $task = $this->service->create($this->manager, 1, $this->input())->first();
        foreach (['accept', 'start', 'complete'] as $action) $this->change($task, $action);
        return $task->fresh();
    }

    private function inspectionInput($task, array $replace = [])
    {
        $task = $task->fresh();
        $snapshot = json_decode($task->inspection_snapshot, true);
        return array_replace(['version' => $task->version, 'room_version' => HmsHousekeepingState::where('hms_room_id', $task->hms_room_id)->value('version'), 'decision' => 'approved', 'results' => ['pass', 'pass'], 'comments' => 'Both items checked', 'checklist_id' => $snapshot['id']], $replace);
    }

    public function test_inspection_reject_corrective_cleaning_and_approval_preserve_snapshots()
    {
        $inspections = $this->inspectionFixtures();
        $task = $this->completedTask();
        $this->rejected(fn () => $inspections->inspect($this->actor(10), 1, $task->id, $this->inspectionInput($task)), 403);
        $inspections->inspect($this->manager, 1, $task->id, $this->inspectionInput($task, ['decision' => 'rejected', 'results' => ['pass', 'fail'], 'comments' => 'Bathroom needs cleaning']));
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->assertSame('assigned', $task->fresh()->status);
        foreach (['accept', 'start', 'complete'] as $action) $this->change($task, $action);
        $stale = $this->inspectionInput($task);
        $inspections->inspect($this->manager, 1, $task->id, $stale);
        $this->assertSame('ready', HmsHousekeepingState::first()->status);
        $this->rejected(fn () => $inspections->inspect($this->manager, 1, $task->id, $stale), 409);
        $this->assertSame(2, DB::table('hms_housekeeping_inspections')->count());
        $inspections->saveChecklist($this->manager, 1, ['previous_id' => 1, 'name' => 'Revised checklist', 'items' => "Bed\nBathroom\nDoor lock", 'active' => true]);
        $saved = DB::table('hms_housekeeping_inspections')->orderBy('id')->first();
        $this->assertSame(['Bed and linen', 'Bathroom'], json_decode($saved->checklist, true)['items']);
        $this->assertFalse((bool)json_decode($saved->policy_snapshot, true)['allow_self_inspection']);
        $this->assertSame(2, DB::table('hms_housekeeping_checklists')->count());
    }

    public function test_checkin_requires_ready_and_checks_every_room_without_blocking_future_reservations()
    {
        $this->inspectionFixtures();
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed']);
        DB::table('hms_booking_lines')->insert([['transaction_id' => 1, 'hms_room_id' => 1], ['transaction_id' => 1, 'hms_room_id' => 2]]);
        $stay = app(\Modules\Hms\Services\HousekeepingStayService::class);
        $booking = \App\Transaction::findOrFail(1);
        try { DB::transaction(fn () => $stay->guardCheckin($this->manager, $booking)); $this->fail('Unverified room rejected'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertStringContainsString('101', $e->validator->errors()->first()); }
        foreach ([1,2] as $room) (new HousekeepingService())->transition($this->manager, 1, $room, ['action' => 'release', 'version' => 0, 'reason' => 'Initial verified release']);
        DB::transaction(fn () => $stay->guardCheckin($this->manager, $booking));
        $this->assertNull($booking->fresh()->check_in);
        HmsHousekeepingState::where('hms_room_id', 2)->update(['dnd' => true]);
        try { DB::transaction(fn () => $stay->guardCheckin($this->manager, $booking)); $this->fail('DND rejected'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertStringContainsString('102', $e->validator->errors()->first()); }
        $this->assertSame(0, HmsHousekeepingTask::count());
    }

    public function test_checkout_release_retries_and_failed_outer_transaction_are_atomic()
    {
        $this->inspectionFixtures();
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now(), 'check_out' => now()]);
        DB::table('hms_booking_lines')->insert([['transaction_id' => 1, 'hms_room_id' => 1], ['transaction_id' => 1, 'hms_room_id' => 2]]);
        $stay = app(\Modules\Hms\Services\HousekeepingStayService::class);
        $booking = \App\Transaction::findOrFail(1);
        try { DB::transaction(function () use ($stay, $booking) { $stay->checkout($this->manager, $booking); throw new \RuntimeException('Simulate settlement failure'); }); }
        catch (\RuntimeException $e) { $this->assertSame(0, HmsHousekeepingTask::count()); }
        DB::transaction(fn () => $stay->checkout($this->manager, $booking));
        DB::transaction(fn () => $stay->checkout($this->manager, $booking));
        $this->assertSame(2, HmsHousekeepingTask::count());
        $this->assertSame(2, DB::table('hms_housekeeping_release_receipts')->count());
        $this->assertSame(2, HmsHousekeepingState::where('status', 'dirty')->count());
    }

    private function folioFixtures()
    {
        $this->inspectionFixtures();
        Schema::create('transaction_sell_lines', function (Blueprint $t) { $t->id(); $t->integer('transaction_id'); $t->integer('product_id')->nullable(); });
        Schema::create('business_locations', function (Blueprint $t) { $t->id(); $t->softDeletes(); });
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->softDeletes(); });
        Schema::create('transaction_payments', function (Blueprint $t) { $t->id(); $t->integer('transaction_id'); $t->decimal('amount'); $t->boolean('is_return')->default(false); });
        Schema::create('hms_folio_receipts', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->integer('booking_id'); $t->string('operation_id'); $t->string('fingerprint'); $t->text('result'); $t->timestamps(); });
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now(), 'final_total' => 20]);
        DB::table('transaction_payments')->insert(['transaction_id' => 1, 'amount' => 20]);
        DB::table('hms_booking_lines')->insert([['transaction_id' => 1, 'hms_room_id' => 1], ['transaction_id' => 1, 'hms_room_id' => 2]]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        return new \App\Services\GuestFolio(\Mockery::mock(\App\Utils\TransactionUtil::class), $module);
    }

    public function test_real_folio_settlement_checkout_and_receipt_replay_create_cleaning_once()
    {
        $folio = $this->folioFixtures();
        $input = ['operation_id' => (string)Str::uuid(), 'amount' => 0, 'version' => $folio->summary(\App\Transaction::findOrFail(1))['version']];
        $at = now()->format('Y-m-d H:i:s');
        $first = $folio->settle($this->manager, 1, $input, $at);
        $this->assertSame($first, $folio->settle($this->manager, 1, $input, $at));
        $this->assertSame(2, HmsHousekeepingTask::count());
        $this->assertSame(1, DB::table('hms_folio_receipts')->count());
        $this->assertSame(1, DB::table('transaction_payments')->count());
        $this->assertNotNull(\App\Transaction::findOrFail(1)->check_out);
    }

    public function test_real_folio_checkout_rolls_back_when_housekeeping_audit_fails()
    {
        $folio = $this->folioFixtures();
        $input = ['operation_id' => (string)Str::uuid(), 'amount' => 0, 'version' => $folio->summary(\App\Transaction::findOrFail(1))['version']];
        Schema::drop('hms_housekeeping_task_histories');
        try { $folio->settle($this->manager, 1, $input, now()->format('Y-m-d H:i:s')); $this->fail('Audit failure must rollback checkout'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertNull(\App\Transaction::findOrFail(1)->check_out);
            $this->assertSame(0, HmsHousekeepingTask::count());
            $this->assertSame(0, HmsHousekeepingState::count());
            $this->assertSame(0, DB::table('hms_folio_receipts')->count());
        }
    }

    private function bookingController()
    {
        $admin = User::findOrFail(11);
        $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#1', 'guard_name' => 'web']));
        $this->actingAs($admin);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        $common = \Mockery::mock(\App\Utils\Util::class);
        $common->shouldReceive('uf_date')->andReturn(now()->format('Y-m-d H:i:s'));
        $common->shouldReceive('uf_time')->andReturn('10:00:00');
        $common->shouldReceive('setAndGetReferenceCount')->andReturn(1);
        $common->shouldReceive('generateReferenceNumber')->andReturn('HOUSEKEEPING-TEST');
        return new \Modules\Hms\Http\Controllers\HmsBookingController($common, \Mockery::mock(\App\Utils\NotificationUtil::class), \Mockery::mock(\App\Utils\ContactUtil::class), \Mockery::mock(\App\Utils\TransactionUtil::class), $module, \Mockery::mock(\App\Utils\ProductUtil::class), \Mockery::mock(\App\Utils\BusinessUtil::class));
    }

    private function bookingRequest(array $input)
    {
        $request = \Illuminate\Http\Request::create('/hms/get-check-in-out/1', 'PUT', $input);
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('user.business_id', 1);
        app()->instance('request', $request);
        return $request;
    }

    public function test_legacy_controller_checkin_guard_checkout_and_stale_checkin_intent()
    {
        $this->inspectionFixtures();
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed']);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $controller = $this->bookingController();
        $request = $this->bookingRequest(['stay_action' => 'checkin', 'in_out_date_time' => '15-12-2026 10:00']);
        $controller->post_check_in_out($request, 1);
        $this->assertNull(\App\Transaction::findOrFail(1)->check_in);
        $this->assertStringContainsString('not ready', $request->session()->get('status.msg'));
        (new HousekeepingService())->transition($this->manager, 1, 1, ['action' => 'release', 'version' => 0, 'reason' => 'Initial verified release']);
        $controller->post_check_in_out($request, 1);
        $this->assertNotNull(\App\Transaction::findOrFail(1)->check_in);
        $this->rejected(fn () => $controller->post_check_in_out($request, 1), 409);
        $this->assertNull(\App\Transaction::findOrFail(1)->check_out);
        $request = $this->bookingRequest(['stay_action' => 'checkout', 'in_out_date_time' => '15-12-2026 11:00']);
        $controller->post_check_in_out($request, 1);
        $controller->post_check_in_out($request, 1);
        $this->assertNotNull(\App\Transaction::findOrFail(1)->check_out);
        $this->assertSame(1, HmsHousekeepingTask::count());
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
    }

    public function test_active_room_change_controller_rejects_unverified_target_and_other_stay_line()
    {
        $this->inspectionFixtures();
        Schema::table('hms_booking_lines', function (Blueprint $t) { $t->integer('hms_room_type_id')->default(1); });
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now()]);
        DB::table('hms_booking_lines')->insert(['id' => 1, 'transaction_id' => 1, 'hms_room_id' => 1]);
        $controller = $this->bookingController();
        $request = $this->bookingRequest(['line_id' => 1, 'new_room_id' => 2, 'new_room_type_id' => 1]);
        $result = $controller->post_change_room($request, 1)->getData(true);
        $this->assertSame(0, $result['success']);
        $this->assertStringContainsString('102', $result['msg']);
        $this->assertSame(1, DB::table('hms_booking_lines')->where('id', 1)->value('hms_room_id'));
        $this->assertSame(0, HmsHousekeepingTask::count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_inspection_and_settings_views_render_existing_theme_with_checklist()
    {
        $inspections = $this->inspectionFixtures();
        $task = $this->completedTask();
        $this->bookingController();
        Schema::create('system', function (Blueprint $t) { $t->string('key'); $t->text('value')->nullable(); });
        app('view')->share('errors', new \Illuminate\Support\ViewErrorBag());
        $layout = tempnam(sys_get_temp_dir(), 'hk-inspections-');
        file_put_contents($layout, "@yield('content')");
        app('view')->composer('layouts.app', fn ($view) => $view->setPath($layout));
        $request = $this->bookingRequest([]);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        app()->instance(\App\Utils\ModuleUtil::class, $module);
        $controller = new \Modules\Hms\Http\Controllers\HousekeepingInspectionController();
        try {
            $html = $controller->index($request, new HousekeepingService())->getContent();
            $this->assertStringContainsString($task->reference, $html);
            $html = $controller->show($request, new HousekeepingService(), $inspections, $task->id)->getContent();
            $this->assertStringContainsString('Approve & Release Room', $html);
            $this->assertStringContainsString('Bathroom', $html);
            $this->assertStringContainsString('tw-from-indigo-600', $html);
            $this->assertStringContainsString('results[0]', $html);
            $html = $controller->settings($request, new HousekeepingService())->getContent();
            $this->assertStringContainsString('Standard inspection', $html);
            $this->assertStringContainsString('Save New Revision', $html);
        } finally { unlink($layout); }
    }

    public function test_create_with_checkin_rolls_back_unverified_booking_before_payments()
    {
        $this->inspectionFixtures();
        Schema::table('business', function (Blueprint $t) { $t->text('hms_settings')->nullable(); });
        Schema::table('transactions', function (Blueprint $t) {
            foreach (['ref_no', 'discount_type', 'hms_booking_arrival_date_time', 'hms_booking_departure_date_time'] as $column) $t->string($column)->nullable();
            foreach (['total_before_tax', 'tax_amount', 'discount_amount'] as $column) $t->decimal($column)->default(0);
            $t->integer('created_by')->nullable(); $t->integer('hms_coupon_id')->nullable();
        });
        Schema::table('hms_booking_lines', function (Blueprint $t) { $t->integer('hms_room_type_id'); $t->integer('adults'); $t->integer('childrens'); $t->decimal('price'); $t->decimal('total_price'); $t->timestamps(); });
        DB::table('business')->where('id', 1)->update(['hms_settings' => '{}']);
        $controller = $this->bookingController();
        $request = $this->bookingRequest(['submit_action' => 'check_in', 'arrival_date' => '15-12-2026', 'arrival_time' => '10:00', 'departure_date' => '16-12-2026', 'departure_time' => '10:00', 'contact_id' => 1, 'rooms' => [['room_id' => 1, 'type_id' => 1, 'no_of_adult' => 1, 'no_of_child' => 0, 'price' => 100, 'total_price' => 100]]]);
        $controller->store($request);
        $this->assertSame(0, DB::table('transactions')->count());
        $this->assertSame(0, DB::table('hms_booking_lines')->count());
        $this->assertStringContainsString('not ready', $request->session()->get('status.msg'));
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_inspection_validates_failed_items_blocks_dnd_and_rolls_back_failed_audit()
    {
        $inspections = $this->inspectionFixtures();
        $task = $this->completedTask();
        $this->rejected(fn () => $inspections->inspect($this->manager, 1, $task->id, $this->inspectionInput($task, ['results' => ['pass', 'fail']])), 422);
        HmsHousekeepingState::query()->update(['dnd' => true]);
        $this->rejected(fn () => $inspections->inspect($this->manager, 1, $task->id, $this->inspectionInput($task)), 422);
        HmsHousekeepingState::query()->update(['dnd' => false]);
        Schema::drop('hms_housekeeping_task_histories');
        try { $inspections->inspect($this->manager, 1, $task->id, $this->inspectionInput($task)); $this->fail('Audit must be atomic'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(0, DB::table('hms_housekeeping_inspections')->count());
            $this->assertNull($task->fresh()->inspection_decision);
            $this->assertSame('awaiting_inspection', HmsHousekeepingState::first()->status);
        }
    }

    public function test_partial_room_release_preserves_still_occupied_room_and_supersedes_old_inspection()
    {
        $this->inspectionFixtures();
        $old = $this->completedTask();
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now()]);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $booking = \App\Transaction::findOrFail(1);
        $stay = app(\Modules\Hms\Services\HousekeepingStayService::class);
        DB::transaction(fn () => $stay->release($this->manager, $booking, [1], 'room-change:1'));
        $this->assertSame(0, DB::table('hms_housekeeping_release_receipts')->count());
        $this->assertSame('awaiting_inspection', HmsHousekeepingState::first()->status);
        DB::table('hms_booking_lines')->where('transaction_id', 1)->delete();
        DB::transaction(fn () => $stay->release($this->manager, $booking, [1], 'room-change:1'));
        $this->assertSame('superseded', $old->fresh()->inspection_decision);
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->assertSame(2, HmsHousekeepingTask::count());
        DB::transaction(fn () => $stay->release($this->manager, $booking, [1], 'room-change:1'));
        $this->assertSame(2, HmsHousekeepingTask::count());
    }

    public function test_unpaid_folio_checkout_rejection_creates_no_cleaning()
    {
        $folio = $this->folioFixtures();
        DB::table('transaction_payments')->delete();
        $input = ['operation_id' => (string)Str::uuid(), 'amount' => 0, 'version' => $folio->summary(\App\Transaction::findOrFail(1))['version']];
        try { $folio->settle($this->manager, 1, $input, now()->format('Y-m-d H:i:s')); $this->fail('Outstanding bill must reject checkout'); }
        catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertNull(\App\Transaction::findOrFail(1)->check_out);
            $this->assertSame(0, HmsHousekeepingTask::count());
            $this->assertSame(0, DB::table('hms_housekeeping_release_receipts')->count());
        }
    }
}
