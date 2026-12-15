<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Hms\Entities\HmsHousekeepingState;
use Modules\Hms\Services\HousekeepingService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HousekeepingFoundationTest extends TestCase
{
    private $service;
    private $actor;
    private $viewFixture;

    protected function tearDown(): void
    {
        if ($this->viewFixture) unlink($this->viewFixture);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Dedicated connection; never migrate or truncate the configured hotel database.
        config(['database.connections.housekeeping_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'housekeeping_test']);
        DB::purge('housekeeping_test');
        Schema::create('hms_room_types', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->integer('hms_floor_id')->nullable(); $t->string('type')->default('Standard'); $t->softDeletes(); });
        Schema::create('hms_buildings', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('name'); });
        Schema::create('hms_floors', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->integer('hms_building_id'); $t->string('name'); });
        Schema::create('hms_rooms', function (Blueprint $t) { $t->id(); $t->integer('hms_room_type_id'); $t->string('room_number'); $t->softDeletes(); });
        Schema::create('transactions', function (Blueprint $t) { $t->id(); $t->integer('business_id'); $t->string('type'); $t->string('status'); $t->timestamp('check_in')->nullable(); $t->timestamp('check_out')->nullable(); $t->timestamp('hms_booking_arrival_date_time')->nullable(); $t->timestamp('hms_booking_departure_date_time')->nullable(); });
        Schema::create('hms_booking_lines', function (Blueprint $t) { $t->id(); $t->integer('transaction_id'); $t->integer('hms_room_id'); });
        Schema::create('hms_room_unavailables', function (Blueprint $t) { $t->id(); $t->integer('hms_rooms_id'); $t->timestamp('date_from'); $t->timestamp('date_to'); });
        (require base_path('Modules/Hms/Database/Migrations/2026_12_15_000001_create_hms_housekeeping_foundation.php'))->up();
        DB::table('hms_room_types')->insert([['id' => 1, 'business_id' => 1], ['id' => 2, 'business_id' => 2]]);
        DB::table('hms_rooms')->insert([['id' => 1, 'hms_room_type_id' => 1, 'room_number' => '101'], ['id' => 2, 'hms_room_type_id' => 2, 'room_number' => '201']]);
        $this->service = new HousekeepingService();
        $this->actor = new class {
            public $business_id = 1;
            public $id = 5;
            public $denied = [];
            public $locations = 'all';
            public function can($permission) { return !in_array($permission, $this->denied); }
            public function permitted_locations($businessId) { return $this->locations; }
        };
    }

    private function change($action, $version = 0, $room = 1)
    {
        $this->service->transition($this->actor, 1, $room, ['action' => $action, 'version' => $version, 'reason' => 'Verified by supervisor']);
    }

    private function rejected(callable $action, int $status)
    {
        try { $action(); $this->fail('Expected rejection'); }
        catch (HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
    }

    public function test_initial_state_is_unverified_and_release_has_audit_and_stale_guard()
    {
        $this->assertSame(0, HmsHousekeepingState::count());
        $this->change('release');
        $this->assertSame('ready', HmsHousekeepingState::first()->status);
        $this->assertSame('unverified', DB::table('hms_housekeeping_histories')->value('from_status'));
        $this->rejected(fn () => $this->change('dirty'), 409);
        $this->assertSame(1, DB::table('hms_housekeeping_histories')->count());
        $this->change('dirty', 1);
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->assertSame(2, DB::table('hms_housekeeping_histories')->count());
    }

    public function test_permissions_and_unmapped_restricted_locations_are_denied()
    {
        $this->actor->denied = ['hms.housekeeping_release'];
        $this->rejected(fn () => $this->change('release'), 403);
        $this->actor->denied = ['hms.housekeeping_view'];
        $this->rejected(fn () => $this->change('dirty'), 403);
        $this->actor->denied = [];
        $this->actor->locations = [1];
        $this->rejected(fn () => $this->change('dirty'), 403);
        $this->assertSame(0, HmsHousekeepingState::count());
    }

    public function test_other_business_room_is_inaccessible()
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->change('dirty', 0, 2);
    }

    public function test_dnd_is_independent_and_prevents_release()
    {
        $this->change('dirty');
        $this->change('dnd_on', 1);
        $this->assertSame('dirty', HmsHousekeepingState::first()->status);
        $this->rejected(fn () => $this->change('release', 2), 422);
        $this->change('dnd_off', 2);
        $this->change('release', 3);
        $this->assertSame('ready', HmsHousekeepingState::first()->status);
    }

    public function test_occupied_or_blocked_rooms_cannot_be_released()
    {
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now()]);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $this->rejected(fn () => $this->change('release'), 422);
        $this->assertSame(0, HmsHousekeepingState::count());
        DB::table('transactions')->update(['check_out' => now()]);
        DB::table('hms_room_unavailables')->insert(['hms_rooms_id' => 1, 'date_from' => now()->toDateString(), 'date_to' => now()->toDateString()]);
        $this->rejected(fn () => $this->change('release'), 422);
        $this->assertSame(0, DB::table('hms_housekeeping_histories')->count());
    }

    public function test_failed_audit_rolls_back_state_write()
    {
        Schema::drop('hms_housekeeping_histories');
        try { $this->change('release'); $this->fail('Expected database failure'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertSame(0, HmsHousekeepingState::count()); }
    }

    public function test_routes_and_views_are_registered()
    {
        $this->assertStringContainsString('/hms/housekeeping', route('hms.housekeeping.board'));
        foreach (['hms::housekeeping.board', 'hms::housekeeping.history', 'hms::rooms.room_status'] as $name) {
            $path = app('view')->getFinder()->find($name);
            $compiled = app('blade.compiler')->compileString(file_get_contents($path));
            $this->assertStringNotContainsString('@selected', $compiled);
            $this->assertStringNotContainsString('@lang', $compiled);
        }
    }

    public function test_board_filters_missing_state_and_occupancy_without_leaking_other_business()
    {
        // Exercise the real controller query without the application's unrelated full layout.
        $this->viewFixture = tempnam(sys_get_temp_dir(), 'hk-view-');
        file_put_contents($this->viewFixture, 'Housekeeping board query fixture');
        app('view')->composer('hms::housekeeping.board', function ($view) { $view->setPath($this->viewFixture); });
        $controller = new \Modules\Hms\Http\Controllers\HousekeepingController();
        $load = function (array $filters) use ($controller) {
            $request = \Illuminate\Http\Request::create('/hms/housekeeping', 'GET', $filters);
            $request->setLaravelSession(app('session.store'));
            $request->session()->put('user.business_id', 1);
            $request->setUserResolver(fn () => $this->actor);
            $response = $controller->index($request, $this->service);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            return $response->getOriginalContent()->getData()['rooms']->pluck('id')->all();
        };
        $this->assertSame([1], $load(['status' => 'unverified', 'occupancy' => 'vacant']));
        $this->assertSame([], $load(['occupancy' => 'occupied']));
        $this->change('release');
        $this->assertSame([], $load(['status' => 'unverified']));
        $this->assertSame([1], $load(['status' => 'ready']));
        DB::table('transactions')->insert(['id' => 1, 'business_id' => 1, 'type' => 'hms_booking', 'status' => 'confirmed', 'check_in' => now()]);
        DB::table('hms_booking_lines')->insert(['transaction_id' => 1, 'hms_room_id' => 1]);
        $this->assertSame([1], $load(['occupancy' => 'occupied']));
        $this->assertSame([], $load(['occupancy' => 'vacant']));
    }
}
