<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlatformSuperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $clinicOwner;

    protected User $receptionist;

    protected Tenant $tenant1;

    protected Tenant $tenant2;

    protected string $superAdminToken;

    protected string $clinicOwnerToken;

    protected string $receptionistToken;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Create Platform Super Admin
        $this->superAdmin = User::create([
            'name' => 'Platform Admin',
            'email' => 'superadmin@platform.test',
            'password' => Hash::make('password'),
            'tenant_id' => null,
        ]);
        $this->superAdmin->is_super_admin = true;
        $this->superAdmin->save();

        $this->superAdminToken = $this->superAdmin->createToken('super-admin-token')->plainTextToken;

        // 2. Create Tenants
        $id1 = 'super1-'.Str::random(6);
        $id2 = 'super2-'.Str::random(6);

        $this->tenant1 = Tenant::create(['id' => $id1]);
        $this->tenant1->is_active = true;
        $this->tenant1->save();
        $this->tenant1->domains()->create(['domain' => $id1.'.test']);

        $this->tenant2 = Tenant::create(['id' => $id2]);
        $this->tenant2->is_active = true;
        $this->tenant2->save();
        $this->tenant2->domains()->create(['domain' => $id2.'.test']);

        $this->tenant1->run(function () {
            setPermissionsTeamId($this->tenant1->id);

            $branch1 = Branch::create([
                'name' => 'Main Branch Tenant 1',
                'address' => 'Cairo, Egypt',
            ]);

            $ownerRole = Role::firstOrCreate(['name' => 'clinic_owner', 'guard_name' => 'web']);
            $doctorRole = Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);
            $recRole = Role::firstOrCreate(['name' => 'receptionist', 'guard_name' => 'web']);

            $this->clinicOwner = User::create([
                'name' => 'Dr. Clinic Owner',
                'email' => 'owner@tenant1.test',
                'password' => Hash::make('password'),
            ]);
            $this->clinicOwner->syncRoles([$ownerRole]);
            $this->clinicOwner->branches()->sync([$branch1->id]);

            $this->receptionist = User::create([
                'name' => 'Receptionist T1',
                'email' => 'reception@tenant1.test',
                'password' => Hash::make('password'),
            ]);
            $this->receptionist->syncRoles([$recRole]);
            $this->receptionist->branches()->sync([$branch1->id]);

            $this->clinicOwnerToken = $this->clinicOwner->createToken('owner-token')->plainTextToken;
            $this->receptionistToken = $this->receptionist->createToken('rec-token')->plainTextToken;
        });

        tenancy()->end();
        if (function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId(null);
        }
    }

    /** @test */
    public function test_non_super_admin_receives_403_on_platform_metrics(): void
    {
        $regularUser = User::create([
            'name' => 'Regular Central User',
            'email' => 'regular@platform.test',
            'password' => Hash::make('password'),
            'is_super_admin' => false,
        ]);
        $regularToken = $regularUser->createToken('regular-token')->plainTextToken;

        $resOwner = $this->withHeader('Authorization', 'Bearer '.$regularToken)
            ->getJson('/api/v1/platform/metrics');

        $resOwner->assertStatus(403);
        $resOwner->assertJson([
            'status' => 'error',
            'message' => 'غير مصرح لك بالوصول إلى لوحة التحكم المركزية للمنصة.',
        ]);
    }

    /** @test */
    public function test_super_admin_receives_accurate_global_platform_metrics(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/platform/metrics');

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'data' => [
                'total_tenants' => 2,
                'active_tenants' => 2,
                'total_doctors' => 0,
                'total_appointments' => 0,
                'today_appointments' => 0,
            ],
        ]);
    }

    /** @test */
    public function test_super_admin_can_list_tenants_and_view_details(): void
    {
        // List tenants
        $listRes = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/platform/tenants');

        $listRes->assertStatus(200);
        $listRes->assertJsonStructure([
            'status',
            'data' => [
                '*' => ['id', 'clinic_name', 'domain', 'is_active', 'branches_count', 'created_at'],
            ],
            'meta' => ['current_page', 'last_page', 'total'],
        ]);

        // Show tenant details
        $detailRes = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/platform/tenants/'.$this->tenant1->id);

        $detailRes->assertStatus(200);
        $detailRes->assertJson([
            'status' => 'success',
            'data' => [
                'id' => $this->tenant1->id,
                'is_active' => true,
                'branches_count' => 1,
            ],
        ]);
    }

    /** @test */
    public function test_super_admin_fetches_tenant_staff_with_strictly_scoped_roles(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/platform/tenants/'.$this->tenant1->id.'/users');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'data' => [
                '*' => ['id', 'name', 'email', 'roles', 'branches'],
            ],
        ]);

        $users = $response->json('data');
        $this->assertNotEmpty($users);

        $ownerData = collect($users)->firstWhere('email', 'owner@tenant1.test');
        $this->assertNotNull($ownerData);
        $this->assertContains('clinic_owner', $ownerData['roles']);
    }

    /** @test */
    public function test_super_admin_can_toggle_tenant_status_and_it_creates_audit_log(): void
    {
        $toggleRes = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/platform/tenants/'.$this->tenant1->id.'/status', [
                'is_active' => false,
            ]);

        $toggleRes->assertStatus(200);
        $toggleRes->assertJson([
            'status' => 'success',
            'data' => [
                'id' => $this->tenant1->id,
                'is_active' => false,
            ],
        ]);

        $this->assertDatabaseHas('tenants', [
            'id' => $this->tenant1->id,
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('platform_audit_logs', [
            'super_admin_id' => $this->superAdmin->id,
            'action' => 'suspend_tenant',
            'tenant_id' => $this->tenant1->id,
        ]);
    }

    /** @test */
    public function test_impersonation_generates_single_use_code_and_exchanges_for_session(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->postJson('/api/v1/platform/tenants/'.$this->tenant1->id.'/impersonate');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'code',
                'tenant_id',
                'domain',
                'redirect_url',
                'expires_at',
                'impersonated_user' => ['id', 'name', 'email'],
            ],
        ]);

        $responseData = $response->json('data');
        $this->assertArrayNotHasKey('token', $responseData);
        $this->assertNotEmpty($responseData['code']);
        $this->assertStringContainsString('impersonation_code=', $responseData['redirect_url']);
        $this->assertEquals($this->clinicOwner->id, $responseData['impersonated_user']['id']);

        // Verify audit log
        $this->assertDatabaseHas('platform_audit_logs', [
            'super_admin_id' => $this->superAdmin->id,
            'action' => 'impersonate_clinic_owner',
            'tenant_id' => $this->tenant1->id,
        ]);

        // Verify audit log model record count
        $auditLog = PlatformAuditLog::where('tenant_id', $this->tenant1->id)
            ->where('action', 'impersonate_clinic_owner')
            ->first();

        $this->assertNotNull($auditLog);
        $this->assertEquals($this->superAdmin->id, $auditLog->super_admin_id);

        // Single-use exchange establishes tenant session & rejects replay
        $domain = $responseData['domain'];
        $this->app['auth']->forgetGuards();
        $exchangeRes = $this->postJson("http://{$domain}/api/v1/impersonation/exchange", [
            'code' => $responseData['code'],
        ])->assertOk();
        $this->assertEquals($this->clinicOwner->id, $exchangeRes->json('user.id'));
        $this->assertArrayNotHasKey('token', $exchangeRes->json());

        // Replay must fail with 401 INVALID_IMPERSONATION_CODE
        $this->app['auth']->forgetGuards();
        $this->postJson("http://{$domain}/api/v1/impersonation/exchange", [
            'code' => $responseData['code'],
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_IMPERSONATION_CODE');
    }

    /** @test */
    public function test_super_admin_can_access_me_and_logout_on_central_domain_and_platform_prefix(): void
    {
        // 1. GET /api/v1/platform/me
        $resPlatformMe = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/platform/me');

        $resPlatformMe->assertStatus(200);
        $resPlatformMe->assertJson([
            'user' => [
                'id' => $this->superAdmin->id,
                'email' => $this->superAdmin->email,
                'is_super_admin' => true,
            ],
        ]);

        // 2. GET /api/v1/me (Global Central Domain Endpoint)
        $resGlobalMe = $this->withHeader('Authorization', 'Bearer '.$this->superAdminToken)
            ->getJson('/api/v1/me');

        $resGlobalMe->assertStatus(200);
        $resGlobalMe->assertJson([
            'user' => [
                'id' => $this->superAdmin->id,
                'email' => $this->superAdmin->email,
                'is_super_admin' => true,
            ],
        ]);

        // 3. POST /api/v1/platform/logout (dedicated token so revocation is isolated & verified)
        $platformLogoutToken = $this->superAdmin->createToken('platform-logout-token', ['platform'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $resPlatformLogout = $this->withHeader('Authorization', 'Bearer '.$platformLogoutToken)
            ->postJson('/api/v1/platform/logout');

        $resPlatformLogout->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformLogoutToken)
            ->getJson('/api/v1/platform/me')
            ->assertStatus(401);

        // 4. POST /api/v1/logout (dedicated token so revocation is isolated & verified)
        $globalLogoutToken = $this->superAdmin->createToken('global-logout-token', ['platform'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $resGlobalLogout = $this->withHeader('Authorization', 'Bearer '.$globalLogoutToken)
            ->postJson('/api/v1/logout');

        $resGlobalLogout->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$globalLogoutToken)
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }

    /** @test */
    public function test_non_super_admin_receives_403_on_platform_me(): void
    {
        $regularUser = User::create([
            'name' => 'Regular Central User',
            'email' => 'regular_me@platform.test',
            'password' => Hash::make('password'),
            'is_super_admin' => false,
        ]);
        $regularToken = $regularUser->createToken('regular-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$regularToken)
            ->getJson('/api/v1/platform/me');

        $response->assertStatus(403);
        $response->assertJson([
            'status' => 'error',
            'message' => 'غير مصرح لك بالوصول إلى لوحة التحكم المركزية للمنصة.',
        ]);
    }

    protected function tearDown(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        foreach (['tenant1', 'tenant2'] as $prop) {
            if (isset($this->{$prop})) {
                try {
                    $this->{$prop}->delete();
                } catch (\Throwable) {
                    // Ignore cleanup errors when database was already torn down
                }
            }
        }

        parent::tearDown();
    }
}
