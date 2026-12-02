<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserBelongsToTenant
{
    private const TENANT_DENIED_MESSAGE = 'غير مصرح لك بالوصول لبيانات هذه العيادة.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // لو الريكويست مش مسجل دخول، اتركه لـ auth:sanctum يتعامل معه
        if (! $user) {
            return $next($request);
        }

        $currentTenantId = function_exists('tenant') ? tenant('id') : null;

        if (! $currentTenantId) {
            return $next($request);
        }

        // 1. التحقق من أن العيادة (Tenant) نشطة وغير موقوفة
        if (! (bool) (tenant('is_active') ?? true)) {
            return response()->json([
                'status' => 'error',
                'code' => 'TENANT_SUSPENDED',
                'message' => 'تم إيقاف هذه العيادة مؤقتاً. يرجى التواصل مع إدارة المنصة.',
            ], 403);
        }

        // 2. التحقق من أن حساب المستخدم نشط (غير معطل)
        if (! (bool) ($user->is_active ?? true)) {
            $this->revokeUserTokensAndSession($request, $user);

            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_DISABLED',
                'message' => 'تم تعطيل هذا الحساب. يرجى التواصل مع مدير العيادة.',
            ], 403);
        }

        // 3. التحقق المباشر من قدرات التوكن (Sanctum abilities array — بدون tokenCan() لتفادي تجاوز '*')
        $currentToken = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($currentToken !== null && ! ($currentToken instanceof TransientToken)) {
            $abilities = is_array($currentToken->abilities ?? null) ? $currentToken->abilities : [];
            $expectedTenantAbility = "tenant:{$currentTenantId}";

            $hasPlatformAbility = in_array('platform', $abilities, true);
            $hasAnyTenantAbility = false;
            foreach ($abilities as $ability) {
                if (is_string($ability) && str_starts_with($ability, 'tenant:')) {
                    $hasAnyTenantAbility = true;
                    break;
                }
            }

            $hasMatchingTenantAbility = in_array($expectedTenantAbility, $abilities, true);
            $isPureWildcardLegacyToken = in_array('*', $abilities, true)
                && ! $hasPlatformAbility
                && ! $hasAnyTenantAbility;

            if (! $hasMatchingTenantAbility && ! $isPureWildcardLegacyToken) {
                $this->revokeWebSession($request);

                return $this->tenantAccessDeniedResponse();
            }
        }

        // 4. التحقق من عدم تضارب tenant_id للمستخدم إن وجد
        if (! empty($user->tenant_id) && (string) $user->tenant_id !== (string) $currentTenantId) {
            $this->revokeWebSession($request);

            return $this->tenantAccessDeniedResponse();
        }

        // تجاهل فحص الفروع فقط إذا كان المستخدم هو super_admin بعد اجتياز فحص حالة العيادة والمستخدم والتوكن
        if ((bool) ($user->is_super_admin ?? false)) {
            return $next($request);
        }

        // 🎯 5. التحقق من التبعية المباشرة للتينانت أو من خلال الفروع
        if (function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId($currentTenantId);
        }

        $isOwner = method_exists($user, 'hasRole') && $user->hasRole('clinic_owner');

        // باقي الموظفين (أطباء واستقبال) لازم يكون عندهم فرع واحد على الأقل في هذه العيادة
        $hasBranchInTenant = method_exists($user, 'branches') && $user->branches()->exists();

        if (! $isOwner && ! $hasBranchInTenant) {
            $this->revokeWebSession($request);

            return $this->tenantAccessDeniedResponse();
        }

        return $next($request);
    }

    private function revokeUserTokensAndSession(Request $request, mixed $user): void
    {
        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }

        $this->revokeWebSession($request);
    }

    private function revokeWebSession(Request $request): void
    {
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    private function tenantAccessDeniedResponse(): Response
    {
        return response()->json([
            'status' => 'error',
            'code' => 'TENANT_ACCESS_DENIED',
            'message' => self::TENANT_DENIED_MESSAGE,
        ], 403);
    }
}
