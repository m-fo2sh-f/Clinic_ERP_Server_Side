<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Enums\LiveQueueStatus;
use App\Enums\PaymentStatus;
use App\Http\Resources\Api\V1\Encounter\EncounterResource;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CentralDrug;
use App\Models\ClinicSetting;
use App\Models\DoctorDrug;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\LiveQueue;
use App\Models\Patient;
use App\Models\PlatformAuditLog;
use App\Models\Prescription;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Policies\DoctorDrugPolicy;
use App\Policies\EncounterPolicy;
use App\Policies\LiveQueuePolicy;
use App\Services\Clinic\Billing\BillingService;
use App\Support\SqlLikeSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, Tenant> */
    protected array $createdTenants = [];

    protected Tenant $tenantA;

    protected string $domainA;

    protected Branch $branchA1;

    protected Branch $branchA2;

    protected User $ownerA;

    protected User $doctorA1;

    protected User $doctorA2;

    protected User $doctorA3;

    protected User $receptionistA;

    protected Service $consultationService;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public_shared');

        $suffix = Str::lower(Str::random(6));
        $this->domainA = "clinic-audit-{$suffix}.my-saas.test";

        $this->tenantA = Tenant::create([
            'id' => "audit-a-{$suffix}",
            'is_active' => true,
            'data' => ['clinic_name' => 'Audit Clinic Alpha'],
        ]);
        $this->tenantA->domains()->create(['domain' => $this->domainA]);
        $this->createdTenants[] = $this->tenantA;

        tenancy()->initialize($this->tenantA);
        setPermissionsTeamId($this->tenantA->id);

        foreach (['clinic_owner', 'doctor', 'receptionist'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $this->branchA1 = Branch::factory()->create(['name' => 'Audit Branch A1']);
        $this->branchA2 = Branch::factory()->create(['name' => 'Audit Branch A2']);

        $this->ownerA = User::factory()->create([
            'email' => "owner@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $this->ownerA->assignRole('clinic_owner');
        $this->ownerA->branches()->attach([$this->branchA1->id, $this->branchA2->id]);

        $this->doctorA1 = User::factory()->create([
            'email' => "dr1@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $this->doctorA1->assignRole('doctor');
        $this->doctorA1->branches()->attach($this->branchA1->id);

        $this->doctorA2 = User::factory()->create([
            'email' => "dr2@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $this->doctorA2->assignRole('doctor');
        $this->doctorA2->branches()->attach($this->branchA1->id);

        // Strictly attached only to branch A2
        $this->doctorA3 = User::factory()->create([
            'email' => "dr3@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $this->doctorA3->assignRole('doctor');
        $this->doctorA3->branches()->attach($this->branchA2->id);

        $this->receptionistA = User::factory()->create([
            'email' => "rec@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $this->receptionistA->assignRole('receptionist');
        $this->receptionistA->branches()->attach($this->branchA1->id);

        $this->consultationService = Service::create([
            'name' => 'Consultation Fee',
            'code' => 'CONSULTATION',
            'default_price' => 250.00,
            'is_active' => true,
        ]);

        ClinicSetting::updateOrCreate(
            ['branch_id' => $this->branchA1->id, 'doctor_id' => null],
            ['queue_strategy' => 'hybrid', 'follow_up_window_days' => 14]
        );

        tenancy()->end();
    }

    protected function tearDown(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        foreach (array_reverse($this->createdTenants) as $tenant) {
            try {
                $tenant->delete();
            } catch (\Throwable) {
                // Ignore cleanup errors if DB already dropped
            }
        }

        parent::tearDown();
    }

    protected function createSecondTenant(): array
    {
        $suffix = Str::lower(Str::random(6));
        $domainB = "clinic-audit-b-{$suffix}.my-saas.test";
        $tenantB = Tenant::create([
            'id' => "audit-b-{$suffix}",
            'is_active' => true,
            'data' => ['clinic_name' => 'Audit Clinic Beta'],
        ]);
        $tenantB->domains()->create(['domain' => $domainB]);
        $this->createdTenants[] = $tenantB;

        return [$tenantB, $domainB];
    }

    protected function createSuperAdmin(string $email = 'audit-super@my-saas.test'): User
    {
        $superAdmin = User::create([
            'name' => 'Audit Super Admin',
            'email' => $email,
            'password' => Hash::make('AdminPass123!'),
            'is_active' => true,
            'locale' => 'ar',
        ]);
        $superAdmin->is_super_admin = true;
        $superAdmin->save();

        return $superAdmin;
    }

    protected function makeUuidDoctor(string $uuid, string $branchId): User
    {
        return new class($uuid, $branchId) extends User
        {
            public $incrementing = false;

            protected $keyType = 'string';

            private string $allowedBranchId;

            public function __construct(string $uuid = '', string $branchId = '')
            {
                parent::__construct();
                $this->id = $uuid;
                $this->allowedBranchId = $branchId;
            }

            public function hasRole($roles, ?string $guard = null): bool
            {
                $list = is_array($roles) ? $roles : [$roles];

                return in_array('doctor', $list, true);
            }

            public function hasAnyRole(...$roles): bool
            {
                $flat = collect($roles)->flatten()->all();

                return in_array('doctor', $flat, true);
            }

            public function branches()
            {
                return new class($this->allowedBranchId)
                {
                    public function __construct(private string $branchId) {}

                    public function where($column, $value)
                    {
                        $matches = (string) $value === $this->branchId;

                        return new class($matches)
                        {
                            public function __construct(private bool $matches) {}

                            public function exists(): bool
                            {
                                return $this->matches;
                            }
                        };
                    }
                };
            }
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function collectArrayKeysRecursive(array $data): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            if (is_array($value)) {
                $keys = array_merge($keys, $this->collectArrayKeysRecursive($value));
            }
        }

        return $keys;
    }

    // =========================================================================
    // OWASP 1: Tenant & Domain Isolation, Sanctum Scopes, CentralDrug Read-Only
    // =========================================================================
    public function test_owasp_01_tenant_domain_isolation_sanctum_abilities_and_central_drug_guard(): void
    {
        [$tenantB, $domainB] = $this->createSecondTenant();
        $superAdmin = $this->createSuperAdmin();

        $centralDrug = CentralDrug::create([
            'trade_name' => 'AuditPanadol500',
            'active_ingredient' => 'Paracetamol',
            'form' => 'Tablet',
            'strength' => '500mg',
        ]);

        // 1. Login on central authenticates via stateful session ONLY (zero token returned, expiration = 480)
        $centralLogin = $this->postJson('http://localhost/api/v1/login', [
            'email' => $superAdmin->email,
            'password' => 'AdminPass123!',
        ])->assertOk();

        $centralLogin->assertJsonMissingPath('token');
        $this->assertSame(0, $superAdmin->tokens()->count());
        $this->assertSame(480, config('sanctum.expiration'));
        $platformToken = $superAdmin->createToken('platform-audit', ['platform'])->plainTextToken;

        // 2. Login on tenant authenticates via stateful session ONLY (zero token returned)
        $this->app['auth']->forgetGuards();
        $tenantLogin = $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $this->doctorA1->email,
            'password' => 'SecretPass123!',
        ])->assertOk();

        $tenantLogin->assertJsonMissingPath('token');

        tenancy()->initialize($this->tenantA);
        $this->assertSame(0, $this->doctorA1->tokens()->count());
        $tenantAToken = $this->doctorA1->createToken('tenant-audit', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // 3. PreventAccessFromTenantDomains blocks /api/v1/platform/metrics on tenant & rogue subdomains (404)
        Session::flush();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson("http://{$this->domainA}/api/v1/platform/metrics")
            ->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson('http://rogue.my-saas.test/api/v1/platform/metrics')
            ->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson('http://evil.localhost/api/v1/platform/metrics')
            ->assertStatus(404);

        // Unregistered tenant subdomain returns clean 404 TENANT_NOT_FOUND instead of 500
        $this->getJson('http://unregistered-clinic.my-saas.test/sanctum/csrf-cookie')
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'TENANT_NOT_FOUND');

        // Central domain returns 200 for super_admin
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson('http://localhost/api/v1/platform/metrics')
            ->assertOk();

        // 4. Cross-scope token rejection
        Session::flush();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tenantAToken)
            ->getJson("http://{$domainB}/api/v1/me")
            ->assertStatus(401);

        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tenantAToken)
            ->getJson('http://localhost/api/v1/platform/metrics')
            ->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(401);

        // Explicit ability mismatch inside tenantB DB (token belongs to tenantB user but carries tenantA ability)
        tenancy()->initialize($tenantB);
        setPermissionsTeamId($tenantB->id);
        Role::firstOrCreate(['name' => 'clinic_owner', 'guard_name' => 'web']);
        $ownerB = User::factory()->create(['email' => "owner@{$domainB}", 'is_active' => true]);
        $ownerB->assignRole('clinic_owner');
        $forgedTenantScopeToken = $ownerB->createToken('forged', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$forgedTenantScopeToken)
            ->getJson("http://{$domainB}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_ACCESS_DENIED');

        // 5. Suspended tenant returns 403 TENANT_SUSPENDED on API & login
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->tenantA->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tenantAToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        $this->app['auth']->forgetGuards();
        $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $this->doctorA1->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');

        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->tenantA->update(['is_active' => true]);
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        // 6. CentralDrug readable via GET/search in tenant context, read-only on create/update/delete
        $this->app['auth']->forgetGuards();
        $searchRes = $this->withHeader('Authorization', 'Bearer '.$tenantAToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/doctor-drugs/search?query=AuditPanadol500")
            ->assertOk();
        $this->assertContains('AuditPanadol500', collect($searchRes->json('data'))->pluck('trade_name')->all());

        tenancy()->initialize($this->tenantA);
        $this->assertSame('AuditPanadol500', CentralDrug::search('AuditPanadol500')->first()?->trade_name);

        $createThrown = false;
        try {
            CentralDrug::create([
                'trade_name' => 'BlockedCreate',
                'active_ingredient' => 'None',
                'form' => 'Tablet',
                'strength' => '1mg',
            ]);
        } catch (RuntimeException) {
            $createThrown = true;
        }
        $this->assertTrue($createThrown, 'CentralDrug::create must throw RuntimeException in tenant context');

        $updateThrown = false;
        try {
            $centralDrug->update(['strength' => '999mg']);
        } catch (RuntimeException) {
            $updateThrown = true;
        }
        $this->assertTrue($updateThrown, 'CentralDrug::update must throw RuntimeException in tenant context');

        $deleteThrown = false;
        try {
            $centralDrug->delete();
        } catch (RuntimeException) {
            $deleteThrown = true;
        }
        $this->assertTrue($deleteThrown, 'CentralDrug::delete must throw RuntimeException in tenant context');

        tenancy()->end();
    }

    // =========================================================================
    // OWASP 2: Explicit Different-Prefix UUID IDOR Proof (Mandatory)
    // =========================================================================
    public function test_owasp_02_uuid_idor_string_strict_comparison_defeats_int_cast_collision(): void
    {
        $branchId = 'b0000001-0000-4000-8000-000000000001';

        $collisionPairs = [
            // Non-numeric / zero-int-prefix UUIDs: intval() === 0
            ['0000aaaa-1111-4000-8000-000000000001', '0000bbbb-2222-4000-8000-000000000002', 0],
            // 0195c010 UUIDv7-like prefix collision: intval() === 195
            ['0195c010-aaaa-4000-8000-000000000001', '0195c010-bbbb-4000-8000-000000000002', 195],
            // Numeric prefix UUID collision: intval() === 99
            ['99aaaa11-0000-4000-8000-000000000001', '99bbbb22-0000-4000-8000-000000000002', 99],
        ];

        $doctorDrugPolicy = new DoctorDrugPolicy;
        $encounterPolicy = new EncounterPolicy;
        $appointmentPolicy = new AppointmentPolicy;
        $liveQueuePolicy = new LiveQueuePolicy;

        foreach ($collisionPairs as [$uuidA, $uuidB, $expectedIntCollision]) {
            // Prove that naive numeric coercion WOULD have falsely matched both IDs
            $this->assertNotSame($uuidA, $uuidB);
            $this->assertSame($expectedIntCollision, intval($uuidA));
            $this->assertSame($expectedIntCollision, intval($uuidB));

            $doctorA = $this->makeUuidDoctor($uuidA, $branchId);
            $doctorB = $this->makeUuidDoctor($uuidB, $branchId);

            // 1. DoctorDrugPolicy
            $drug = new DoctorDrug;
            $drug->id = 'd0000001-0000-4000-8000-000000000001';
            $drug->doctor_id = $uuidA;

            $this->assertTrue($doctorDrugPolicy->view($doctorA, $drug));
            $this->assertTrue($doctorDrugPolicy->update($doctorA, $drug));
            $this->assertTrue($doctorDrugPolicy->delete($doctorA, $drug));
            $this->assertFalse($doctorDrugPolicy->view($doctorB, $drug));
            $this->assertFalse($doctorDrugPolicy->update($doctorB, $drug));
            $this->assertFalse($doctorDrugPolicy->delete($doctorB, $drug));

            // 2. EncounterPolicy + EncounterResource (private_notes)
            $encounter = new Encounter;
            $encounter->id = 'e0000001-0000-4000-8000-000000000001';
            $encounter->branch_id = $branchId;
            $encounter->doctor_id = $uuidA;
            $encounter->private_notes = 'Strict UUID Confidential Note';

            $this->assertTrue($encounterPolicy->view($doctorA, $encounter));
            $this->assertTrue($encounterPolicy->complete($doctorA, $encounter));
            $this->assertTrue($encounterPolicy->abandon($doctorA, $encounter));
            $this->assertFalse($encounterPolicy->view($doctorB, $encounter));
            $this->assertFalse($encounterPolicy->complete($doctorB, $encounter));
            $this->assertFalse($encounterPolicy->abandon($doctorB, $encounter));

            $requestA = Request::create('/api/v1/encounters/'.$encounter->id, 'GET');
            $requestA->setUserResolver(fn () => $doctorA);
            $resolvedA = (new EncounterResource($encounter))->resolve($requestA);
            $this->assertSame('Strict UUID Confidential Note', $resolvedA['private_notes']);

            $requestB = Request::create('/api/v1/encounters/'.$encounter->id, 'GET');
            $requestB->setUserResolver(fn () => $doctorB);
            $resolvedB = (new EncounterResource($encounter))->toArray($requestB);
            $encodedB = json_encode((new EncounterResource($encounter))->response($requestB)->getData(true));
            $this->assertStringNotContainsString('Strict UUID Confidential Note', (string) $encodedB);
            $this->assertNotSame('Strict UUID Confidential Note', $resolvedB['private_notes']);

            // 3. AppointmentPolicy
            $appointment = new Appointment;
            $appointment->id = 'a0000001-0000-4000-8000-000000000001';
            $appointment->branch_id = $branchId;
            $appointment->doctor_id = $uuidA;

            $this->assertTrue($appointmentPolicy->update($doctorA, $appointment));
            $this->assertTrue($appointmentPolicy->delete($doctorA, $appointment));
            $this->assertFalse($appointmentPolicy->update($doctorB, $appointment));
            $this->assertFalse($appointmentPolicy->delete($doctorB, $appointment));

            // 4. LiveQueuePolicy
            $queueItem = new LiveQueue;
            $queueItem->id = 'q0000001-0000-4000-8000-000000000001';
            $queueItem->branch_id = $branchId;
            $queueItem->doctor_id = $uuidA;

            $this->assertTrue($liveQueuePolicy->update($doctorA, $queueItem));
            $this->assertTrue($liveQueuePolicy->delete($doctorA, $queueItem));
            $this->assertFalse($liveQueuePolicy->update($doctorB, $queueItem));
            $this->assertFalse($liveQueuePolicy->delete($doctorB, $queueItem));
        }
    }

    // =========================================================================
    // OWASP 3: Cross-Doctor HTTP IDOR Protection
    // =========================================================================
    public function test_owasp_03_cross_doctor_http_idor_across_clinical_and_settings_endpoints(): void
    {
        tenancy()->initialize($this->tenantA);

        $patient = Patient::create([
            'name' => 'IDOR Victim Patient',
            'phone' => '01099881122',
            'medical_number' => 'MRN-IDOR-1',
        ]);

        $drug1 = DoctorDrug::create([
            'doctor_id' => $this->doctorA1->id,
            'trade_name' => 'Doctor1 Secret Compound',
            'form' => 'Tablet',
            'strength' => '10mg',
            'default_dosage' => '1 tab daily',
        ]);

        $encounter1 = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'type' => 'walk_in',
            'status' => EncounterStatus::IN_PROGRESS->value,
            'private_notes' => 'Dr1 Private Clinical Note',
            'started_at' => now(),
        ]);

        $appt1 = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->addHour(),
            'type' => 'check_up',
            'status' => AppointmentStatus::BOOKING->value,
        ]);

        $queue1 = LiveQueue::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'queue_no' => 1,
            'status' => LiveQueueStatus::WAITING->value,
            'shift_date' => now()->toDateString(),
            'checked_in_at' => now()->toTimeString(),
        ]);

        ClinicSetting::create([
            'branch_id' => $this->branchA1->id,
            'doctor_id' => $this->doctorA2->id,
            'prescription_template' => ['mode' => 'builtin', 'paper_size' => 'A5', 'primary_color' => '#123456'],
        ]);

        $dr1Token = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $dr2Token = $this->doctorA2->createToken('dr2', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // 1. doctor-drugs cross-doctor IDOR
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/doctor-drugs/{$drug1->id}", ['trade_name' => 'Hijacked'])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->deleteJson("http://{$this->domainA}/api/v1/doctor-drugs/{$drug1->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/doctor-drugs/{$drug1->id}/favorite")
            ->assertStatus(403);

        // 2. encounters/{id} cross-doctor IDOR + private_notes hidden from clinic_owner
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter1->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter1->id}/complete", [])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter1->id}/abandon")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $ownerEncRes = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter1->id}")
            ->assertOk();
        $this->assertArrayNotHasKey('private_notes', $ownerEncRes->json('data'));
        $this->assertStringNotContainsString('Dr1 Private Clinical Note', (string) json_encode($ownerEncRes->json()));

        $this->app['auth']->forgetGuards();
        $dr1EncRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter1->id}")
            ->assertOk();
        $this->assertSame('Dr1 Private Clinical Note', $dr1EncRes->json('data.private_notes'));

        // 3. appointments/{id} cross-doctor IDOR
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/appointments/{$appt1->id}", ['type' => 'follow_up'])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->deleteJson("http://{$this->domainA}/api/v1/appointments/{$appt1->id}")
            ->assertStatus(403);

        // 4. live-queues/{id} cross-doctor IDOR
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/live-queues/{$queue1->id}", ['status' => 'waiting'])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->deleteJson("http://{$this->domainA}/api/v1/live-queues/{$queue1->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/live-queues/reorder", [
                'branch_id' => $this->branchA1->id,
                'ordered_ids' => [$queue1->id],
            ])
            ->assertStatus(403);

        $nextRes = $this->withHeader('Authorization', 'Bearer '.$dr2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/live-queues/next", [
                'branch_id' => $this->branchA1->id,
                'doctor_id' => $this->doctorA1->id,
            ])
            ->assertOk();
        $this->assertNull($nextRes->json('data'));

        // 5. clinic-settings/prescription-template cross-doctor IDOR & cross-branch 422
        $this->app['auth']->forgetGuards();
        $dr1ReadOther = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template?doctor_id={$this->doctorA2->id}")
            ->assertOk();
        $this->assertSame((string) $this->doctorA1->id, (string) $dr1ReadOther->json('data.doctor_id'));
        $this->assertNotSame('#123456', $dr1ReadOther->json('data.primary_color'));

        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template", [
                'mode' => 'builtin',
                'paper_size' => 'A4',
                'primary_color' => '#999999',
                'doctor_id' => (string) $this->doctorA2->id,
            ])
            ->assertOk();

        tenancy()->initialize($this->tenantA);
        $this->assertSame('#123456', ClinicSetting::where('doctor_id', $this->doctorA2->id)->value('prescription_template')['primary_color']);
        $this->assertSame('#999999', ClinicSetting::where('doctor_id', $this->doctorA1->id)->value('prescription_template')['primary_color']);
        tenancy()->end();

        // Owner passing doctorA3 (not assigned to branchA1) -> 422
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template?doctor_id={$this->doctorA3->id}")
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template", [
                'mode' => 'builtin',
                'paper_size' => 'A4',
                'doctor_id' => (string) $this->doctorA3->id,
            ])
            ->assertStatus(422);

        // Owner passing receptionist -> 422
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template?doctor_id={$this->receptionistA->id}")
            ->assertStatus(422);
    }

    // =========================================================================
    // OWASP 4: Server-Side RBAC PHI Masking & Invoice Contract
    // =========================================================================
    public function test_owasp_04_server_side_rbac_phi_masking_and_invoice_contract(): void
    {
        tenancy()->initialize($this->tenantA);

        $patient = Patient::create([
            'name' => 'PHI Audit Patient',
            'phone' => '01012349876',
            'medical_number' => 'MRN-PHI-100',
            'age' => 41,
            'gender' => 'female',
            'blood_group' => 'A+',
            'chronic_diseases' => 'PHI_SECRET_CHRONIC_ASTHMA',
            'allergies' => 'PHI_SECRET_ALLERGY_PENICILLIN',
            'surgeries' => 'PHI_SECRET_SURGERY_APPENDECTOMY',
            'medical_history' => 'PHI_SECRET_MEDICAL_HISTORY',
        ]);

        $appointment = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now(),
            'type' => 'check_up',
            'status' => AppointmentStatus::PENDING_PAYMENT->value,
        ]);

        $encounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_id' => $appointment->id,
            'type' => 'scheduled',
            'status' => EncounterStatus::COMPLETED->value,
            'chief_complaint' => 'PHI_SECRET_CHIEF_COMPLAINT',
            'clinical_examination' => 'PHI_SECRET_CLINICAL_EXAM',
            'diagnosis' => [['code' => 'J45', 'description' => 'PHI_SECRET_DIAGNOSIS']],
            'vitals' => ['temperature' => '38.9', 'blood_pressure' => '145/95'],
            'private_notes' => 'PHI_SECRET_PRIVATE_NOTES',
            'started_at' => now()->subMinutes(20),
            'completed_at' => now(),
        ]);

        $prescription = Prescription::create([
            'encounter_id' => $encounter->id,
            'appointment_id' => $appointment->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'prescription_code' => 'RX-PHI-100',
            'prescription_date' => now()->toDateString(),
            'general_advice' => 'PHI_SECRET_RX_ADVICE',
        ]);
        $prescription->items()->create([
            'drug_name' => 'PHI_SECRET_DRUG_NAME',
            'dosage' => '1 tab daily',
            'sort_order' => 1,
        ]);

        $invoice = app(BillingService::class)->createInvoiceForEncounter($encounter);

        $recToken = $this->receptionistA->createToken('rec', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $drToken = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // 1. Receptionist receives 403 on clinical routes
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/{$patient->id}/history")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/{$patient->id}/medical-profile")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/active")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/quick-start", [
                'branch_id' => $this->branchA1->id,
                'patient_id' => $patient->id,
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}/complete", [])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}/abandon")
            ->assertStatus(403);

        // 2. Receptionist gets 200 on operational endpoints with ZERO clinical PHI
        $forbiddenPhiKeys = [
            'chronic_diseases',
            'allergies',
            'surgeries',
            'medical_history',
            'diagnosis',
            'clinical_examination',
            'vitals',
            'chief_complaint',
            'private_notes',
            'prescription',
        ];
        $forbiddenSentinels = [
            'PHI_SECRET_CHRONIC_ASTHMA',
            'PHI_SECRET_ALLERGY_PENICILLIN',
            'PHI_SECRET_SURGERY_APPENDECTOMY',
            'PHI_SECRET_MEDICAL_HISTORY',
            'PHI_SECRET_CHIEF_COMPLAINT',
            'PHI_SECRET_CLINICAL_EXAM',
            'PHI_SECRET_DIAGNOSIS',
            'PHI_SECRET_PRIVATE_NOTES',
            'PHI_SECRET_RX_ADVICE',
            'PHI_SECRET_DRUG_NAME',
            '145/95',
        ];

        $receptionistGetEndpoints = [
            "http://{$this->domainA}/api/v1/patients",
            "http://{$this->domainA}/api/v1/patients/{$patient->id}",
            "http://{$this->domainA}/api/v1/patients/{$patient->id}/summary",
            "http://{$this->domainA}/api/v1/appointments?branch_id={$this->branchA1->id}",
            "http://{$this->domainA}/api/v1/appointments/{$appointment->id}",
            "http://{$this->domainA}/api/v1/invoices?branch_id={$this->branchA1->id}",
            "http://{$this->domainA}/api/v1/invoices/{$invoice->id}",
            "http://{$this->domainA}/api/v1/invoices/pending?branch_id={$this->branchA1->id}",
        ];

        foreach ($receptionistGetEndpoints as $endpoint) {
            $res = $this->withHeader('Authorization', 'Bearer '.$recToken)
                ->withHeader('X-Branch-ID', $this->branchA1->id)
                ->getJson($endpoint)
                ->assertOk();

            $keys = $this->collectArrayKeysRecursive($res->json());
            foreach ($forbiddenPhiKeys as $phiKey) {
                $this->assertNotContains($phiKey, $keys, "PHI key [{$phiKey}] leaked on {$endpoint}");
            }

            $raw = (string) json_encode($res->json());
            foreach ($forbiddenSentinels as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $raw, "PHI sentinel [{$sentinel}] leaked on {$endpoint}");
            }
        }

        // 3. Assert InvoiceResource preserves ClientSide contract keys on show & pending
        $invoiceShow = $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/invoices/{$invoice->id}")
            ->assertOk();

        $invoiceShow->assertJsonStructure([
            'status',
            'data' => [
                'items' => [['item_name', 'name', 'code', 'unit_price', 'total']],
                'patient' => ['name'],
                'appointment' => ['doctor' => ['name']],
                'encounter' => ['doctor' => ['name']],
            ],
        ]);
        $this->assertSame('CONSULTATION', $invoiceShow->json('data.items.0.code'));

        // 4. Doctor DOES receive clinical PHI on history & medical-profile
        $this->app['auth']->forgetGuards();
        $drHistory = $this->withHeader('Authorization', 'Bearer '.$drToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/{$patient->id}/history")
            ->assertOk();
        $this->assertSame('PHI_SECRET_CHRONIC_ASTHMA', $drHistory->json('data.chronic_diseases'));
        $this->assertSame('PHI_SECRET_ALLERGY_PENICILLIN', $drHistory->json('data.allergies'));

        $drMedProfile = $this->withHeader('Authorization', 'Bearer '.$drToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/{$patient->id}/medical-profile")
            ->assertOk();
        $this->assertSame('PHI_SECRET_MEDICAL_HISTORY', $drMedProfile->json('data.medical_history'));
    }

    // =========================================================================
    // OWASP 5: Broadcasting Channel Authorization
    // =========================================================================
    public function test_owasp_05_broadcasting_channels_authorization(): void
    {
        [$tenantB, $domainB] = $this->createSecondTenant();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        tenancy()->initialize($this->tenantA);
        $dr1Token = $this->doctorA1->createToken('ws-dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $recToken = $this->receptionistA->createToken('ws-rec', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $ownerToken = $this->ownerA->createToken('ws-own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        tenancy()->initialize($tenantB);
        setPermissionsTeamId($tenantB->id);
        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);
        $branchB = Branch::factory()->create();
        $doctorB = User::factory()->create(['email' => "drb@{$domainB}", 'is_active' => true]);
        $doctorB->assignRole('doctor');
        $doctorB->branches()->attach($branchB->id);
        $doctorBToken = $doctorB->createToken('ws-drb', ["tenant:{$tenantB->id}"])->plainTextToken;
        tenancy()->end();

        // 1. Valid assigned users & clinic_owner allowed on branch channels
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-live-queue.{$this->branchA1->id}",
                'socket_id' => '1111.2222',
            ])->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-branch.{$this->branchA1->id}",
                'socket_id' => '1111.2222',
            ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-live-queue.{$this->branchA2->id}",
                'socket_id' => '1111.2222',
            ])->assertOk();

        // 2. Wrong branch denied (403)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-live-queue.{$this->branchA2->id}",
                'socket_id' => '1111.2222',
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-branch.{$this->branchA2->id}",
                'socket_id' => '1111.2222',
            ])->assertStatus(403);

        // 3. Nonexistent branch denied even for clinic_owner (403)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => 'private-live-queue.nonexistent-branch-uuid',
                'socket_id' => '1111.2222',
            ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => 'private-branch.nonexistent-branch-uuid',
                'socket_id' => '1111.2222',
            ])->assertStatus(403);

        // 4. User channel allows own ID, denies wrong user ID
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-App.Models.User.{$this->doctorA1->id}",
                'socket_id' => '1111.2222',
            ])->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-App.Models.User.{$this->doctorA2->id}",
                'socket_id' => '1111.2222',
            ])->assertStatus(403);

        // 5. Cross-tenant user rejected on tenantA broadcasting auth
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$doctorBToken)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-branch.{$this->branchA1->id}",
                'socket_id' => '1111.2222',
            ])->assertStatus(401);

        // 6. Direct channels.php callback assertions for inactive & cross-tenant user inside tenantA
        tenancy()->initialize($this->tenantA);
        $channels = Broadcast::driver('reverb')->getChannels();
        $liveQueueCallback = $channels->get('live-queue.{branchId}');
        $branchCallback = $channels->get('branch.{branchId}');
        $userCallback = $channels->get('App.Models.User.{id}');

        $inactiveOwner = clone $this->ownerA;
        $inactiveOwner->is_active = false;

        $this->assertFalse($liveQueueCallback($inactiveOwner, (string) $this->branchA1->id));
        $this->assertFalse($branchCallback($inactiveOwner, (string) $this->branchA1->id));
        $this->assertFalse($userCallback($inactiveOwner, (string) $inactiveOwner->id));

        $crossTenantUser = clone $this->ownerA;
        $crossTenantUser->tenant_id = $tenantB->id;

        $this->assertFalse($liveQueueCallback($crossTenantUser, (string) $this->branchA1->id));
        $this->assertFalse($branchCallback($crossTenantUser, (string) $this->branchA1->id));
        $this->assertFalse($userCallback($crossTenantUser, (string) $crossTenantUser->id));
        tenancy()->end();

        // 7. Reverb allowed_origins allows clinic subdomains and blocks external/spoofed hosts
        $allowedOrigins = config('reverb.apps.apps.0.allowed_origins', []);
        $this->assertNotContains('*', $allowedOrigins);
        $isOriginAllowed = static function (string $host) use ($allowedOrigins): bool {
            foreach ($allowedOrigins as $pattern) {
                if (Str::is($pattern, $host)) {
                    return true;
                }
            }

            return false;
        };

        $this->assertTrue($isOriginAllowed('localhost'));
        $this->assertTrue($isOriginAllowed('clinic1.localhost'));
        $this->assertTrue($isOriginAllowed('127.0.0.1'));
        $this->assertTrue($isOriginAllowed('my-saas.test'));
        $this->assertTrue($isOriginAllowed('clinic1.my-saas.test'));
        $this->assertTrue($isOriginAllowed('al-noor.my-saas.test'));
        $this->assertFalse($isOriginAllowed('evil.com'));
        $this->assertFalse($isOriginAllowed('evil-my-saas.test'));
        $this->assertFalse($isOriginAllowed('clinic1.my-saas.test.evil.com'));
    }

    // =========================================================================
    // OWASP 6: Login Throttling, Account Deactivation & Logout Revocation
    // =========================================================================
    public function test_owasp_06_login_throttling_account_disable_and_logout_token_revocation(): void
    {
        $superAdmin = $this->createSuperAdmin('throttle-central@my-saas.test');

        RateLimiter::clear('throttle-central@my-saas.test|10.10.10.1');
        RateLimiter::clear('10.10.10.1');
        RateLimiter::clear("throttle-tenant@{$this->domainA}|10.10.10.2");
        RateLimiter::clear('10.10.10.2');

        // 1. Central login throttle: 5 failures -> 401, 6th -> 429
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.1'])
                ->postJson('http://localhost/api/v1/login', [
                    'email' => $superAdmin->email,
                    'password' => 'wrong-pass',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.1'])
            ->postJson('http://localhost/api/v1/login', [
                'email' => $superAdmin->email,
                'password' => 'wrong-pass',
            ])->assertStatus(429);

        // 2. Tenant login throttle: 5 failures -> 401, 6th -> 429
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.2'])
                ->postJson("http://{$this->domainA}/api/v1/login", [
                    'email' => "throttle-tenant@{$this->domainA}",
                    'password' => 'wrong-pass',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.2'])
            ->postJson("http://{$this->domainA}/api/v1/login", [
                'email' => "throttle-tenant@{$this->domainA}",
                'password' => 'wrong-pass',
            ])->assertStatus(429);

        // 3. Deactivating user revokes tokens immediately & returns 403 ACCOUNT_DISABLED on login/API
        tenancy()->initialize($this->tenantA);
        $this->doctorA1->createToken('active-tok', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $this->assertSame(1, $this->doctorA1->tokens()->count());

        $this->doctorA1->update(['is_active' => false]);
        $this->assertSame(0, $this->doctorA1->tokens()->count());

        // Token created while inactive is caught by EnsureUserBelongsToTenant -> 403 ACCOUNT_DISABLED
        $disabledToken = $this->doctorA1->createToken('stale-tok', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$disabledToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_DISABLED');

        $this->app['auth']->forgetGuards();
        $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $this->doctorA1->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_DISABLED');

        // 4. POST /api/v1/logout deletes currentAccessToken() -> reusing returns 401 after forgetGuards()
        tenancy()->initialize($this->tenantA);
        $this->doctorA1->update(['is_active' => true]);
        $logoutToken = $this->doctorA1->createToken('logout-check', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$logoutToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$logoutToken)
            ->postJson("http://{$this->domainA}/api/v1/logout")
            ->assertOk();

        Session::flush();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$logoutToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(401);
    }

    // =========================================================================
    // OWASP 7: PlatformTenantStaffService & UpdateTenantUserRequest Hardening
    // =========================================================================
    public function test_owasp_07_platform_staff_update_rejects_non_clinic_roles_and_audits_activation(): void
    {
        $superAdmin = $this->createSuperAdmin('staff-audit@my-saas.test');
        $superToken = $superAdmin->createToken('platform', ['platform'])->plainTextToken;

        // 1. Reject non-clinic role name ('super_admin') with 422
        $this->withHeader('Authorization', 'Bearer '.$superToken)
            ->putJson("http://localhost/api/v1/platform/tenants/{$this->tenantA->id}/users/{$this->doctorA1->id}", [
                'name' => 'Escalated User',
                'email' => $this->doctorA1->email,
                'roles' => ['super_admin'],
                'branch_ids' => [$this->branchA1->id],
            ])->assertStatus(422);

        // 2. Deactivate user -> revokes tokens & writes deactivate_tenant_user + update_tenant_user audit logs
        tenancy()->initialize($this->tenantA);
        $this->doctorA1->createToken('session-before-disable', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $this->assertSame(1, $this->doctorA1->tokens()->count());
        tenancy()->end();

        $this->withHeader('Authorization', 'Bearer '.$superToken)
            ->putJson("http://localhost/api/v1/platform/tenants/{$this->tenantA->id}/users/{$this->doctorA1->id}", [
                'name' => 'Deactivated Doctor',
                'email' => $this->doctorA1->email,
                'is_active' => false,
                'roles' => ['doctor'],
                'branch_ids' => [$this->branchA1->id],
            ])->assertOk()
            ->assertJsonPath('data.is_active', false);

        tenancy()->initialize($this->tenantA);
        $this->doctorA1->refresh();
        $this->assertFalse((bool) $this->doctorA1->is_active);
        $this->assertSame(0, $this->doctorA1->tokens()->count());
        tenancy()->end();

        $this->assertDatabaseHas('platform_audit_logs', [
            'super_admin_id' => $superAdmin->id,
            'tenant_id' => $this->tenantA->id,
            'action' => 'deactivate_tenant_user',
        ]);

        // 3. Reactivate user -> writes reactivate_tenant_user audit log
        $this->withHeader('Authorization', 'Bearer '.$superToken)
            ->putJson("http://localhost/api/v1/platform/tenants/{$this->tenantA->id}/users/{$this->doctorA1->id}", [
                'name' => 'Reactivated Doctor',
                'email' => $this->doctorA1->email,
                'is_active' => true,
                'roles' => ['doctor'],
                'branch_ids' => [$this->branchA1->id],
            ])->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->assertTrue(PlatformAuditLog::where('super_admin_id', $superAdmin->id)
            ->where('tenant_id', $this->tenantA->id)
            ->where('action', 'reactivate_tenant_user')
            ->exists());
    }

    // =========================================================================
    // OWASP 8: Upload Validation, Atomic Swap, CORS & .htaccess Storage Hardening
    // =========================================================================
    public function test_owasp_08_upload_validation_atomic_swap_cors_and_htaccess_hardening(): void
    {
        tenancy()->initialize($this->tenantA);
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();

        // 1a. Reject SVG disguised as PNG
        $svgAsPng = UploadedFile::fake()->createWithContent(
            'evil.png',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $svgAsPng,
            ])->assertStatus(422);

        // 1b. Reject PDF upload
        $pdfFile = UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $pdfFile,
            ])->assertStatus(422);

        // 1c. Reject genuine GD PNG polyglot containing '<?php'
        $im = imagecreatetruecolor(350, 350);
        ob_start();
        imagepng($im);
        imagedestroy($im);
        $pngBytes = (string) ob_get_clean();
        $polyglotPng = UploadedFile::fake()->createWithContent('polyglot.png', $pngBytes.'<?php system("id"); ?>');

        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $polyglotPng,
            ])->assertStatus(422);

        // 1d. Reject > 2MB upload
        $oversizedPng = UploadedFile::fake()->create('huge.png', 2100, 'image/png');
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $oversizedPng,
            ])->assertStatus(422);

        // 2. Atomic swap deletes old stationery file on replacement
        $img1 = UploadedFile::fake()->image('stationery1.png', 600, 800);
        $res1 = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $img1,
            ])->assertOk();
        $path1 = $res1->json('data.image_path');
        $this->assertTrue(Storage::disk('public_shared')->exists($path1));

        $img2 = UploadedFile::fake()->image('stationery2.png', 600, 800);
        $res2 = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $img2,
            ])->assertOk();
        $path2 = $res2->json('data.image_path');
        $this->assertNotSame($path1, $path2);
        $this->assertFalse(Storage::disk('public_shared')->exists($path1));
        $this->assertTrue(Storage::disk('public_shared')->exists($path2));

        // 3. serveImage() CORS & security headers
        $filename = basename($path2);
        $allowedOriginRes = $this->withHeader('Origin', 'http://clinic-a.my-saas.test:5173')
            ->get("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image/{$filename}")
            ->assertOk();

        $allowedOriginRes->assertHeader('Access-Control-Allow-Origin', 'http://clinic-a.my-saas.test:5173');
        $allowedOriginRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $allowedOriginRes->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $allowedOriginRes->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin');
        $this->assertStringContainsString('Origin', (string) $allowedOriginRes->headers->get('Vary'));

        $untrustedOriginRes = $this->withHeader('Origin', 'https://evil.attacker')
            ->get("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image/{$filename}")
            ->assertOk();

        $untrustedOriginRes->assertHeaderMissing('Access-Control-Allow-Origin');
        $untrustedOriginRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $untrustedOriginRes->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $untrustedOriginRes->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringContainsString('Origin', (string) $untrustedOriginRes->headers->get('Vary'));

        // 4. Verify .htaccess hardening exists in public storage & tenants storage
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $publicHtaccess = storage_path('app/public/.htaccess');
        $tenantsHtaccess = storage_path('app/public/tenants/.htaccess');

        $this->assertFileExists($publicHtaccess);
        $this->assertFileExists($tenantsHtaccess);

        foreach ([$publicHtaccess, $tenantsHtaccess] as $htaccessPath) {
            $contents = (string) file_get_contents($htaccessPath);
            $this->assertStringContainsString('php_flag engine off', $contents);
            $this->assertStringContainsString('Options -ExecCGI -Indexes', $contents);
            $this->assertStringContainsString('.svg', $contents);
            $this->assertStringContainsString('.php', $contents);
            $this->assertStringContainsString('nosniff', $contents);
        }
    }

    // =========================================================================
    // OWASP 9: SqlLikeSanitizer Blocks Wildcard Dumps Across Search Endpoints
    // =========================================================================
    public function test_owasp_09_sql_like_sanitizer_blocks_wildcard_dumps_across_endpoints(): void
    {
        $this->assertSame('a\%b\_c\\\\d', SqlLikeSanitizer::escape('a%b_c\\d'));

        $superAdmin = $this->createSuperAdmin('like-super@my-saas.test');
        $superToken = $superAdmin->createToken('platform', ['platform'])->plainTextToken;

        tenancy()->initialize($this->tenantA);
        $patient = Patient::create([
            'name' => 'Wildcard Safe Patient',
            'phone' => '01044445555',
            'medical_number' => 'MRN-WILD-1',
        ]);
        DoctorDrug::create([
            'doctor_id' => $this->doctorA1->id,
            'trade_name' => 'Regular Aspirin',
            'form' => 'Tablet',
            'strength' => '100mg',
        ]);
        DoctorDrug::create([
            'doctor_id' => $this->doctorA1->id,
            'trade_name' => '100% Pure Saline',
            'form' => 'Solution',
            'strength' => '0.9%',
        ]);
        Invoice::create([
            'invoice_number' => 'INV-WILD-001',
            'patient_id' => $patient->id,
            'branch_id' => $this->branchA1->id,
            'subtotal' => 250.00,
            'discount' => 0.00,
            'total' => 250.00,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        $dr1Token = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // 1. patients/search?q=% and q=_
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/search?q=%")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/search?q=_")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 2. doctor-drugs/search?query=% and query=_
        $drugWildcardRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/doctor-drugs/search?query=%25")
            ->assertOk();
        $namesPct = collect($drugWildcardRes->json('data'))->pluck('trade_name')->all();
        $this->assertContains('100% Pure Saline', $namesPct);
        $this->assertNotContains('Regular Aspirin', $namesPct);

        $drugUnderscoreRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/doctor-drugs/search?query=_")
            ->assertOk();
        $this->assertCount(0, $drugUnderscoreRes->json('data'));

        // 3. invoices?search=% and search=_
        $invWildcardRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/invoices?branch_id={$this->branchA1->id}&search=%25")
            ->assertOk();
        $this->assertCount(0, $invWildcardRes->json('data.data'));

        $invUnderscoreRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/invoices?branch_id={$this->branchA1->id}&search=_")
            ->assertOk();
        $this->assertCount(0, $invUnderscoreRes->json('data.data'));

        // 4. platform/tenants?search=% and search=_
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$superToken)
            ->getJson('http://localhost/api/v1/platform/tenants?search=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('Authorization', 'Bearer '.$superToken)
            ->getJson('http://localhost/api/v1/platform/tenants?search=_')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // =========================================================================
    // OWASP 10: Bounded Inputs, Accept-Language/Vary & SQL Error Redaction
    // =========================================================================
    public function test_owasp_10_bounded_inputs_locale_negotiation_and_sql_error_redaction(): void
    {
        tenancy()->initialize($this->tenantA);
        $patient = Patient::create([
            'name' => 'Bounds Patient',
            'phone' => '01077778888',
            'medical_number' => 'MRN-BND-1',
        ]);
        $encounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'type' => 'walk_in',
            'status' => EncounterStatus::IN_PROGRESS->value,
            'started_at' => now(),
        ]);
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();

        // 1a. vitals-config > 40 enabled_keys -> 422
        $tooManyKeys = array_map(fn (int $i) => "vital_key_{$i}", range(1, 41));
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/vitals-config", [
                'enabled_keys' => $tooManyKeys,
            ])->assertStatus(422);

        // 1b. vitals-config > 50 fields array limit -> 422
        $tooManyFields = array_map(fn (int $i) => [
            'key' => "extra_field_{$i}",
            'label' => "Field {$i}",
        ], range(1, 51));
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/vitals-config", [
                'fields' => $tooManyFields,
            ])->assertStatus(422);

        // 1c. vitals-config > 64KB JSON (within array max counts) -> 422
        $largeEnabledKeys = array_map(fn (int $i) => str_pad("enabled_{$i}", 100, 'e'), range(1, 40));
        $largeValidFields = array_map(fn (int $i) => [
            'key' => str_pad("fld_{$i}", 100, 'k'),
            'label' => str_repeat('A', 255),
            'label_en' => str_repeat('B', 255),
            'unit' => str_repeat('U', 50),
            'type' => str_repeat('T', 50),
            'is_enabled' => true,
            'show_in_prescription' => true,
            'is_custom' => true,
        ], range(1, 50));
        $largeCustomVitals = array_map(fn (int $i) => [
            'key' => str_pad("cv_{$i}", 100, 'c'),
            'label' => str_repeat('D', 255),
            'label_en' => str_repeat('E', 255),
            'unit' => str_repeat('V', 50),
            'placeholder' => str_repeat('P', 255),
        ], range(1, 25));
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/vitals-config", [
                'enabled_keys' => $largeEnabledKeys,
                'fields' => $largeValidFields,
                'custom_vitals' => $largeCustomVitals,
            ])->assertStatus(422);

        // 1c. prescription-template > 40 freeform elements -> 422
        $tooManyElements = array_map(fn (int $i) => ['id' => "el_{$i}", 'x' => $i, 'y' => $i], range(1, 41));
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template", [
                'mode' => 'letterhead',
                'paper_size' => 'A4',
                'freeform_layout' => [
                    'A4' => ['elements' => $tooManyElements],
                ],
            ])->assertStatus(422);

        // 1d. prescription-template > 128KB JSON -> 422
        $hugeFreeform = [
            'A4' => [
                'elements' => [
                    ['id' => 'huge_blob', 'text' => str_repeat('Z', 135000)],
                ],
            ],
        ];
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template", [
                'mode' => 'letterhead',
                'paper_size' => 'A4',
                'freeform_layout' => $hugeFreeform,
            ])->assertStatus(422);

        // 1e. completeEncounter > 30 services -> 422
        $tooManyServices = array_map(fn () => [
            'service_id' => (string) $this->consultationService->id,
            'quantity' => 1,
        ], range(1, 31));
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}/complete", [
                'services' => $tooManyServices,
            ])->assertStatus(422);

        // 2. SetApiLocale: en-US -> 'en', ../../etc/passwd -> 'ar', preserves Vary: Origin
        $enRes = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('Accept-Language', 'en-US,en;q=0.8')
            ->patchJson("http://{$this->domainA}/api/v1/profile/locale", [])
            ->assertStatus(422);
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('The provided data failed validation or is incomplete.', $enRes->json('message'));
        $this->assertStringContainsString('Accept-Language', (string) $enRes->headers->get('Vary'));

        $traversalRes = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('Accept-Language', '../../etc/passwd')
            ->patchJson("http://{$this->domainA}/api/v1/profile/locale", [])
            ->assertStatus(422);
        $this->assertSame('ar', app()->getLocale());
        $this->assertSame('بيانات الإدخال غير صالحة أو غير مكتملة.', $traversalRes->json('message'));
        $this->assertStringContainsString('Accept-Language', (string) $traversalRes->headers->get('Vary'));

        // Preserve Vary: Origin alongside Accept-Language on CORS endpoint
        $img = UploadedFile::fake()->image('vary-check.png', 400, 400);
        $upRes = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", [
                'image' => $img,
            ])->assertOk();
        $fname = basename($upRes->json('data.image_path'));

        $varyRes = $this->withHeader('Origin', 'http://clinic-a.my-saas.test:5173')
            ->withHeader('Accept-Language', 'en-US')
            ->get("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image/{$fname}")
            ->assertOk();
        $varyHeader = (string) $varyRes->headers->get('Vary');
        $this->assertStringContainsString('Origin', $varyHeader);
        $this->assertStringContainsString('Accept-Language', $varyHeader);

        // 3. API SQL error redaction (500 JSON hides SQL query & bindings even under debug=true and debug=false)
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        Route::middleware('api')->get('/api/v1/_audit-sql-redaction-probe', function (): void {
            throw new QueryException(
                'mysql',
                'SELECT * FROM secret_internal_table WHERE token = ?',
                ['SENSITIVE_SQL_BINDING_98765'],
                new PDOException('SQLSTATE[42S02]: Base table or view not found')
            );
        });

        foreach ([true, false] as $debugMode) {
            config(['app.debug' => $debugMode]);
            $errRes = $this->getJson('http://localhost/api/v1/_audit-sql-redaction-probe')
                ->assertStatus(500)
                ->assertJsonPath('error_code', 'INTERNAL_SERVER_ERROR');

            $body = (string) $errRes->getContent();
            $this->assertStringNotContainsString('secret_internal_table', $body);
            $this->assertStringNotContainsString('SENSITIVE_SQL_BINDING_98765', $body);
            $this->assertStringNotContainsString('SELECT * FROM', $body);
        }
    }

    // =========================================================================
    // OWASP 11 & 12: One-Time Free Follow-Up & Billing Tampering Protections
    // =========================================================================
    public function test_owasp_11_12_followup_billing_eligibility_discount_capping_and_negative_rejection(): void
    {
        tenancy()->initialize($this->tenantA);
        $billingService = app(BillingService::class);

        $patient = Patient::create([
            'name' => 'Billing Integrity Patient',
            'phone' => '01066667777',
            'medical_number' => 'MRN-BILL-INT-1',
        ]);

        // Paid base regular visit 4 days ago (within 14d window)
        $baseAppt = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->subDays(4),
            'type' => 'check_up',
            'status' => AppointmentStatus::COMPLETED->value,
        ]);
        $baseEncounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_id' => $baseAppt->id,
            'type' => 'scheduled',
            'status' => EncounterStatus::COMPLETED->value,
            'started_at' => now()->subDays(4),
            'completed_at' => now()->subDays(4),
        ]);
        $baseInvoice = Invoice::create([
            'invoice_number' => 'INV-BASE-PAID-100',
            'encounter_id' => $baseEncounter->id,
            'appointment_id' => $baseAppt->id,
            'patient_id' => $patient->id,
            'branch_id' => $this->branchA1->id,
            'subtotal' => 250.00,
            'discount' => 0.00,
            'total' => 250.00,
            'payment_status' => PaymentStatus::PAID->value,
            'paid_at' => now()->subDays(4),
        ]);
        $baseInvoice->forceFill(['created_at' => now()->subDays(4)])->save();

        // Discounted 0.00 regular/extra invoice MUST NOT consume the patient's eligible free follow_up
        $discountedRegularEncounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'type' => 'walk_in',
            'status' => EncounterStatus::COMPLETED->value,
            'started_at' => now()->subDays(2),
            'completed_at' => now()->subDays(2),
        ]);
        $discountedInvoice = $billingService->createInvoiceForEncounter(
            $discountedRegularEncounter,
            [['service_id' => $this->consultationService->id, 'quantity' => 1]],
            250.00
        );
        $discountedInvoice->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->assertSame(0.0, (float) $discountedInvoice->total);

        // 1st follow_up within 14d window -> still FREE (0.00) & immediately PAID
        $followUp1 = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now(),
            'type' => 'follow_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);
        $invoiceFu1 = $billingService->createInvoiceForAppointment($followUp1);
        $this->assertSame(0.0, (float) $invoiceFu1->total);
        $this->assertSame(PaymentStatus::PAID->value, $invoiceFu1->payment_status->value ?? $invoiceFu1->payment_status);
        $this->assertNotNull($invoiceFu1->paid_at);

        // 2nd follow_up on same paid visit -> full fee (250.00) & UNPAID
        $followUp2 = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->addHour(),
            'type' => 'follow_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);
        $invoiceFu2 = $billingService->createInvoiceForAppointment($followUp2);
        $this->assertSame(250.0, (float) $invoiceFu2->total);
        $this->assertSame(PaymentStatus::UNPAID->value, $invoiceFu2->payment_status->value ?? $invoiceFu2->payment_status);

        // Patient whose paid visit was outside 14d window (20 days ago) -> full fee (250.00)
        $expiredPatient = Patient::create([
            'name' => 'Expired Window Patient',
            'phone' => '01088889999',
            'medical_number' => 'MRN-EXP-1',
        ]);
        $oldAppt = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $expiredPatient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->subDays(20),
            'type' => 'check_up',
            'status' => AppointmentStatus::COMPLETED->value,
        ]);
        $oldInvoice = Invoice::create([
            'invoice_number' => 'INV-OLD-PAID-200',
            'appointment_id' => $oldAppt->id,
            'patient_id' => $expiredPatient->id,
            'branch_id' => $this->branchA1->id,
            'subtotal' => 250.00,
            'discount' => 0.00,
            'total' => 250.00,
            'payment_status' => PaymentStatus::PAID->value,
            'paid_at' => now()->subDays(20),
        ]);
        $oldInvoice->forceFill(['created_at' => now()->subDays(20)])->save();

        $expiredFu = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $expiredPatient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now(),
            'type' => 'follow_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);
        $expiredFuInvoice = $billingService->createInvoiceForAppointment($expiredFu);
        $this->assertSame(250.0, (float) $expiredFuInvoice->total);
        $this->assertSame(PaymentStatus::UNPAID->value, $expiredFuInvoice->payment_status->value ?? $expiredFuInvoice->payment_status);

        // Discount > subtotal capped at subtotal (total >= 0) on encounter completion
        $capEncounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $expiredPatient->id,
            'doctor_id' => $this->doctorA1->id,
            'type' => 'walk_in',
            'status' => EncounterStatus::IN_PROGRESS->value,
            'started_at' => now(),
        ]);

        $dr1Token = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $recToken = $this->receptionistA->createToken('rec', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $capRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$capEncounter->id}/complete", [
                'services' => [['service_id' => $this->consultationService->id, 'quantity' => 1]],
                'discount' => 5000.00,
            ])->assertOk();

        $this->assertSame(250.0, (float) $capRes->json('data.invoice.subtotal'));
        $this->assertSame(250.0, (float) $capRes->json('data.invoice.discount'));
        $this->assertSame(0.0, (float) $capRes->json('data.invoice.total'));
        $this->assertGreaterThanOrEqual(0.0, (float) $capRes->json('data.invoice.total'));

        // Negative quantity / negative payment rejected with 422
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/invoices/{$invoiceFu2->id}/items", [
                'service_id' => $this->consultationService->id,
                'quantity' => -2,
            ])->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/invoices/{$invoiceFu2->id}/pay", [
                'payments' => [
                    ['method' => 'cash', 'amount' => -50],
                ],
            ])->assertStatus(422);
    }

    // =========================================================================
    // OWASP 13: Stateful Cookie CSRF Enforcement, Token TTL, & Session Cleanup
    // =========================================================================
    public function test_owasp_13_csrf_enforced_without_api_exemptions_and_login_rejection_invalidates_session(): void
    {
        // 1. Sanctum token expiration hardened (480 minutes) and dynamic subdomain wildcard configured
        $this->assertSame(480, config('sanctum.expiration'));
        $this->assertContains('*.my-saas.test:5173', config('sanctum.stateful'));

        // 2. Verify PreventRequestForgery enforces CSRF on /api/v1/* (no api/* exceptions remain)
        $this->assertSame([], $this->app->make(PreventRequestForgery::class)->getExcludedPaths());

        $csrfProbeMiddleware = new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };

        $sessionStore = $this->app['session']->driver();
        $sessionStore->start();
        $sessionStore->regenerateToken();
        $validCsrfToken = $sessionStore->token();

        $unsafePost = Request::create("http://{$this->domainA}/api/v1/patients", 'POST', ['name' => 'NoCsrf']);
        $unsafePost->setLaravelSession($sessionStore);

        $csrfBlocked = false;
        try {
            $csrfProbeMiddleware->handle($unsafePost, fn () => response('ok'));
        } catch (TokenMismatchException) {
            $csrfBlocked = true;
        }
        $this->assertTrue($csrfBlocked, 'POST /api/v1/* must reject missing CSRF tokens.');

        $safePost = Request::create(
            "http://{$this->domainA}/api/v1/patients",
            'POST',
            ['name' => 'ValidCsrf'],
            [],
            [],
            ['HTTP_X_CSRF_TOKEN' => $validCsrfToken]
        );
        $safePost->setLaravelSession($sessionStore);
        $this->assertSame('ok', $csrfProbeMiddleware->handle($safePost, fn () => response('ok'))->getContent());

        // 3. Staff without branches attempting login receives 403 AND session is invalidated + CSRF rotated
        tenancy()->initialize($this->tenantA);
        $branchlessDoctor = User::factory()->create([
            'email' => "branchless@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);
        $branchlessDoctor->assignRole('doctor');
        tenancy()->end();

        $this->withSession(['pre_login_marker' => 'stale']);
        $oldCsrf = Session::token();

        $this->app['auth']->forgetGuards();
        $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $branchlessDoctor->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(403);

        $this->assertGuest('web');
        $this->assertNull(Session::get('pre_login_marker'));
        $this->assertNotSame($oldCsrf, Session::token());
    }
}
