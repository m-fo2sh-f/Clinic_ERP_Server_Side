<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CrossTenantSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    protected string $domainA;

    protected string $domainB;

    protected User $doctorA;

    protected string $tokenA;

    protected function setUp(): void
    {
        parent::setUp();

        $suffixA = Str::lower(Str::random(6));
        $suffixB = Str::lower(Str::random(6));

        $this->domainA = "tenant-a-{$suffixA}.test";
        $this->domainB = "tenant-b-{$suffixB}.test";

        // 1. إنشاء Tenant A و Tenant B
        $this->tenantA = Tenant::create(['id' => "tenant-a-{$suffixA}"]);
        $this->tenantA->domains()->create(['domain' => $this->domainA]);

        $this->tenantB = Tenant::create(['id' => "tenant-b-{$suffixB}"]);
        $this->tenantB->domains()->create(['domain' => $this->domainB]);

        // 2. إعداد الأدوار وتعيين معزل التينانت A تحت Spatie
        tenancy()->initialize($this->tenantA);
        setPermissionsTeamId($this->tenantA->id);

        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);

        // 3. إنشاء Doctor A ينتمي حصرياً وتنظيمياً لـ Tenant A فقط
        $this->doctorA = User::factory()->create([
            'email' => "doctorA@{$this->domainA}",
        ]);
        setPermissionsTeamId($this->tenantA->id);
        $this->doctorA->assignRole('doctor');

        // إنشاء فرع داخل Tenant A وتعيين الدكتور له
        $branchA = Branch::factory()->create();
        $this->doctorA->branches()->attach($branchA->id);

        // 4. توليد Sanctum Token للدكتور A داخل قاعدة بيانات Tenant A
        $this->tokenA = $this->doctorA->createToken('doctor-a-token', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();
    }

    protected function tearDown(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        foreach (['tenantA', 'tenantB'] as $prop) {
            if (isset($this->{$prop})) {
                try {
                    $this->{$prop}->delete();
                } catch (\Throwable) {
                    // Ignore cleanup error if DB already dropped
                }
            }
        }

        parent::tearDown();
    }

    /** @test */
    public function test_prevents_user_from_accessing_another_tenant_data_with_valid_sanctum_token(): void
    {
        // 5. إرسال طلب من Doctor A إلى Endpoint يخص Tenant B عبر النطاق (domainB) -> مرفوض 401 لعزل قاعدة بيانات التوكنات
        $this->app['auth']->forgetGuards();
        $crossTenantResponse = $this->withHeader('Authorization', 'Bearer '.$this->tokenA)
            ->getJson("http://{$this->domainB}/api/v1/patients");

        $crossTenantResponse->assertStatus(401);

        // 6. إذا حاول مستخدم داخل Tenant B استخدام توكن يحمل صلاحية Tenant A -> يُرفض بـ 403 TENANT_ACCESS_DENIED
        tenancy()->initialize($this->tenantB);
        setPermissionsTeamId($this->tenantB->id);
        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);
        $branchB = Branch::factory()->create();
        $doctorB = User::factory()->create(['email' => "doctorB@{$this->domainB}"]);
        $doctorB->assignRole('doctor');
        $doctorB->branches()->attach($branchB->id);
        $wrongScopeToken = $doctorB->createToken('wrong-scope', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $forbiddenScopeResponse = $this->withHeader('Authorization', 'Bearer '.$wrongScopeToken)
            ->getJson("http://{$this->domainB}/api/v1/patients");

        $forbiddenScopeResponse->assertStatus(403);
        $forbiddenScopeResponse->assertJson([
            'status' => 'error',
            'code' => 'TENANT_ACCESS_DENIED',
            'message' => 'غير مصرح لك بالوصول لبيانات هذه العيادة.',
        ]);

        // 7. إرسال التوكن الصحيح إلى Endpoint يخص Tenant A (domainA) -> نجاح 200 OK
        $this->app['auth']->forgetGuards();
        $validTenantResponse = $this->withHeader('Authorization', 'Bearer '.$this->tokenA)
            ->getJson("http://{$this->domainA}/api/v1/patients");

        $validTenantResponse->assertStatus(200);
    }

    /** @test */
    public function test_spatie_roles_are_strictly_isolated_between_tenants(): void
    {
        // 1. في سياق Tenant A: الدكتور A يمتلك دور doctor
        tenancy()->initialize($this->tenantA);
        setPermissionsTeamId($this->tenantA->id);
        $this->assertTrue($this->doctorA->hasRole('doctor'));
        $this->assertEquals(['doctor'], $this->doctorA->getRoleNames()->toArray());
        tenancy()->end();

        // 2. في سياق Tenant B: الدكتور A لا يمتلك أي دور تحت Tenant B
        tenancy()->initialize($this->tenantB);
        setPermissionsTeamId($this->tenantB->id);
        $this->doctorA->unsetRelation('roles');
        $this->assertFalse($this->doctorA->hasRole('doctor'));
        $this->assertEmpty($this->doctorA->getRoleNames());
        tenancy()->end();
    }

    /** @test */
    public function test_user_attached_via_branch_only_has_access_to_their_tenant_and_denied_others(): void
    {
        // 1. إنشاء مستخدم وربطه بفرع في Tenant A
        tenancy()->initialize($this->tenantA);
        $branchUser = User::factory()->create([
            'email' => "nurseA@{$this->domainA}",
        ]);
        $branchA = Branch::firstOrCreate(['name' => 'فرع التمريض']);
        $branchUser->branches()->attach($branchA->id);
        Role::firstOrCreate(['name' => 'receptionist', 'guard_name' => 'web']);
        setPermissionsTeamId($this->tenantA->id);
        $branchUser->assignRole('receptionist');
        $nurseToken = $branchUser->createToken('nurse-token', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // 2. الوصول لبيانات Tenant A مسموح 200 OK
        $this->app['auth']->forgetGuards();
        $validResponse = $this->withHeader('Authorization', 'Bearer '.$nurseToken)
            ->getJson("http://{$this->domainA}/api/v1/patients");
        $validResponse->assertStatus(200);

        // 3. محاولة استخدام نفس التوكين للوصول لـ Tenant B تُرفض 401 (قاعدة بيانات معزولة)
        $this->app['auth']->forgetGuards();
        $crossResponse = $this->withHeader('Authorization', 'Bearer '.$nurseToken)
            ->getJson("http://{$this->domainB}/api/v1/patients");
        $crossResponse->assertStatus(401);

        // 4. مستخدم في Tenant B غير مربوط بأي فرع داخل Tenant B يُرفض بـ 403 TENANT_ACCESS_DENIED
        tenancy()->initialize($this->tenantB);
        setPermissionsTeamId($this->tenantB->id);
        Role::firstOrCreate(['name' => 'receptionist', 'guard_name' => 'web']);
        $unattachedUser = User::factory()->create(['email' => "unattached@{$this->domainB}"]);
        $unattachedUser->assignRole('receptionist');
        $unattachedToken = $unattachedUser->createToken('unattached', ["tenant:{$this->tenantB->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $deniedResponse = $this->withHeader('Authorization', 'Bearer '.$unattachedToken)
            ->getJson("http://{$this->domainB}/api/v1/patients");
        $deniedResponse->assertStatus(403);
        $deniedResponse->assertJson([
            'status' => 'error',
            'code' => 'TENANT_ACCESS_DENIED',
        ]);
    }

    /** @test */
    public function test_unauthenticated_request_returns_401_for_sanctum_handling(): void
    {
        $response = $this->getJson("http://{$this->domainA}/api/v1/patients");
        $response->assertStatus(401);
    }

    /** @test */
    public function test_cross_tenant_login_attempt_is_rejected(): void
    {
        // محاولة تسجيل دخول مستخدم تابع لـ Tenant A في نطاق Tenant B -> غير موجود بقاعدة بيانات Tenant B (401)
        $response = $this->postJson("http://{$this->domainB}/api/v1/login", [
            'email' => "doctorA@{$this->domainA}",
            'password' => 'password',
        ]);

        $response->assertStatus(401);

        // مستخدم في Tenant B بدون فرع مرفوض 403
        tenancy()->initialize($this->tenantB);
        setPermissionsTeamId($this->tenantB->id);
        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);
        $noBranchUser = User::factory()->create(['email' => "nobranch@{$this->domainB}"]);
        $noBranchUser->assignRole('doctor');
        tenancy()->end();

        $noBranchLogin = $this->postJson("http://{$this->domainB}/api/v1/login", [
            'email' => "nobranch@{$this->domainB}",
            'password' => 'password',
        ]);

        $noBranchLogin->assertStatus(403);
    }
}
