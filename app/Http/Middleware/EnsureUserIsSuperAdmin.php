<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsSuperAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! (bool) $user->is_super_admin || ! (bool) ($user->is_active ?? true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'غير مصرح لك بالوصول إلى لوحة التحكم المركزية للمنصة.',
            ], 403);
        }

        // Prevent tenant-scoped tokens from accessing central platform administration routes
        $currentToken = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($currentToken !== null && ! ($currentToken instanceof TransientToken)) {
            $abilities = is_array($currentToken->abilities ?? null) ? $currentToken->abilities : [];
            $hasPlatformAbility = in_array('platform', $abilities, true);
            $hasTenantAbility = false;
            foreach ($abilities as $ability) {
                if (is_string($ability) && str_starts_with($ability, 'tenant:')) {
                    $hasTenantAbility = true;
                    break;
                }
            }
            $isPureWildcardLegacyToken = in_array('*', $abilities, true) && ! $hasTenantAbility;

            if (! $hasPlatformAbility && ! $isPureWildcardLegacyToken) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'غير مصرح لك بالوصول إلى لوحة التحكم المركزية للمنصة.',
                ], 403);
            }
        }

        return $next($request);
    }
}
