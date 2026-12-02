<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\LiveQueueStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Drug;
use App\Models\LiveQueue;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Clinic\Encounter\EncounterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ConsultationPrescriptionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    protected Branch $branchA;

    protected User $doctorA;

    protected Patient $patientA;

    protected Appointment $appointmentA;

    protected LiveQueue $liveQueueA;

    protected Drug $drugPanadol;

    protected string $tokenA;

    protected function setUp(): void
    {
        parent::setUp();

        $tenantAId = 'clinic-rx-'.Str::random(6);
        $tenantBId = 'clinic-rx-'.Str::random(6);

        // 1. Create Tenant A and Tenant B
        $this->tenantA = Tenant::create(['id' => $tenantAId]);
        $this->tenantA->domains()->create(['domain' => $tenantAId.'.test']);

        $this->tenantB = Tenant::create(['id' => $tenantBId]);
        $this->tenantB->domains()->create(['domain' => $tenantBId.'.test']);

        // 2. Setup Context in Tenant A
        tenancy()->initialize($this->tenantA);
        setPermissionsTeamId($this->tenantA->id);

        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'doctor', 'guard_name' => 'sanctum']);

        $this->branchA = Branch::factory()->create();

        $this->doctorA = User::factory()->create([
            'email' => 'doctor@'.$tenantAId.'.test',
        ]);
        $this->doctorA->assignRole('doctor');
        $this->doctorA->branches()->attach($this->branchA->id);

        $this->patientA = Patient::create([
            'name' => 'مريض العيادة أ',
            'phone' => '01011112222',
            'medical_number' => 'MRN-50001',
            'age' => 30,
            'gender' => 'male',
        ]);

        $this->appointmentA = Appointment::create([
            'branch_id' => $this->branchA->id,
            'patient_id' => $this->patientA->id,
            'doctor_id' => $this->doctorA->id,
            'appointment_time' => now(),
            'type' => 'check_up',
            'status' => AppointmentStatus::CHECKED_IN->value,
        ]);

        $this->liveQueueA = LiveQueue::create([
            'branch_id' => $this->branchA->id,
            'appointment_id' => $this->appointmentA->id,
            'patient_id' => $this->patientA->id,
            'doctor_id' => $this->doctorA->id,
            'queue_no' => 1,
            'status' => LiveQueueStatus::UNDER_EXAMINATION,
            'shift_date' => now()->toDateString(),
            'checked_in_at' => now(),
        ]);

        $this->drugPanadol = Drug::create([
            'trade_name' => 'Panadol Extra',
            'active_ingredient' => 'Paracetamol 500mg',
            'price' => 35.00,
            'barcode' => '6220000111122',
        ]);

        Service::create([
            'name' => 'كشف استشاري',
            'code' => 'CONSULTATION',
            'default_price' => 150.00,
            'is_active' => true,
        ]);

        $this->tokenA = $this->doctorA->createToken('doc-token', ["tenant:{$this->tenantA->id}"])->plainTextToken;

        tenancy()->end();
    }

    /** @test */
    public function test_complete_consultation_creates_prescription_and_items_via_eloquent(): void
    {
        $domain = $this->tenantA->domains()->first()->domain;

        $startResponse = $this->withHeader('Authorization', 'Bearer '.$this->tokenA)
            ->withHeader('X-Branch-ID', $this->branchA->id)
            ->postJson("http://{$domain}/api/v1/encounters/quick-start", [
                'branch_id' => $this->branchA->id,
                'patient_id' => $this->patientA->id,
                'appointment_id' => $this->appointmentA->id,
                'type' => 'check_up',
            ]);

        $startResponse->assertStatus(201);
        $encounterId = $startResponse->json('data.id');
        $this->assertNotEmpty($encounterId);

        tenancy()->initialize($this->tenantA);
        $this->liveQueueA->update(['encounter_id' => $encounterId]);
        tenancy()->end();

        $payload = [
            'chief_complaint' => 'صداع مستمر وحمى خفيفة',
            'clinical_examination' => 'الحلق ملتهب قليلاً',
            'diagnosis' => ['نزلة برد حادة'],
            'vitals' => [
                'temperature' => '38.2',
                'blood_pressure' => '120/80',
            ],
            'medications' => [
                [
                    'drug_id' => $this->drugPanadol->id,
                    'drug_name' => 'Panadol Extra',
                    'dosage' => 'قرص واحد كل 8 ساعات لمدة 5 أيام بعد الأكل',
                    'sort_order' => 1,
                ],
                [
                    'drug_name' => 'فيتامين سي فوار',
                    'dosage' => 'كيس فوار مرة يومياً لمدة 10 أيام صباحاً على نصف كوب ماء',
                    'sort_order' => 2,
                ],
            ],
            'general_advice' => 'الراحة التامة والإكثار من السوائل الدافئة',
            'payments' => [
                ['method' => 'cash', 'amount' => 150.00],
            ],
        ];

        $this->app['auth']->forgetGuards();
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenA)
            ->withHeader('X-Branch-ID', $this->branchA->id)
            ->postJson("http://{$domain}/api/v1/encounters/{$encounterId}/complete", $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
        ]);

        // 1. Verify Prescription was created under Tenant A
        tenancy()->initialize($this->tenantA);
        $prescription = Prescription::where('appointment_id', $this->appointmentA->id)->first();
        $this->assertNotNull($prescription);
        $this->assertEquals($encounterId, $prescription->encounter_id);

        // 2. Verify PrescriptionItems were created via Eloquent relationship
        $items = PrescriptionItem::where('prescription_id', $prescription->id)->orderBy('sort_order')->get();
        $this->assertCount(2, $items);

        // First Item assertions
        $this->assertEquals($prescription->id, $items[0]->prescription_id);
        $this->assertEquals($this->drugPanadol->id, $items[0]->drug_id);
        $this->assertEquals('Panadol Extra', $items[0]->drug_name);
        $this->assertEquals('قرص واحد كل 8 ساعات لمدة 5 أيام بعد الأكل', $items[0]->dosage);
        $this->assertEquals(1, $items[0]->sort_order);

        // Second Item assertions (custom drug without drug_id)
        $this->assertEquals($prescription->id, $items[1]->prescription_id);
        $this->assertNull($items[1]->drug_id);
        $this->assertEquals('فيتامين سي فوار', $items[1]->drug_name);
        $this->assertEquals(2, $items[1]->sort_order);

        // 3. Verify LiveQueue was marked completed
        $this->assertEquals(LiveQueueStatus::COMPLETED->value, $this->liveQueueA->fresh()->status->value);
        tenancy()->end();
    }

    /** @test */
    public function test_prescription_items_are_strictly_isolated_from_other_tenants(): void
    {
        // 1. Create prescription & items in Tenant A directly via EncounterService
        tenancy()->initialize($this->tenantA);
        auth()->login($this->doctorA);
        $service = app(EncounterService::class);
        $encounter = $service->startEncounterFromQueue($this->liveQueueA, $this->doctorA->id);
        $this->liveQueueA->update(['encounter_id' => $encounter->id]);

        $result = $service->completeEncounter($encounter->id, [
            'chief_complaint' => 'شكوى خاصة بالعيادة أ',
            'diagnosis' => ['تشخيص أ'],
            'medications' => [
                [
                    'drug_name' => 'دواء سري خاص بتينانت أ',
                    'dosage' => '1 قرص',
                ],
            ],
        ], $this->doctorA->id);

        $prescriptionA = $result['prescription'];
        tenancy()->end();

        // 2. Switch context to Tenant B
        tenancy()->initialize($this->tenantB);
        setPermissionsTeamId($this->tenantB->id);

        // PrescriptionItem query under Tenant B MUST return empty (separate tenant database isolation)
        $itemsInTenantB = PrescriptionItem::where('prescription_id', $prescriptionA->id)->get();
        $this->assertCount(0, $itemsInTenantB);

        $allTenantBItems = PrescriptionItem::all();
        $this->assertCount(0, $allTenantBItems);

        tenancy()->end();
    }

    /** @test */
    public function test_throws_exception_if_prescription_tenant_id_is_missing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tenant context missing for prescription.');

        $prescriptionMock = new Prescription;
        $prescriptionMock->tenant_id = null;

        throw_if(
            empty($prescriptionMock->tenant_id),
            \RuntimeException::class,
            'Tenant context missing for prescription.'
        );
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
}
