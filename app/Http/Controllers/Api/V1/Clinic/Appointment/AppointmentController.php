<?php

namespace App\Http\Controllers\Api\V1\Clinic\Appointment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Appointment\StoreAppointmentRequest;
use App\Http\Requests\Api\V1\Appointment\UpdateAppointmentRequest;
use App\Http\Resources\Api\V1\Appointment\AppointmentResource;
use App\Http\Resources\Api\V1\LiveQueue\LiveQueueResource;
use App\Models\Appointment;
use App\Services\Clinic\Appointment\AppointmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppointmentController extends Controller
{
    private AppointmentService $appointmentService;

    public function __construct(AppointmentService $appointmentService)
    {
        $this->appointmentService = $appointmentService;
    }

    public function index(Request $request)
    {
        $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'date' => 'nullable|date_format:Y-m-d',
            'doctor_id' => 'nullable|exists:users,id',
        ]);

        $this->authorizeBranchAccess($request->user(), $request->branch_id);

        $appointments = $this->appointmentService->getAllAppointmentsForBranch(
            $request->branch_id,
            $request->date,
            $request->query('doctor_id')
        );

        return response()->json([
            'status' => 'success',
            'data' => AppointmentResource::collection($appointments),
        ], 200);
    }

    public function store(StoreAppointmentRequest $request)
    {
        $this->authorizeBranchAccess($request->user(), $request->branch_id);

        $appointment = $this->appointmentService->createAppointment($request->validated());

        $appointment->load(['patient', 'doctor', 'branch']);

        return response()->json([
            'status' => 'success',
            'data' => new AppointmentResource($appointment),
        ], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $appointment = Appointment::with(['patient', 'doctor', 'branch', 'prescription'])->findOrFail($id);
        $this->authorizeBranchAccess($request->user(), $appointment->branch_id);

        return response()->json([
            'status' => 'success',
            'data' => new AppointmentResource($appointment),
        ], 200);
    }

    public function update(UpdateAppointmentRequest $request, string $id)
    {
        $existing = Appointment::findOrFail($id);
        $this->authorizeBranchAccess($request->user(), $existing->branch_id);
        $this->authorize('update', $existing);

        if ($request->has('branch_id') && (string) $request->branch_id !== (string) $existing->branch_id) {
            $this->authorizeBranchAccess($request->user(), $request->branch_id);
        }

        $appointment = $this->appointmentService->updateAppointment($id, $request->validated());

        $appointment->load(['patient', 'doctor', 'branch']);

        return response()->json([
            'status' => 'success',
            'data' => new AppointmentResource($appointment),
        ], 200);
    }

    public function destroy(Request $request, string $id)
    {
        $existing = Appointment::findOrFail($id);
        $this->authorizeBranchAccess($request->user(), $existing->branch_id);
        $this->authorize('delete', $existing);

        $this->appointmentService->destroyAppointment($id);

        return response()->json([
            'status' => 'success',
            'message' => 'Appointment deleted successfully',
        ], 200);
    }

    public function checkIn(Request $request, string $id)
    {
        $existing = Appointment::findOrFail($id);
        $this->authorizeBranchAccess($request->user(), $existing->branch_id);

        $queueRecord = $this->appointmentService->checkInAppointment($id);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تأكيد حضور المريض ودخوله صالة الانتظار بنجاح',
            'data' => new LiveQueueResource($queueRecord->load('patient')),
        ], 200);
    }
}
