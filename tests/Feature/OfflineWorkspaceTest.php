<?php
namespace Tests\Feature;

use App\Services\OfflineWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OfflineWorkspaceTest extends TestCase
{
    public function test_templates_are_cached_by_revision_and_never_render_record_specific_urls()
    {
        config(['cache.default' => 'array']); Cache::flush(); $calls = [];
        $workspace = \Mockery::mock(OfflineWorkspace::class)->makePartial();
        $workspace->shouldReceive('modules')->andReturn(['brands' => ['path' => 'brands', 'controller' => 'unused', 'params' => [], 'collection' => 'brand-records']]);
        $workspace->shouldReceive('read')->andReturnUsing(function ($request, $module, $method = 'index', $args = []) use (&$calls) { $calls[] = [$module['path'], $method, $args]; return '<html><input name="_token" value="secret"><div>Original UI</div></html>'; });
        $actor = new class { public function can($permission) { return in_array($permission, ['user.update', 'product.update']); } public function permitted_locations() { return [1]; } };
        $request = Request::create('/offline/workspace/templates'); $request->setLaravelSession(session()); $request->setUserResolver(fn () => $actor);
        $first = $workspace->templates($request, 'test-revision'); $second = $workspace->templates($request, 'test-revision');
        $this->assertSame($first, $second); $this->assertCount(3, $calls); $this->assertSame(['users/__record__/edit', 'edit', [0]], $calls[2]);
        $this->assertStringNotContainsString('secret', $first['pages']['brands']); $this->assertStringContainsString('Original UI', $first['pages']['brands']);
        $this->assertArrayNotHasKey('controller', $first['modules'][0]);
    }
    public function test_modules_respect_permissions_and_sanitized_templates_have_no_session_tokens()
    {
        $workspace = new OfflineWorkspace(); $actor = new class { public function can($permission) { return in_array($permission, ['supplier.view_own', 'customer.view', 'unit.view']); } };
        $this->assertSame(['contacts?type=supplier', 'contacts?type=customer', 'customer-group', 'units'], array_keys($workspace->modules($actor)));
        $html = $workspace->sanitize('<html><meta name="csrf-token" content="secret"><input value="token" name="_token"></html>');
        $this->assertStringNotContainsString('secret', $html); $this->assertStringNotContainsString('value="token"', $html); $this->assertStringContainsString('data-offline-product-page="true"', $html);
    }
    public function test_internal_render_preserves_localhost_subdirectory_urls_and_restores_original_request()
    {
        $finder = app('view')->getFinder(); $finder->prependLocation(base_path('tests/fixtures/offline-layout')); $finder->flush();
        $controller = new class { public function index() { return view('probe'); } }; $this->app->instance(get_class($controller), $controller);
        $request = Request::create('http://localhost/sub/offline/workspace/templates', 'GET', [], [], [], ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => 'C:/app/public/index.php', 'PHP_SELF' => '/sub/index.php']); $request->setLaravelSession(session());
        $html = (new OfflineWorkspace())->read($request, ['path' => 'brands', 'controller' => get_class($controller), 'params' => []]);
        $this->assertStringContainsString('http://localhost/sub/js/vendor.js', $html); $this->assertSame($request, app('request')); $this->assertSame('/sub', app('request')->getBaseUrl());
    }
    public function test_user_form_serialization_excludes_authentication_secrets_including_future_columns()
    {
        $user = \Mockery::mock(\App\User::class)->makePartial(); $user->setRawAttributes(['id' => 1, 'first_name' => 'Ali', 'password' => 'hash', 'remember_token' => 'secret', 'two_factor_secret' => 'private', 'api_token' => 'private', 'service_staff_pin' => 'private']);
        foreach (['roles', 'permissions', 'contactAccess'] as $relation) $user->setRelation($relation, collect()); $user->shouldReceive('can')->andReturn(false);
        $form = OfflineWorkspace::userForm($user); $this->assertSame('Ali', $form['first_name']);
        foreach (['password', 'remember_token', 'two_factor_secret', 'api_token', 'service_staff_pin'] as $field) $this->assertArrayNotHasKey($field, $form);
    }
    public function test_internal_reads_from_a_json_batch_use_their_own_query_parameters()
    {
        $controller = new class { public function index() { return response()->json(['data' => request()->input('start'), 'location' => request()->input('location_id')]); } };
        $this->app->instance(get_class($controller), $controller);
        $request = Request::create('http://localhost/sub/offline/workspace/state', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"cursors":{"pos":0}}'); $request->setLaravelSession(session());
        $result = (new OfflineWorkspace())->read($request, ['path' => 'pos', 'controller' => get_class($controller), 'params' => []], 'index', [], ['start' => 20, 'location_id' => 1], true);
        $this->assertSame(['data' => 20, 'location' => 1], $result); $this->assertSame($request, app('request'));
    }
}
