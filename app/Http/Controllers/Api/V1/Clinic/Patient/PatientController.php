<?php

namespace App\Http\Controllers\Api\V1\Clinic\Patient;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Billing\InvoiceResource;
use App\Http\Resources\Api\V1\Encounter\EncounterResource;
use App\Http\Resources\Api\V1\Patient\PatientHistoryResource;
use App\Http\Resources\Api\V1\Patient\PatientResource;
use App\Models\Patient;
use App\Services\Clinic\Patient\PatientService;
use App\Support\SqlLikeSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientController extends Controller
{
    private PatientService $patientService;

    public function __construct(PatientService $patientService)
    {
        $this->patientService = $patientService;
    }

    /**
     * GET /patients — Patient directory listing with completed visit counts.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'search' => 'nullable|string|max:100',
        ]);

        $branchId = $request->query('branch_id');
        $search = $request->query('search');

        if ($branchId) {
            $this->authorizeBranchAccess($request->user(), $branchId);
        }

        $patients = $this->patientService->getTenantPatients($branchId, $search);

        return response()->json([
            'status' => 'success',
            'data' => PatientResource::collection($patients),
        ]);
    }

    /**
     * GET /patients/{id} — Full patient medical profile with appointment history.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $branchId = $request->query('branch_id');
        $user = $request->user();

        if ($branchId) {
            $this->authorizeBranchAccess($user, $branchId);
        }

        $isMedicalStaff = $user && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['doctor', 'clinic_owner']);

        if (! $isMedicalStaff) {
            $patient = $this->patientService->show($id, $branchId, $user);

            return response()->json([
                'status' => 'success',
                'data' => new PatientResource($patient),
            ]);
        }

        $patient = $this->patientService->getPatientHistory($id, $branchId);

        return response()->json([
            'status' => 'success',
            'data' => new PatientHistoryResource($patient),
        ]);
    }

    /**
     * POST /patients — Store a newly created patient record.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $isMedicalStaff = $user && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['doctor', 'clinic_owner']);

        $rules = [
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:50',
            'gender' => 'nullable|in:male,female',
            'age' => 'nullable|integer|min:0|max:150',
            'date_of_birth' => 'nullable|date',
            'blood_group' => 'nullable|string|max:10',
            'branch_id' => 'nullable|exists:branches,id',
        ];

        if ($isMedicalStaff) {
            $rules['chronic_diseases'] = 'nullable|string|max:1000';
            $rules['allergies'] = 'nullable|string|max:1000';
            $rules['surgeries'] = 'nullable|string|max:1000';
            $rules['medical_history'] = 'nullable|string|max:2000';
        }

        $validated = $request->validate($rules);

        if (! empty($validated['branch_id'])) {
            $this->authorizeBranchAccess($user, $validated['branch_id']);
            unset($validated['branch_id']);
        }

        $patient = $this->patientService->createPatient($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Patient created successfully',
            'data' => new PatientResource($patient),
        ], 201);
    }

    /**
     * PUT/PATCH /patients/{id} — Update patient demographics and medical background.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $patient = Patient::findOrFail($id);
        $user = $request->user();

        // 🔒 1. التحقق من صلاحية الفرع إذا تم تمريره في الطلب
        if ($request->filled('branch_id')) {
            $this->authorizeBranchAccess($user, $request->branch_id);
        }

        $isMedicalStaff = $user && method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['doctor', 'clinic_owner']);

        // 📋 2. القواعد الديموغرافية الأساسية المسموحة للجميع
        $rules = [
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|required|string|max:50',
            'gender' => 'nullable|in:male,female',
            'age' => 'nullable|integer|min:0|max:150',
            'date_of_birth' => 'nullable|date',
            'blood_group' => 'nullable|string|max:10',
            'branch_id' => 'nullable|exists:branches,id',
        ];

        // 🩺 حصر تعديل البيانات الطبية السريرية الحساسة على الطبيب ومالك العيادة فقط
        if ($isMedicalStaff) {
            $rules['chronic_diseases'] = 'nullable|string|max:1000';
            $rules['allergies'] = 'nullable|string|max:1000';
            $rules['surgeries'] = 'nullable|string|max:1000';
            $rules['medical_history'] = 'nullable|string|max:2000';
        }

        $validated = $request->validate($rules);

        // جدول المرضى لا يحتوي على عمود branch_id (المرضى على مستوى العيادة)
        unset($validated['branch_id']);

        // تحديث السجل بالبيانات الصالحة مع دعم تصفير الحقول الاختيارية (null)
        $patient->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Patient profile updated successfully',
            'data' => new PatientResource($patient),
        ], 200);
    }

    /**
     * GET /patients/search — Auto-complete patient search by name, phone, or MRN.
     */
    public function search(Request $request): JsonResponse
    {
        $raw = $request->query('query') ?? $request->query('q', '');
        $query = trim((string) $raw);

        if (mb_strlen($query) < 1) {
            return response()->json(['status' => 'success', 'data' => []]);
        }

        $digits = preg_replace('/[^\d]/', '', $query);
        $localDigits = preg_replace('/^(?:20)/', '0', $digits);

        $likeQuery = SqlLikeSanitizer::contains($query);
        $likeDigits = strlen($digits) >= 2 ? SqlLikeSanitizer::contains($digits) : null;
        $likeLocalDigits = (strlen($localDigits) >= 2 && $localDigits !== $digits)
            ? SqlLikeSanitizer::contains($localDigits)
            : null;

        // 🔒 استبعاد البيانات الطبية الحساسة (chronic_diseases, allergies) لحماية الخصوصية
        $patients = Patient::query()
            ->where(function ($q) use ($likeQuery, $likeDigits, $likeLocalDigits) {
                $q->where('name', 'LIKE', $likeQuery)
                    ->orWhere('medical_number', 'LIKE', $likeQuery)
                    ->orWhere('phone', 'LIKE', $likeQuery);

                if ($likeDigits !== null) {
                    $q->orWhere('phone', 'LIKE', $likeDigits);
                }

                if ($likeLocalDigits !== null) {
                    $q->orWhere('phone', 'LIKE', $likeLocalDigits);
                }
            })
            ->select(['id', 'name', 'phone', 'medical_number', 'age', 'gender', 'blood_group'])
            ->limit(15)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $patients,
        ]);
    }

    /**
     * GET /patients/{id}/medical-profile — Medical background and past encounters.
     */
    public function medicalProfile(Request $request, string $id): JsonResponse
    {
        $branchId = $request->query('branch_id');
        if ($branchId) {
            $this->authorizeBranchAccess($request->user(), $branchId);
        }

        $patient = Patient::findOrFail($id);
        $this->authorize('viewClinicalHistory', $patient);

        $patient->load([
            'encounters' => fn ($q) => $q->when($branchId, fn ($bq) => $bq->where('branch_id', $branchId))
                ->orderByDesc('created_at')
                ->limit(10)
                ->with(['doctor', 'branch', 'prescription.items']),
            'invoices' => fn ($q) => $q->when($branchId, fn ($bq) => $bq->where('branch_id', $branchId))
                ->orderByDesc('created_at')
                ->limit(5)
                ->with(['items.service', 'payments.cashier', 'patient', 'appointment.doctor', 'encounter.doctor', 'branch']),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $patient->id,
                'name' => $patient->name,
                'phone' => $patient->phone,
                'medical_number' => $patient->medical_number,
                'age' => $patient->age,
                'gender' => $patient->gender,
                'blood_group' => $patient->blood_group,
                'chronic_diseases' => $patient->chronic_diseases,
                'allergies' => $patient->allergies,
                'surgeries' => $patient->surgeries,
                'medical_history' => $patient->medical_history,
                'encounters' => EncounterResource::collection($patient->encounters),
                'invoices' => InvoiceResource::collection($patient->invoices),
            ],
        ]);
    }

    /**
     * GET /patients/{id}/summary — Quick patient preview context for modal UI.
     */
    public function summary(string $id): JsonResponse
    {
        $summary = $this->patientService->getPatientSummary($id);

        return response()->json([
            'status' => 'success',
            'data' => $summary,
        ]);
    }

    /**
     * GET /patients/{id}/history — Patient medical file for Doctor Dashboard.
     */
    public function getHistory(Request $request, string $id): JsonResponse
    {
        $patient = Patient::findOrFail($id);
        $this->authorize('viewClinicalHistory', $patient);

        $branchId = $request->query('branch_id');
        if ($branchId) {
            $this->authorizeBranchAccess($request->user(), $branchId);
        }

        $patient = $this->patientService->getPatientHistory($id, $branchId);

        return response()->json([
            'status' => 'success',
            'data' => new PatientHistoryResource($patient),
        ]);
    }

    /**
     * DELETE /patients/{id} — Delete patient record (clinic_owner only).
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $patient = Patient::findOrFail($id);
        $this->authorize('delete', $patient);

        $patient->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حذف ملف المريض بنجاح',
        ], 200);
    }
}
