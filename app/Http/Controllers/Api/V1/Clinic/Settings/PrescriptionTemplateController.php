<?php

namespace App\Http\Controllers\Api\V1\Clinic\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Clinic\Settings\UpdatePrescriptionTemplateRequest;
use App\Http\Requests\Api\V1\Clinic\Settings\UploadPrescriptionImageRequest;
use App\Http\Resources\Api\V1\Clinic\Settings\PrescriptionTemplateResource;
use App\Models\Branch;
use App\Services\Clinic\Settings\ClinicSettingsResolverService;
use App\Services\Clinic\Settings\PrescriptionTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PrescriptionTemplateController extends Controller
{
    public function __construct(
        protected PrescriptionTemplateService $templateService,
        protected ClinicSettingsResolverService $resolverService
    ) {}

    /**
     * Display the current prescription template settings.
     */
    public function show(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchId($request);
        $user = $request->user();
        $targetDoctorId = $request->query('doctor_id');

        $template = $this->resolverService->resolvePrescriptionTemplate($branchId, $targetDoctorId, $user);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'data' => new PrescriptionTemplateResource($template),
        ]);
    }

    /**
     * Update the prescription template settings.
     */
    public function update(UpdatePrescriptionTemplateRequest $request): JsonResponse
    {
        $branchId = $this->resolveBranchId($request);
        $user = $request->user();
        $targetDoctorId = $request->input('doctor_id');

        $template = $this->resolverService->savePrescriptionTemplate($branchId, $targetDoctorId, $user, $request->validated());

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'تم تحديث قالب الروشتة بنجاح',
            'data' => new PrescriptionTemplateResource($template),
        ]);
    }

    /**
     * Upload an image/letterhead for the template.
     */
    public function uploadImage(UploadPrescriptionImageRequest $request): JsonResponse
    {
        $branchId = $this->resolveBranchId($request);
        $user = $request->user();
        $file = $request->file('image') ?: $request->file('file');
        $targetDoctorId = $request->input('doctor_id');
        $imageField = $request->input('image_type') === 'guide_image' ? 'guide_image_path' : 'image_path';

        $template = $this->resolverService->uploadImage($branchId, $targetDoctorId, $user, $file, $imageField);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'تم رفع صورة القالب بنجاح',
            'data' => new PrescriptionTemplateResource($template),
        ]);
    }

    /**
     * Delete the template image.
     */
    public function deleteImage(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchId($request);
        $user = $request->user();
        $targetDoctorId = $request->input('doctor_id');
        $imageField = $request->input('image_type') === 'guide_image' ? 'guide_image_path' : 'image_path';

        $template = $this->resolverService->deleteImage($branchId, $targetDoctorId, $user, $imageField);

        return response()->json([
            'status' => 'success',
            'success' => true,
            'message' => 'تم حذف صورة القالب بنجاح',
            'data' => new PrescriptionTemplateResource($template),
        ]);
    }

    /**
     * Serve a prescription template image safely without CORS issues.
     */
    public function serveImage(Request $request, string $filename): BinaryFileResponse
    {
        $fullPath = $this->templateService->getImagePath($filename);
        $detectedMime = mime_content_type($fullPath) ?: 'image/png';
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        $mime = in_array($detectedMime, $allowedMimes, true) ? $detectedMime : 'image/png';

        $origin = $request->headers->get('Origin');
        $originAllowed = $this->isOriginAllowed($origin);

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Content-Disposition' => 'inline; filename="'.basename($fullPath).'"',
            'Vary' => 'Origin',
            'Cross-Origin-Resource-Policy' => ($origin === null || $origin === '' || $originAllowed)
                ? 'cross-origin'
                : 'same-origin',
        ];

        if ($originAllowed && $origin !== null) {
            $headers['Access-Control-Allow-Origin'] = $origin;
        }

        return response()->file($fullPath, $headers);
    }

    /**
     * Check whether the given Origin header matches configured CORS rules.
     */
    protected function isOriginAllowed(?string $origin): bool
    {
        if (! is_string($origin) || $origin === '') {
            return false;
        }

        $allowedOrigins = config('cors.allowed_origins', []);
        if (is_array($allowedOrigins) && (in_array('*', $allowedOrigins, true) || in_array($origin, $allowedOrigins, true))) {
            return true;
        }

        $patterns = config('cors.allowed_origins_patterns', []);
        if (is_array($patterns)) {
            foreach ($patterns as $pattern) {
                if (is_string($pattern) && $pattern !== '' && @preg_match($pattern, $origin) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve the active branch ID and enforce authorization.
     */
    protected function resolveBranchId(Request $request): string
    {
        $branchId = $request->header('X-Branch-ID')
            ?: ($request->input('branch_id')
            ?: (app()->bound('active_branch_id') ? app('active_branch_id') : null));

        if (! $branchId) {
            $user = $request->user();
            if ($user && method_exists($user, 'branches')) {
                $branchId = $user->branches()->value('branches.id');
            }
        }

        if (! $branchId) {
            $branchId = Branch::value('id');
        }

        if (! $branchId) {
            abort(400, 'Branch context is required.');
        }

        $this->authorizeBranchAccess($request->user(), $branchId);

        return (string) $branchId;
    }
}
