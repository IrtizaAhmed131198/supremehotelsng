<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Entities\HmsServiceTicket;
use Modules\Hms\Services\HmsServiceTicketService;
use Modules\Hms\Services\HousekeepingService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HmsServiceTicketsTest extends TestCase
{
    private $service;
    private $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'hms_tickets_test', 'database.connections.hms_tickets_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('hms_tickets_test');
        Storage::fake('local');
        Schema::create('business', fn (Blueprint $t) => $t->id());
        DB::table('business')->insert([['id' => 1], ['id' => 2]]);
        Schema::create('hms_room_types', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->integer('hms_floor_id')->nullable(); $t->string('type')->default('Standard'); $t->softDeletes(); });
        Schema::create('hms_rooms', function (Blueprint $t) { $t->id(); $t->integer('hms_room_type_id'); $t->string('room_number'); $t->softDeletes(); });
        Schema::create('hms_floors', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('name'); });
        Schema::create('transactions', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('type'); $t->string('status'); $t->string('ref_no')->nullable(); $t->dateTime('check_in')->nullable(); $t->dateTime('check_out')->nullable(); $t->dateTime('hms_booking_arrival_date_time')->nullable(); $t->dateTime('hms_booking_departure_date_time')->nullable(); });
        Schema::create('hms_booking_lines', function (Blueprint $t) { $t->id(); $t->integer('transaction_id'); $t->integer('hms_room_id'); });
        Schema::create('hms_room_unavailables', function (Blueprint $t) { $t->id(); $t->integer('hms_rooms_id'); $t->date('date_from'); $t->date('date_to'); $t->string('unavailable_type')->default('unavailable'); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('user_type')->default('user'); $t->string('status')->default('active'); $t->boolean('allow_login')->default(true); $t->string('username'); $t->string('first_name'); $t->string('last_name')->nullable(); $t->softDeletes(); $t->timestamps(); });
        foreach (['roles', 'permissions'] as $table) Schema::create($table, function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('guard_name'); $t->timestamps(); });
        Schema::create('model_has_roles', function (Blueprint $t) { $t->integer('role_id'); $t->integer('model_id'); $t->string('model_type'); });
        Schema::create('model_has_permissions', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('model_id'); $t->string('model_type'); });
        Schema::create('role_has_permissions', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('role_id'); });
        foreach (['2026_12_15_000001_create_hms_housekeeping_foundation', '2026_12_15_000002_create_hms_housekeeping_tasks', '2026_12_17_000001_create_hms_service_tickets'] as $migration) (require base_path('Modules/Hms/Database/Migrations/'.$migration.'.php'))->up();
        DB::table('hms_room_types')->insert([['id' => 1, 'business_id' => 1], ['id' => 2, 'business_id' => 2]]);
        DB::table('hms_rooms')->insert([['id' => 1, 'hms_room_type_id' => 1, 'room_number' => '101'], ['id' => 2, 'hms_room_type_id' => 2, 'room_number' => '201']]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = ['hms.requests_view', 'hms.requests_update', 'hms.maintenance_view', 'hms.maintenance_update', 'access_all_locations'];
        foreach ($permissions as $permission) \Spatie\Permission\Models\Permission::create(['name' => $permission, 'guard_name' => 'web']);
        foreach ([10,11] as $id) {
            $user = new User(); $user->forceFill(['id' => $id, 'business_id' => 1, 'username' => 'worker'.$id, 'first_name' => 'Worker '.$id])->save();
            $user->givePermissionTo($permissions);
        }
        $this->manager = $this->actor(5);
        $this->service = app(HmsServiceTicketService::class);
    }

    private function actor($id, array $grants = null, $business = 1, $locations = 'all')
    {
        return new class($id, $grants, $business, $locations) {
            public function __construct(public $id, public $grants, public $business_id, public $locations) {}
            public function can($permission) { return $permission === 'superadmin' || $this->grants === null || in_array($permission, $this->grants); }
            public function permitted_locations($business) { return $this->locations; }
        };
    }

    private function input(array $replace = [])
    {
        return array_replace(['creation_key' => (string)Str::uuid(), 'hms_room_id' => 1, 'category' => 'Extra towels', 'description' => 'Please deliver two towels', 'priority' => 'normal', 'source_department' => 'Front Office', 'due_at' => now()->addHour()->format('Y-m-d\TH:i')], $replace);
    }

    private function update($ticket, $action, $actor = null, array $replace = [])
    {
        $this->service->update($actor ?: $this->manager, 1, $ticket->kind, $ticket->id, array_replace(['version' => $ticket->fresh()->version, 'action' => $action, 'notes' => 'Verified operation'], $replace));
    }

    private function rejected(callable $callback, $status)
    {
        try { $callback(); $this->fail('Expected rejection'); } catch (HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
    }

    public function test_request_retry_assignment_own_scope_and_completion_are_audited()
    {
        $reporter = $this->actor(6, ['hms.requests_create', 'hms.requests_view']);
        $input = $this->input();
        $ticket = $this->service->create($reporter, 1, 'request', $input);
        $this->assertSame($ticket->id, $this->service->create($reporter, 1, 'request', $input)->id);
        $this->assertSame(1, HmsServiceTicket::count());
        $this->rejected(fn () => $this->service->create($reporter, 1, 'request', array_replace($input, ['description' => 'Changed'])), 409);
        $this->update($ticket, 'assign', null, ['assignee_id' => 10]);
        $worker = $this->actor(10, ['hms.requests_view', 'hms.requests_update']);
        $this->assertSame([$ticket->id], $this->service->visible($worker, 1, 'request')->pluck('id')->all());
        $this->assertSame([], $this->service->visible($this->actor(11, ['hms.requests_view']), 1, 'request')->pluck('id')->all());
        $this->update($ticket, 'start', $worker); $version = $ticket->fresh()->version;
        $this->update($ticket, 'complete', $worker);
        $this->assertSame('completed', $ticket->fresh()->status);
        $this->assertSame([$ticket->id], $this->service->visible($reporter, 1, 'request')->pluck('id')->all());
        $this->rejected(fn () => $this->update($ticket, 'complete', $worker, ['version' => $version]), 409);
        $this->assertSame(4, DB::table('hms_service_ticket_histories')->count());
        $this->assertSame(0, HmsHousekeepingState::count());
        $this->assertSame(0, \Modules\Hms\Entities\HmsHousekeepingTask::count());
    }

    public function test_business_location_and_assignee_permissions_are_enforced()
    {
        $this->rejected(fn () => $this->service->create($this->actor(6, []), 1, 'request', $this->input()), 403);
        $this->rejected(fn () => $this->service->create($this->actor(5, null, 1, [1]), 1, 'request', $this->input()), 403);
        try { $this->service->create($this->manager, 1, 'request', $this->input(['hms_room_id' => 2])); $this->fail('Foreign room rejected'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertSame(0, HmsServiceTicket::count()); }
        User::findOrFail(10)->revokePermissionTo('hms.requests_update');
        $this->rejected(fn () => $this->service->create($this->manager, 1, 'request', $this->input(['assignee_id' => 10])), 422);
    }

    public function test_stay_link_must_match_active_room_and_unauthorised_reassignment_is_denied()
    {
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed']);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $this->rejected(fn () => $this->service->create($this->manager, 1, 'request', $this->input(['booking_id' => 1])), 422);
        DB::table('transactions')->update(['check_in' => now()]);
        $ticket = $this->service->create($this->manager, 1, 'request', $this->input(['booking_id' => 1, 'assignee_id' => 10]));
        $this->assertSame(1, (int)$ticket->booking_id);
        $this->rejected(fn () => $this->update($ticket, 'assign', $this->actor(10, ['hms.requests_view','hms.requests_update']), ['assignee_id' => 11]), 403);
        $this->update($ticket, 'start', $this->actor(10, ['hms.requests_view','hms.requests_update']));
        $this->update($ticket, 'assign', null, ['assignee_id' => 11]);
        $this->assertSame('assigned', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->started_at);
        $before = json_decode(DB::table('hms_service_ticket_histories')->orderByDesc('id')->value('before'), true);
        $this->assertNotNull($before['started_at']);
    }

    public function test_fault_resolution_unblock_and_close_keep_readiness_separate_and_other_blocks_intact()
    {
        HmsHousekeepingState::create(['business_id' => 1, 'hms_room_id' => 1, 'status' => 'ready', 'dnd' => false, 'version' => 0]);
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input(['assignee_id' => 10, 'availability_impact' => 'block_requested']));
        $this->update($ticket, 'block', null, ['date_from' => now()->subDays(2)->toDateString(), 'date_to' => now()->subDay()->toDateString()]);
        $this->assertTrue((new HousekeepingService())->blocked(1));
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        DB::table('hms_room_unavailables')->insert(['hms_rooms_id' => 1, 'date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]);
        $worker = $this->actor(10, ['hms.maintenance_view','hms.maintenance_update']);
        $this->update($ticket, 'start', $worker); $this->update($ticket, 'resolve', $worker);
        $this->assertTrue((new HousekeepingService())->blocked(1));
        $this->rejected(fn () => $this->update($ticket, 'close'), 422);
        $this->update($ticket, 'unblock');
        $this->assertSame(1, DB::table('hms_room_unavailables')->count());
        $this->assertTrue((new HousekeepingService())->blocked(1));
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->update($ticket, 'close');
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_block_conflicting_occupied_or_pending_booking_is_rejected_without_modifying_stay()
    {
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input());
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'pending', 'hms_booking_arrival_date_time' => now(), 'hms_booking_departure_date_time' => now()->addDay()]);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $this->rejected(fn () => $this->update($ticket, 'block', null, ['date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]), 422);
        $this->assertSame('pending', DB::table('transactions')->value('status'));
        $this->assertSame(0, DB::table('hms_room_unavailables')->count());
        DB::table('transactions')->update(['status' => 'confirmed', 'check_in' => now()]);
        $this->rejected(fn () => $this->update($ticket, 'block', null, ['date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]), 422);
    }

    public function test_photos_are_private_and_rollback_cleans_files_and_ticket()
    {
        $photo = UploadedFile::fake()->image('fault.png', 16, 16);
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input(['photos' => [$photo]]));
        $saved = DB::table('hms_service_ticket_photos')->first();
        Storage::disk('local')->assertExists($saved->path);
        $this->assertStringStartsWith('hms-ticket-photos/1/'.$ticket->id.'/', $saved->path);
        Schema::drop('hms_service_ticket_histories');
        try { $this->service->create($this->manager, 1, 'maintenance', $this->input(['photos' => [UploadedFile::fake()->image('other.jpg')]])); $this->fail('Audit required'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(1, HmsServiceTicket::count());
            $this->assertSame(1, count(Storage::disk('local')->allFiles()));
        }
    }

    public function test_failed_block_audit_rolls_back_native_availability_and_room_state()
    {
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input());
        Schema::drop('hms_service_ticket_histories');
        try { $this->update($ticket, 'block', null, ['date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]); $this->fail('Audit required'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(0, DB::table('hms_room_unavailables')->count());
            $this->assertSame(0, HmsHousekeepingState::count());
            $this->assertNull($ticket->fresh()->unavailable_id);
        }
    }

    public function test_actual_views_render_themed_forms_queues_history_and_private_photos_are_authorised()
    {
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input(['photos' => [UploadedFile::fake()->image('fault.png')]]));
        $admin = User::findOrFail(11);
        $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#1', 'guard_name' => 'web']));
        $this->actingAs($admin);
        Schema::create('system', function (Blueprint $t) { $t->string('key'); $t->text('value')->nullable(); });
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        app()->instance(\App\Utils\ModuleUtil::class, $module);
        app('view')->share('errors', new \Illuminate\Support\ViewErrorBag());
        $layout = tempnam(sys_get_temp_dir(), 'hms-service-layout-');
        file_put_contents($layout, "@yield('content')@yield('javascript')");
        app('view')->composer('layouts.app', fn ($view) => $view->setPath($layout));
        $request = \Illuminate\Http\Request::create('/hms/housekeeping/maintenance');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('user.business_id', 1);
        app()->instance('request', $request);
        $controller = new \Modules\Hms\Http\Controllers\HmsServiceTicketController();
        try {
            $response = $controller->index($request, $this->service, 'maintenance');
            $this->assertStringContainsString($ticket->reference, $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $html = $controller->create($request, $this->service, new HousekeepingService(), 'maintenance')->getContent();
            $this->assertStringContainsString('photos[]', $html);
            $this->assertStringContainsString('tw-from-indigo-600', $html);
            $html = $controller->create($request, $this->service, new HousekeepingService(), 'requests')->getContent();
            $this->assertStringContainsString('Request Housekeeping', $html);
            $this->assertStringNotContainsString('photos[]', $html);
            $html = $controller->show($request, $this->service, 'maintenance', $ticket->id)->getContent();
            $this->assertStringContainsString('Block Room', $html);
            $this->assertStringContainsString('View fault photo', $html);
            $photoId = DB::table('hms_service_ticket_photos')->value('id');
            $response = $controller->photo($request, $this->service, 'maintenance', $ticket->id, $photoId);
            $this->assertSame('image/png', $response->headers->get('Content-Type'));
            $this->actingAs(User::findOrFail(10));
            try { $controller->photo($request, $this->service, 'maintenance', $ticket->id, $photoId); $this->fail('Unassigned staff cannot open photos'); }
            catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertTrue(true); }
        } finally { unlink($layout); }
    }

    public function test_native_unavailable_controller_cannot_delete_ticket_block_or_another_business_block()
    {
        $ticket = $this->service->create($this->manager, 1, 'maintenance', $this->input());
        $this->update($ticket, 'block', null, ['date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]);
        $admin = User::findOrFail(11);
        $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'Admin#1', 'guard_name' => 'web']));
        $this->actingAs($admin);
        $module = \Mockery::mock(\App\Utils\ModuleUtil::class);
        $module->shouldReceive('hasThePermissionInSubscription')->andReturn(true);
        $controller = new \Modules\Hms\Http\Controllers\UnavailableController(\Mockery::mock(\App\Utils\Util::class), $module);
        $request = \Illuminate\Http\Request::create('/hms/unavailable/1/destroy');
        $request->setLaravelSession(app('session.store')); $request->session()->put('user.business_id', 1); app()->instance('request', $request);
        $this->rejected(fn () => $controller->destroy($ticket->fresh()->unavailable_id), 422);
        $foreignId = DB::table('hms_room_unavailables')->insertGetId(['hms_rooms_id' => 2, 'date_from' => now()->toDateString(), 'date_to' => now()->addDay()->toDateString()]);
        try { $controller->destroy($foreignId); $this->fail('Foreign block rejected'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertSame(2, DB::table('hms_room_unavailables')->count()); }
    }
}
