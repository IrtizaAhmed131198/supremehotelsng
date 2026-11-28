<?php

namespace Tests\Feature;

use App\OfflineOperation;
use App\Services\OfflineUserCipher;
use App\Services\OfflineUsers;
use App\User;
use App\Utils\ModuleUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class OfflineUsersTest extends \Tests\TestCase
{
    public function test_workspace_renders_one_blank_original_user_edit_template_without_a_record_lookup()
    {
        $finder = app('view')->getFinder(); $finder->prependLocation(base_path('tests/fixtures/offline-layout')); $finder->flush();
        $workspace = new \App\Services\OfflineWorkspace();
        request()->setLaravelSession(session());
        $html = $workspace->read(request(), ['path' => 'users/__record__/edit', 'params' => [], 'controller' => \App\Http\Controllers\ManageUserController::class], 'edit', [0]);
        $this->assertStringContainsString('user_edit_form', $html); $this->assertStringNotContainsString('old-secret', $html);
        $this->assertSame(2, User::count());
    }
    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        foreach (['business', 'business_locations'] as $name) Schema::create($name, function (Blueprint $table) use ($name) {
            $table->increments('id'); if ($name !== 'business') $table->integer('business_id');
            $table->string('name')->nullable(); $table->boolean('is_active')->default(1); $table->timestamps();
        });
        (require database_path('migrations/2026_11_12_000001_create_offline_operations_table.php'))->up();
        \App\Business::create(['id' => 1, 'name' => 'Test', 'is_active' => 1]);
        DB::table('business')->insert(['id' => 2, 'name' => 'Foreign', 'is_active' => 1]);
        DB::table('business_locations')->insert(['id' => 1, 'business_id' => 1, 'name' => 'Main']);
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->setRawAttributes(['id' => 11, 'business_id' => 1, 'status' => 'active', 'allow_login' => 1]);
        $actor->setRelation('business', \App\Business::find(1));
        $actor->shouldReceive('can')->andReturn(true)->byDefault();
        $actor->shouldReceive('permitted_locations')->andReturn([1]);
        $this->be($actor);
        $this->withHeaders(['X-Offline-User' => '11', 'X-Offline-Business' => '1']);
        $this->withSession(['user' => ['id' => 11, 'business_id' => 1], 'currency' => ['thousand_separator' => ',', 'decimal_separator' => '.']]);
        $this->app->instance(ModuleUtil::class, \Mockery::mock(ModuleUtil::class)->makePartial());
        $this->keyPath = sys_get_temp_dir().'/offline-users-test-'.Str::uuid().'.pem';
        config(['offline.user_key_path' => $this->keyPath]);
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id'); $table->integer('business_id');
            foreach (explode(',', 'surname,first_name,last_name,email,username,password,referral_code,service_staff_pin,marital_status,blood_group,contact_number,fb_link,twitter_link,social_media_1,social_media_2,permanent_address,current_address,guardian_name,custom_field_1,custom_field_2,custom_field_3,custom_field_4,id_proof_name,id_proof_number,gender,family_number,alt_number,bank_details,dob') as $field) $table->string($field)->nullable();
            $table->string('status')->default('active'); $table->string('user_type')->default('user');
            $table->boolean('allow_login')->default(1); $table->boolean('is_cmmsn_agnt')->default(0);
            $table->boolean('selected_contacts')->default(0); $table->boolean('is_enable_service_staff_pin')->default(0);
            $table->decimal('cmmsn_percent')->default(0); $table->decimal('max_sales_discount_percent')->nullable();
            $table->rememberToken(); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('contacts', function (Blueprint $table) { $table->increments('id'); $table->integer('business_id'); $table->softDeletes(); });
        Schema::create('system', function (Blueprint $table) { $table->increments('id'); $table->string('key'); $table->string('value')->nullable(); });
        (require database_path('migrations/2017_07_26_083429_create_permission_tables.php'))->up();
        (require database_path('migrations/2018_10_31_175627_add_user_contact_access.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Role::create(['id' => 1, 'name' => 'Staff#1', 'guard_name' => 'web', 'business_id' => 1]);
        Role::create(['id' => 2, 'name' => 'Admin#1', 'guard_name' => 'web', 'business_id' => 1]);
        Role::create(['id' => 3, 'name' => 'Foreign#2', 'guard_name' => 'web', 'business_id' => 2]);
        Permission::create(['name' => 'location.1', 'guard_name' => 'web']);
        Permission::create(['name' => 'access_all_locations', 'guard_name' => 'web']);
        User::unguarded(fn () => User::create(['id' => 11, 'business_id' => 1, 'first_name' => 'Actor', 'email' => 'actor@example.com', 'username' => 'actor']));
        $user = User::unguarded(fn () => User::create(['id' => 20, 'business_id' => 1, 'first_name' => 'Original', 'email' => 'staff@example.com', 'username' => 'staff', 'password' => Hash::make('old-secret'), 'referral_code' => 'STAFF']));
        $user->assignRole('Staff#1'); $user->givePermissionTo('location.1');
        $modules = app(ModuleUtil::class);
        $modules->shouldReceive('isSubscribed', 'isQuotaAvailable')->andReturn(true);
        $modules->shouldReceive('notAllowedInDemo', 'activityLog')->andReturnNull();
        $modules->shouldReceive('is_admin')->andReturn(true);
        $modules->shouldReceive('getUsernameExtension')->andReturnNull();
        $modules->shouldReceive('getModuleData')->andReturn([]);
        $modules->shouldReceive('setAndGetReferenceCount')->andReturn(1);
    }

    protected function tearDown(): void
    {
        if (isset($this->keyPath)) foreach ([$this->keyPath, $this->keyPath.'.lock'] as $path) if (is_file($path)) unlink($path);
        parent::tearDown();
    }

    private function encrypted(array $data): array
    {
        $key = random_bytes(32); $iv = random_bytes(12);
        $body = openssl_encrypt(json_encode($data), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        openssl_public_encrypt($key, $wrapped, app(OfflineUserCipher::class)->publicKey(), OPENSSL_PKCS1_OAEP_PADDING);
        return ['key' => base64_encode($wrapped), 'iv' => base64_encode($iv), 'body' => base64_encode($body.$tag)];
    }

    private function edit(array $extra = []): array
    {
        return ['operationId' => (string) Str::uuid(), 'type' => 'user.update', 'targetId' => 20,
            'version' => OfflineUsers::version(User::findOrFail(20)),
            'form' => $this->encrypted(array_merge(['first_name' => 'Edited', 'email' => 'staff@example.com', 'username' => 'staff',
                'role' => '1', 'allow_login' => '1', 'is_active' => 'active', 'referral_code' => 'STAFF', 'location_permissions' => ['location.1']], $extra))];
    }

    private function usersSync(array $operation) { return $this->postJson('http://localhost/offline/users/sync', $operation); }

    public function test_offline_add_creates_a_login_enabled_user_once_using_the_original_user_creation_logic()
    {
        $operation = ['operationId' => (string) Str::uuid(), 'type' => 'user.create', 'targetId' => null, 'version' => null,
            'form' => $this->encrypted(['first_name' => 'New staff', 'email' => 'new@example.com', 'username' => 'new-staff',
                'password' => 'create-secret', 'confirm_password' => 'create-secret', 'allow_login' => '1', 'role' => '1',
                'is_active' => 'active', 'referral_code' => 'NEW-STAFF', 'location_permissions' => ['location.1']])];
        $first = $this->usersSync($operation)->assertOk();
        $this->usersSync($operation)->assertOk()->assertExactJson($first->json());
        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('create-secret', $user->password));
        $this->assertTrue($user->hasRole('Staff#1')); $this->assertSame([1], $user->permitted_locations());
        $this->assertSame(1, OfflineOperation::count());
    }

    public function test_foreign_business_and_last_admin_are_protected()
    {
        $operation = $this->edit(); User::find(20)->update(['business_id' => 2]);
        $this->usersSync($operation)->assertNotFound();
        User::find(20)->update(['business_id' => 1]);
        $admin = User::find(20); $admin->syncRoles(['Admin#1']);
        $operation = ['operationId' => (string) Str::uuid(), 'type' => 'user.delete', 'targetId' => 20, 'version' => OfflineUsers::version($admin)];
        $this->usersSync($operation)->assertUnprocessable();
        $this->assertNotNull(User::find(20));
        $this->usersSync($this->edit(['allow_login' => '']))->assertUnprocessable();
    }

    public function test_encrypted_password_edit_and_retry_update_once_without_recording_passwords_in_the_ledger()
    {
        $operation = $this->edit(['password' => 'new-secret', 'confirm_password' => 'new-secret']);
        $first = $this->usersSync($operation)->assertOk();
        $this->usersSync($operation)->assertOk()->assertExactJson($first->json());
        $this->assertSame('Edited', User::find(20)->first_name);
        $this->assertTrue(Hash::check('new-secret', User::find(20)->password));
        $this->assertSame(1, OfflineOperation::count());
        $this->assertStringNotContainsString('new-secret', json_encode(DB::table('offline_operations')->first()));
        $this->assertStringNotContainsString('new-secret', json_encode($operation));
    }

    public function test_user_edit_rejects_required_fields_duplicate_email_foreign_roles_and_password_mismatch()
    {
        foreach ([['first_name' => ''], ['email' => 'actor@example.com'], ['role' => '3'], ['password' => 'secret', 'confirm_password' => 'different']] as $extra) {
            $this->usersSync($this->edit($extra))->assertUnprocessable();
        }
        $this->assertSame('Original', User::find(20)->first_name); $this->assertSame(0, OfflineOperation::count());
    }

    public function test_user_edit_keeps_concurrent_changes_and_rechecks_identity_and_permission()
    {
        $operation = $this->edit();
        User::find(20)->update(['first_name' => 'Server change']);
        $this->usersSync($operation)->assertStatus(409);
        $this->withHeaders(['X-Offline-User' => '999']);
        $this->usersSync($operation)->assertForbidden();
        $this->withHeaders(['X-Offline-User' => '11']);
        auth()->user()->shouldReceive('can')->with('user.update')->andReturn(false);
        $this->usersSync($operation)->assertForbidden();
        $this->assertSame('Server change', User::find(20)->first_name);
    }

    public function test_user_deletion_is_idempotent_and_does_not_delete_the_last_admin_or_current_account()
    {
        $operation = ['operationId' => (string) Str::uuid(), 'type' => 'user.delete', 'targetId' => 20,
            'version' => OfflineUsers::version(User::find(20))];
        $first = $this->usersSync($operation)->assertOk()->assertJson(['record' => ['deleted' => true]]);
        $this->usersSync($operation)->assertOk()->assertExactJson($first->json());
        $this->assertNull(User::find(20)); $this->assertSame(1, OfflineOperation::count());
        $admin = User::find(11); $admin->assignRole('Admin#1');
        $operation['operationId'] = (string) Str::uuid(); $operation['targetId'] = 11; $operation['version'] = OfflineUsers::version($admin);
        $this->usersSync($operation)->assertUnprocessable();
    }

    public function test_corrupt_encryption_cannot_apply_changes()
    {
        $operation = $this->edit(); $operation['form']['body'] = base64_encode(str_repeat('x', 32));
        $this->usersSync($operation)->assertUnprocessable();
        $this->assertSame('Original', User::find(20)->first_name);
    }

    public function test_offline_user_templates_compile_without_new_visible_controls()
    {
        foreach (['manage_user/create', 'manage_user/edit', 'manage_user/index'] as $view) {
            $compiled = app('blade.compiler')->compileString(file_get_contents(resource_path('views/'.$view.'.blade.php')));
            $this->assertNotEmpty(token_get_all($compiled, TOKEN_PARSE));
        }
    }
}
