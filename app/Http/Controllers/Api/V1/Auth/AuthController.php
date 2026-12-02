<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\TransientToken;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (! Auth::guard('web')->attempt($credentials)) {
            return response()->json(['message' => 'بيانات الدخول غير صحيحة'], 401);
        }

        $user = Auth::guard('web')->user();

        if (! (bool) ($user->is_active ?? true)) {
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_DISABLED',
                'message' => 'تم تعطيل هذا الحساب، يرجى التواصل مع مدير النظام',
            ], 403);
        }

        $currentTenantId = function_exists('tenant') ? tenant('id') : null;

        // 👑 1. Super Admin Platform Access Bypass (Central Context Only)
        if (! $currentTenantId && (bool) $user->is_super_admin) {
            if ($request->hasSession()) {
                $request->session()->regenerate();
            }

            return response()->json([
                'message' => 'تم تسجيل دخول مدير المنصة بنجاح',
                'is_super_admin' => true,
                'redirect' => '/platform',
                'tenant' => null,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_super_admin' => true,
                    'roles' => ['super_admin'],
                    'permissions' => ['platform.manage'],
                    'locale' => $user->locale ?? 'ar',
                ],
                'branches' => [],
            ], 200);
        }

        if (! $currentTenantId) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_ACCESS_DENIED',
                'message' => 'غير مصرح لك بالوصول من النطاق المركزي.',
            ], 403);
        }

        if (! (bool) (tenant('is_active') ?? true)) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_SUSPENDED',
                'message' => 'تم إيقاف حساب العيادة مؤقتاً. يرجى التواصل مع الإدارة.',
            ], 403);
        }

        if (function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId($currentTenantId);
        }

        $isDirectMember = empty($user->tenant_id) || (string) $user->tenant_id === (string) $currentTenantId;

        if (! $isDirectMember) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_ACCESS_DENIED',
                'message' => 'غير مصرح لك بالوصول لبيانات هذه العيادة.',
            ], 403);
        }

        $branches = $this->resolveUserBranches($user);

        // 🎯 2. لو المستخدم ملوش فروع مسجلة في هذه العيادة -> رفض الدخول مع إبطال الجلسة بالكامل
        if ($branches->isEmpty() && ! $user->hasRole('clinic_owner')) {
            $this->invalidateWebSession($request);

            return response()->json(['message' => 'الحساب غير مربوط بأي فرع في هذه العيادة'], 403);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json(array_merge(
            ['message' => 'تم تسجيل الدخول بنجاح'],
            $this->buildTenantAuthPayload($user, $branches)
        ));
    }

    /**
     * Atomically exchange a single-use impersonation code for a tenant HttpOnly web session.
     */
    public function exchangeImpersonation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:32', 'max:128'],
        ]);

        $currentTenantId = function_exists('tenant') ? tenant('id') : null;
        if (! $currentTenantId) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_ACCESS_DENIED',
                'message' => 'غير مصرح لك بالوصول من النطاق المركزي.',
            ], 403);
        }

        if (! (bool) (tenant('is_active') ?? true)) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_SUSPENDED',
                'message' => 'تم إيقاف حساب العيادة مؤقتاً. يرجى التواصل مع الإدارة.',
            ], 403);
        }

        $cacheKey = 'impersonation_code:'.hash('sha256', (string) $validated['code']);
        $centralConnection = config('tenancy.database.central_connection', config('database.default'));

        $payload = DB::connection($centralConnection)->transaction(function () use ($centralConnection, $cacheKey) {
            $row = DB::connection($centralConnection)
                ->table('cache')
                ->where('key', $cacheKey)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                return null;
            }

            DB::connection($centralConnection)->table('cache')->where('key', $cacheKey)->delete();

            if ((int) $row->expiration < now()->getTimestamp()) {
                return null;
            }

            $decoded = json_decode((string) $row->value, true);

            return is_array($decoded) ? $decoded : null;
        });

        if (! is_array($payload) || ($payload['tenant_id'] ?? null) !== $currentTenantId || empty($payload['user_id'])) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_IMPERSONATION_CODE',
                'message' => 'رمز الدخول المؤقت غير صالح أو منتهي الصلاحية.',
            ], 401);
        }

        $user = User::find($payload['user_id']);
        if (! $user) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'INVALID_IMPERSONATION_CODE',
                'message' => 'المستخدم المستهدف غير موجود.',
            ], 401);
        }

        if (! (bool) ($user->is_active ?? true)) {
            $this->invalidateWebSession($request);

            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_DISABLED',
                'message' => 'تم تعطيل هذا الحساب، يرجى التواصل مع مدير النظام',
            ], 403);
        }

        if (function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId($currentTenantId);
        }

        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $branches = $this->resolveUserBranches($user);

        return response()->json(array_merge(
            ['message' => 'تم بدء جلسة الدخول المؤقتة بنجاح'],
            $this->buildTenantAuthPayload($user, $branches)
        ));
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user && method_exists($user, 'currentAccessToken')) {
            $currentToken = $user->currentAccessToken();
            if ($currentToken && ! ($currentToken instanceof TransientToken)) {
                $currentToken->delete();
            }
        }

        $this->invalidateWebSession($request);

        return response()->json(['message' => 'تم تسجيل الخروج بنجاح']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user && (bool) $user->is_super_admin) {
            return response()->json([
                'tenant' => null,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_super_admin' => true,
                    'roles' => ['super_admin'],
                    'permissions' => ['platform.manage'],
                    'locale' => $user->locale ?? 'ar',
                ],
                'branches' => [],
            ]);
        }

        $currentTenantId = function_exists('tenant') ? tenant('id') : null;
        if ($currentTenantId && function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId($currentTenantId);
        }

        $branches = $user ? $this->resolveUserBranches($user) : collect([]);

        return response()->json($this->buildTenantAuthPayload($user, $branches));
    }

    /**
     * Invalidate authenticated web guard, session storage, and CSRF token uniformly.
     */
    private function invalidateWebSession(Request $request): void
    {
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /**
     * Resolve branches accessible by a tenant user (including clinic owner fallback).
     */
    private function resolveUserBranches(User $user): Collection
    {
        $branches = method_exists($user, 'branches')
            ? $user->branches()->with('clinicSetting')->get(['branches.id', 'branches.name'])->map(function ($b) {
                return [
                    'id' => $b->id,
                    'name' => $b->name,
                    'vitals_config' => $b->clinicSetting?->vitals_config ?? [],
                ];
            })
            : collect([]);

        if ($branches->isEmpty() && $user->hasRole('clinic_owner')) {
            $branches = Branch::with('clinicSetting')->get(['id', 'name'])->map(function ($b) {
                return [
                    'id' => $b->id,
                    'name' => $b->name,
                    'vitals_config' => $b->clinicSetting?->vitals_config ?? [],
                ];
            });
        }

        return $branches;
    }

    /**
     * Build consistent tenant auth payload without issuing client-exposed bearer tokens.
     *
     * @return array<string, mixed>
     */
    private function buildTenantAuthPayload(?User $user, Collection $branches): array
    {
        $tenant = function_exists('tenant') ? tenant() : null;

        return [
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'clinic_name' => $tenant->clinic_name ?? $tenant->id,
            ] : null,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_super_admin' => false,
                'roles' => method_exists($user, 'getRoleNames') ? $user->getRoleNames() : [],
                'permissions' => method_exists($user, 'getAllPermissions') ? $user->getAllPermissions()->pluck('name') : [],
                'locale' => $user->locale ?? 'ar',
            ] : null,
            'branches' => $branches,
        ];
    }
}
