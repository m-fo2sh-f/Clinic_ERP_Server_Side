<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Reject deactivated accounts on authenticated platform/central routes and revoke active sessions/tokens.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        if (! (bool) ($user->is_active ?? true)) {
            $currentToken = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
            if ($currentToken && ! ($currentToken instanceof TransientToken)) {
                $currentToken->delete();
            }

            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            if (Auth::guard('web')->check()) {
                Auth::guard('web')->logout();
            }

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'status' => 'error',
                'code' => 'ACCOUNT_DISABLED',
                'message' => 'تم تعطيل هذا الحساب. يرجى التواصل مع مدير النظام.',
            ], 403);
        }

        return $next($request);
    }
}
