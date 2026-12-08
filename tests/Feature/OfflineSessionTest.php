<?php

namespace Tests\Feature;

use App\Business;
use App\Services\OfflineWorkspace;
use App\User;
use Tests\TestCase;

class OfflineSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $actor = new User(); $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $business = new Business(); $business->setRawAttributes(['id' => 1, 'is_active' => 1]); $actor->setRelation('business', $business);
        $this->be($actor);
        $workspace = \Mockery::mock(OfflineWorkspace::class); $workspace->shouldReceive('revision')->andReturn('test-revision');
        $this->app->instance(OfflineWorkspace::class, $workspace);
    }

    public function test_default_verified_offline_session_has_no_idle_expiry()
    {
        $this->getJson('http://localhost/offline/session')->assertOk()->assertJson([
            'userId' => '11', 'businessId' => '1', 'expiresAt' => null, 'persistentAccess' => true,
        ])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse(config('session.idle_timeout_enabled'));
        $this->assertGreaterThanOrEqual(5256000, config('session.lifetime'));
    }

    public function test_explicit_finite_offline_policy_is_still_available()
    {
        config(['offline.access_hours' => 8]);
        $before = now()->addHours(8)->getTimestampMs();
        $response = $this->getJson('http://localhost/offline/session')->assertOk()->assertJson(['persistentAccess' => false]);
        $this->assertGreaterThanOrEqual($before, $response->json('expiresAt'));
    }

    public function test_disabled_user_is_denied_even_with_persistent_access()
    {
        auth()->user()->status = 'inactive';
        $this->getJson('http://localhost/offline/session')->assertForbidden();
        auth()->user()->status = 'active'; auth()->user()->allow_login = 0;
        $this->getJson('http://localhost/offline/session')->assertForbidden();
    }
}
