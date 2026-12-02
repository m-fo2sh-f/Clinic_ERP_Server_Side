<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CentralDrug;
use App\Models\ClinicSetting;
use App\Models\DoctorDrug;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Clinic\Billing\BillingService;
use App\Services\Clinic\Settings\ClinicSettingsResolverService;
use App\Support\SqlLikeSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecurityHardeningVerificationTest extends TestCase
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

    protected User $receptionistA;

    protected Service $consultationService;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public_shared');

        $suffixA = Str::lower(Str::random(6));
        $this->domainA = "clinic-a-{$suffixA}.my-saas.test";

        $this->tenantA = Tenant::create([
            'id' => "sec-a-{$suffixA}",
            'is_active' => true,
            'data' => ['clinic_name' => 'Clinic Alpha'],
        ]);
        $this->tenantA->domains()->create(['domain' => $this->domainA]);
        $this->createdTenants[] = $this->tenantA;

        tenancy()->initialize($this->tenantA);
        setPermissionsTeamId($this->tenantA->id);

        foreach (['clinic_owner', 'doctor', 'receptionist'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $this->branchA1 = Branch::factory()->create(['name' => 'Branch A1']);
        $this->branchA2 = Branch::factory()->create(['name' => 'Branch A2']);

        $this->ownerA = User::factory()->create([
            'email' => "owner@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);
        $this->ownerA->assignRole('clinic_owner');
        $this->ownerA->branches()->attach([$this->branchA1->id, $this->branchA2->id]);

        $this->doctorA1 = User::factory()->create([
            'email' => "dr1@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);
        $this->doctorA1->assignRole('doctor');
        $this->doctorA1->branches()->attach($this->branchA1->id);

        $this->doctorA2 = User::factory()->create([
            'email' => "dr2@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);
        $this->doctorA2->assignRole('doctor');
        $this->doctorA2->branches()->attach($this->branchA2->id);

        $this->receptionistA = User::factory()->create([
            'email' => "rec@{$this->domainA}",
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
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

    public function test_prevent_access_from_tenant_domains_blocks_platform_routes_and_allows_central(): void
    {
        // Central platform super admin route on tenant domain must be blocked BEFORE auth (404)
        $this->postJson("http://{$this->domainA}/api/v1/platform/tenants", [])
            ->assertStatus(404);

        // Unregistered subdomain of a central domain must also be blocked BEFORE auth (404)
        $this->postJson('http://rogue.my-saas.test/api/v1/platform/tenants', [])
            ->assertStatus(404);

        // Central domain reaches auth middleware (401 unauthenticated, not 404)
        $this->getJson('http://localhost/api/v1/platform/tenants')
            ->assertStatus(401);
    }

    public function test_central_drug_is_read_only_in_tenant_context(): void
    {
        $drug = CentralDrug::firstOrCreate(
            ['trade_name' => 'Panadol Extra Test'],
            ['active_ingredient' => 'Paracetamol', 'form' => 'Tablet', 'strength' => '500mg']
        );

        $this->assertNotNull($drug->id);

        tenancy()->initialize($this->tenantA);

        $this->expectException(RuntimeException::class);
        CentralDrug::create([
            'trade_name' => 'Injected Drug',
            'active_ingredient' => 'Exploit',
            'form' => 'Tablet',
            'strength' => '1mg',
        ]);
    }

    public function test_sanctum_token_abilities_enforce_tenant_and_platform_isolation(): void
    {
        $suffixB = Str::lower(Str::random(6));
        $domainB = "clinic-b-{$suffixB}.my-saas.test";
        $tenantB = Tenant::create([
            'id' => "sec-b-{$suffixB}",
            'is_active' => true,
            'data' => ['clinic_name' => 'Clinic Beta'],
        ]);
        $tenantB->domains()->create(['domain' => $domainB]);
        $this->createdTenants[] = $tenantB;

        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'super@my-saas.test',
            'password' => Hash::make('AdminPass123!'),
            'is_active' => true,
        ]);
        $superAdmin->is_super_admin = true;
        $superAdmin->save();

        // Central login authenticates via HttpOnly web session cookie ONLY (no Bearer token leaked in JSON)
        $platformLogin = $this->postJson('http://localhost/api/v1/login', [
            'email' => 'super@my-saas.test',
            'password' => 'AdminPass123!',
        ])->assertOk();

        $platformLogin->assertJsonMissingPath('token');
        $this->assertSame(0, $superAdmin->tokens()->count());
        $this->assertSame(480, config('sanctum.expiration'));
        $platformToken = $superAdmin->createToken('platform-check', ['platform'])->plainTextToken;

        // Tenant login authenticates via HttpOnly web session cookie ONLY (no Bearer token leaked in JSON)
        $this->app['auth']->forgetGuards();
        $tenantLogin = $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $this->doctorA1->email,
            'password' => 'SecretPass123!',
        ])->assertOk();

        $tenantLogin->assertJsonMissingPath('token');

        tenancy()->initialize($this->tenantA);
        $this->assertSame(0, $this->doctorA1->tokens()->count());
        $tenantToken = $this->doctorA1->createToken('tenant-check', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // Clear PHPUnit shared web session/guards so Bearer token abilities are tested directly without session shadowing
        Session::flush();
        $this->app['auth']->forgetGuards();

        // Tenant token must NOT access platform admin endpoints (401/403 blocked; central token with tenant ability -> 403)
        $this->withHeader('Authorization', 'Bearer '.$tenantToken)
            ->getJson('http://localhost/api/v1/platform/tenants')
            ->assertStatus(401);

        $tenantScopedCentralToken = $superAdmin->createToken('mis-scoped', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tenantScopedCentralToken)
            ->getJson('http://localhost/api/v1/platform/tenants')
            ->assertStatus(403);

        // Tenant A token must NOT access Tenant B endpoints (401 in Tenant B's isolated DB)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tenantToken)
            ->getJson("http://{$domainB}/api/v1/me")
            ->assertStatus(401);

        // Platform token must NOT access Tenant A endpoints (401 in Tenant A's isolated DB)
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(401);

        // Even if a token inside Tenant A DB holds ['platform'] or another tenant's ability, EnsureUserBelongsToTenant rejects it (403)
        tenancy()->initialize($this->tenantA);
        $platformAbilityInTenantToken = $this->doctorA1->createToken('bad-platform', ['platform'])->plainTextToken;
        $wrongTenantAbilityToken = $this->doctorA1->createToken('bad-tenant', ["tenant:{$tenantB->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$platformAbilityInTenantToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_ACCESS_DENIED');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$wrongTenantAbilityToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_ACCESS_DENIED');
    }

    public function test_inactive_user_and_suspended_tenant_revocation_and_blocking(): void
    {
        // 1. UserObserver revokes Sanctum tokens when is_active turns false
        tenancy()->initialize($this->tenantA);
        $this->doctorA1->createToken('test-session', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $this->assertSame(1, $this->doctorA1->tokens()->count());

        $this->doctorA1->update(['is_active' => false]);
        $this->assertSame(0, $this->doctorA1->tokens()->count());

        // Reactivate user then check suspended tenant blocks access and login
        $this->doctorA1->update(['is_active' => true]);
        $freshToken = $this->doctorA1->createToken('test-session-2', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->tenantA->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$freshToken)
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_SUSPENDED');

        $this->app['auth']->forgetGuards();
        $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => $this->doctorA1->email,
            'password' => 'SecretPass123!',
        ])->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');

        $this->tenantA->update(['is_active' => true]);

        // 2. Central EnsureUserIsActive blocks disabled central users
        $disabledCentral = User::create([
            'name' => 'Disabled Admin',
            'email' => 'disabled-admin@my-saas.test',
            'password' => Hash::make('SecretPass123!'),
            'is_active' => false,
        ]);
        $disabledCentral->is_super_admin = true;
        $disabledCentral->save();
        $centralToken = $disabledCentral->createToken('platform-token', ['platform'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$centralToken)
            ->getJson('http://localhost/api/v1/platform/tenants')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_DISABLED');
    }

    public function test_login_rate_limiter_blocks_after_five_attempts(): void
    {
        RateLimiter::clear('throttle-check@'.$this->domainA.'|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("http://{$this->domainA}/api/v1/login", [
                'email' => 'throttle-check@'.$this->domainA,
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson("http://{$this->domainA}/api/v1/login", [
            'email' => 'throttle-check@'.$this->domainA,
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_policies_enforce_doctor_ownership_and_branch_isolation(): void
    {
        tenancy()->initialize($this->tenantA);
        $this->doctorA2->branches()->syncWithoutDetaching([$this->branchA1->id]);

        $patient = Patient::create([
            'name' => 'Policy Patient',
            'phone' => '01099887766',
            'medical_number' => 'MRN-POL-1',
            'age' => 33,
            'gender' => 'male',
            'chronic_diseases' => 'Diabetes Type 2',
        ]);

        $encounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'type' => 'walk_in',
            'status' => EncounterStatus::IN_PROGRESS->value,
            'private_notes' => 'Confidential Doctor 1 Notes',
            'chief_complaint' => 'Chest pain',
            'started_at' => now(),
        ]);

        $doctor2Token = $this->doctorA2->createToken('dr2', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $recToken = $this->receptionistA->createToken('rec', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // Another doctor in the SAME branch cannot view/complete/abandon doctor1's encounter
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$doctor2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$doctor2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}/complete", [])
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$doctor2Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}/abandon")
            ->assertStatus(403);

        // Clinic owner can view encounter, but private_notes are hidden from non-author owner
        $this->app['auth']->forgetGuards();
        $ownerShow = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/encounters/{$encounter->id}")
            ->assertOk();
        $this->assertNull($ownerShow->json('data.private_notes'));

        // Receptionist cannot access patient medical history or delete patient
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/{$patient->id}/medical-profile")
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->deleteJson("http://{$this->domainA}/api/v1/patients/{$patient->id}")
            ->assertStatus(403);
    }

    public function test_branch_context_rejects_mismatched_headers_and_missing_branches(): void
    {
        tenancy()->initialize($this->tenantA);
        $doctor1Token = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // Header branch A1 + query branch A2 mismatch must abort 403
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$doctor1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/appointments?branch_id={$this->branchA2->id}")
            ->assertStatus(403);

        // Nonexistent branch returns 404 even for clinic_owner
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', 'nonexistent-branch-uuid')
            ->getJson("http://{$this->domainA}/api/v1/invoices?branch_id=nonexistent-branch-uuid")
            ->assertStatus(404);
    }

    public function test_clinic_settings_resolver_validates_target_doctor_and_branch_membership(): void
    {
        tenancy()->initialize($this->tenantA);
        $resolver = app(ClinicSettingsResolverService::class);

        // Valid doctor in branchA1 works
        $resolved = $resolver->resolveTargetDoctorId($this->ownerA, (string) $this->doctorA1->id, (string) $this->branchA1->id);
        $this->assertSame((string) $this->doctorA1->id, $resolved);

        // Doctor A2 does NOT belong to branchA1 -> HTTP 422
        try {
            $resolver->resolveTargetDoctorId($this->ownerA, (string) $this->doctorA2->id, (string) $this->branchA1->id);
            $this->fail('Expected 422 for doctor not belonging to branch.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        tenancy()->end();
    }

    public function test_invoice_and_appointment_resources_strip_phi_and_preserve_contract(): void
    {
        tenancy()->initialize($this->tenantA);

        $patient = Patient::create([
            'name' => 'Billing PHI Patient',
            'phone' => '01011223344',
            'medical_number' => 'MRN-BILL-1',
            'age' => 45,
            'gender' => 'female',
            'blood_group' => 'O+',
            'chronic_diseases' => 'SECRET_HYPERTENSION',
            'allergies' => 'SECRET_PENICILLIN',
            'surgeries' => 'SECRET_APPENDECTOMY',
            'medical_history' => 'SECRET_HISTORY',
        ]);

        $appointment = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now(),
            'type' => 'check_up',
            'status' => AppointmentStatus::PENDING_PAYMENT->value,
            'chief_complaint' => 'SECRET_COMPLAINT',
        ]);

        $encounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_id' => $appointment->id,
            'type' => 'scheduled',
            'status' => EncounterStatus::COMPLETED->value,
            'chief_complaint' => 'SECRET_COMPLAINT',
            'clinical_examination' => 'SECRET_EXAM',
            'diagnosis' => [['code' => 'I10', 'description' => 'SECRET_DIAGNOSIS']],
            'private_notes' => 'SECRET_PRIVATE_NOTES',
            'started_at' => now()->subMinutes(15),
            'completed_at' => now(),
        ]);

        $invoice = app(BillingService::class)->createInvoiceForEncounter($encounter);

        $recToken = $this->receptionistA->createToken('rec', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // Receptionist fetching invoice sees exact required billing keys, ZERO PHI
        $this->app['auth']->forgetGuards();
        $res = $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/invoices/{$invoice->id}")
            ->assertOk();

        $res->assertJsonStructure([
            'status',
            'data' => [
                'id',
                'invoice_number',
                'encounter_id',
                'appointment_id',
                'patient_id',
                'branch_id',
                'subtotal',
                'discount',
                'total',
                'payment_status',
                'paid_at',
                'items' => [['id', 'invoice_id', 'service_id', 'item_name', 'name', 'code', 'unit_price', 'quantity', 'total']],
                'payments',
                'patient' => ['id', 'medical_number', 'name', 'phone', 'age', 'gender', 'blood_group'],
                'appointment' => ['id', 'branch_id', 'doctor_id', 'appointment_time', 'type', 'status', 'doctor' => ['id', 'name']],
                'encounter' => ['id', 'branch_id', 'doctor_id', 'appointment_id', 'type', 'status', 'doctor' => ['id', 'name']],
                'branch' => ['id', 'name'],
            ],
        ]);

        $payload = json_encode($res->json('data'));
        $this->assertStringNotContainsString('SECRET_HYPERTENSION', $payload);
        $this->assertStringNotContainsString('SECRET_PENICILLIN', $payload);
        $this->assertStringNotContainsString('SECRET_DIAGNOSIS', $payload);
        $this->assertStringNotContainsString('SECRET_PRIVATE_NOTES', $payload);
        $this->assertStringNotContainsString('SECRET_COMPLAINT', $payload);

        // Receptionist viewing appointments does not see chief_complaint
        $apptRes = $this->withHeader('Authorization', 'Bearer '.$recToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/appointments/{$appointment->id}")
            ->assertOk();

        $this->assertArrayNotHasKey('chief_complaint', $apptRes->json('data'));
    }

    public function test_broadcasting_channels_reject_unauthorized_branch_and_wrong_user_id(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        tenancy()->initialize($this->tenantA);
        $dr1Token = $this->doctorA1->createToken('ws', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();

        // Authorized branch A1 succeeds, unauthorized branch A2 fails
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-branch.{$this->branchA1->id}",
                'socket_id' => '1234.5678',
            ])->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-branch.{$this->branchA2->id}",
                'socket_id' => '1234.5678',
            ])->assertStatus(403);

        // User private channel strictly forbids another user's ID
        $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->postJson("http://{$this->domainA}/api/v1/broadcasting/auth", [
                'channel_name' => "private-App.Models.User.{$this->doctorA2->id}",
                'socket_id' => '1234.5678',
            ])->assertStatus(403);
    }

    public function test_sql_like_sanitizer_escapes_wildcards_in_search_endpoints(): void
    {
        $this->assertSame('100\% \_ test\\\\x', SqlLikeSanitizer::escape('100% _ test\\x'));

        tenancy()->initialize($this->tenantA);
        Patient::create([
            'name' => 'Alpha Patient',
            'phone' => '01055551111',
            'medical_number' => 'MRN-ALPHA-1',
        ]);
        DoctorDrug::create([
            'doctor_id' => $this->doctorA1->id,
            'trade_name' => '100% Exact Med',
            'active_ingredient' => 'None',
            'form' => 'Tablet',
            'strength' => '10mg',
        ]);
        DoctorDrug::create([
            'doctor_id' => $this->doctorA1->id,
            'trade_name' => 'Normal Med',
            'active_ingredient' => 'None',
            'form' => 'Tablet',
            'strength' => '10mg',
        ]);

        $dr1Token = $this->doctorA1->createToken('dr1', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        // Searching '%' must NOT dump every patient as wildcard match
        $this->app['auth']->forgetGuards();
        $patientRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/patients/search?q=%")
            ->assertOk();
        $this->assertCount(0, $patientRes->json('data'));

        // Searching '100%' matches only literal '100% Exact Med', not 'Normal Med'
        $drugRes = $this->withHeader('Authorization', 'Bearer '.$dr1Token)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->getJson("http://{$this->domainA}/api/v1/doctor-drugs/search?query=100%25")
            ->assertOk();
        $names = collect($drugRes->json('data'))->pluck('trade_name')->all();
        $this->assertContains('100% Exact Med', $names);
        $this->assertNotContains('Normal Med', $names);
    }

    public function test_atomic_image_upload_payload_bounds_and_locale_validation(): void
    {
        tenancy()->initialize($this->tenantA);
        $ownerToken = $this->ownerA->createToken('own', ["tenant:{$this->tenantA->id}"])->plainTextToken;
        tenancy()->end();

        $this->app['auth']->forgetGuards();

        // 1. Atomic image upload swaps clean new file and purges older image
        $img1 = UploadedFile::fake()->image('bg1.png', 800, 1100);
        $res1 = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", ['image' => $img1])
            ->assertOk();
        $path1 = $res1->json('data.image_path');
        $this->assertTrue(Storage::disk('public_shared')->exists($path1));

        $img2 = UploadedFile::fake()->image('bg2.png', 800, 1100);
        $res2 = $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->postJson("http://{$this->domainA}/api/v1/clinic-settings/prescription-template/image", ['image' => $img2])
            ->assertOk();
        $path2 = $res2->json('data.image_path');
        $this->assertNotSame($path1, $path2);
        $this->assertFalse(Storage::disk('public_shared')->exists($path1));
        $this->assertTrue(Storage::disk('public_shared')->exists($path2));

        // 2. Oversized template payload (> max fields/elements) returns 422
        $tooManyVitals = [];
        for ($i = 0; $i < 30; $i++) {
            $tooManyVitals[] = ['key' => "custom_{$i}", 'label' => "Custom {$i}", 'unit' => 'u'];
        }
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->putJson("http://{$this->domainA}/api/v1/clinic-settings/vitals-config", [
                'custom_vitals' => $tooManyVitals,
            ])->assertStatus(422);

        // 3. Malformed Accept-Language does not trigger errors and falls back cleanly
        $this->withHeader('Authorization', 'Bearer '.$ownerToken)
            ->withHeader('X-Branch-ID', $this->branchA1->id)
            ->withHeader('Accept-Language', '../../etc/passwd')
            ->getJson("http://{$this->domainA}/api/v1/me")
            ->assertOk();
    }

    public function test_one_time_free_follow_up_consultation_per_paid_visit_within_window(): void
    {
        tenancy()->initialize($this->tenantA);
        $billingService = app(BillingService::class);

        $patient = Patient::create([
            'name' => 'FollowUp Patient',
            'phone' => '01033334444',
            'medical_number' => 'MRN-FU-1',
        ]);

        // No prior paid visit -> follow_up pays full consultation fee (250.00)
        $noHistoryPrice = $billingService->resolveConsultationUnitPrice(
            (string) $this->branchA1->id,
            (string) $patient->id,
            'follow_up',
            $this->consultationService
        );
        $this->assertSame(250.0, $noHistoryPrice);

        // Create completed & paid regular appointment 5 days ago
        $paidAppt = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->subDays(5),
            'type' => 'check_up',
            'status' => AppointmentStatus::COMPLETED->value,
        ]);
        $paidEncounter = Encounter::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_id' => $paidAppt->id,
            'type' => 'scheduled',
            'status' => EncounterStatus::COMPLETED->value,
            'started_at' => now()->subDays(5),
            'completed_at' => now()->subDays(5),
        ]);
        $paidInvoice = Invoice::create([
            'invoice_number' => 'INV-PAID-BASE-1',
            'encounter_id' => $paidEncounter->id,
            'appointment_id' => $paidAppt->id,
            'patient_id' => $patient->id,
            'branch_id' => $this->branchA1->id,
            'subtotal' => 250.00,
            'discount' => 0.00,
            'total' => 250.00,
            'payment_status' => PaymentStatus::PAID->value,
            'paid_at' => now()->subDays(5),
        ]);
        $paidInvoice->forceFill(['created_at' => now()->subDays(5)])->save();

        // 1st follow_up within 14-day window -> FREE (0.00) and marked PAID immediately
        $followUp1 = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now(),
            'type' => 'follow_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);
        $invoice1 = $billingService->createInvoiceForAppointment($followUp1);
        $this->assertSame(0.0, (float) $invoice1->total);
        $this->assertSame(PaymentStatus::PAID->value, $invoice1->payment_status->value ?? $invoice1->payment_status);
        $this->assertNotNull($invoice1->paid_at);

        // 2nd follow_up for the SAME paid visit -> must pay full fee (250.00), UNPAID
        $followUp2 = Appointment::create([
            'branch_id' => $this->branchA1->id,
            'patient_id' => $patient->id,
            'doctor_id' => $this->doctorA1->id,
            'appointment_time' => now()->addHour(),
            'type' => 'follow_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);
        $invoice2 = $billingService->createInvoiceForAppointment($followUp2);
        $this->assertSame(250.0, (float) $invoice2->total);
        $this->assertSame(PaymentStatus::UNPAID->value, $invoice2->payment_status->value ?? $invoice2->payment_status);

        // When follow_up_window_days = 0 -> no free follow-up
        ClinicSetting::where('branch_id', $this->branchA1->id)->whereNull('doctor_id')->update(['follow_up_window_days' => 0]);
        $disabledWindowPrice = $billingService->resolveConsultationUnitPrice(
            (string) $this->branchA1->id,
            (string) $patient->id,
            'follow_up',
            $this->consultationService
        );
        $this->assertSame(250.0, $disabledWindowPrice);

        tenancy()->end();
    }
}
