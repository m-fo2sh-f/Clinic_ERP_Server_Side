<?php

namespace App\Services\Platform;

use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformImpersonationService
{
    /**
     * Issue a single-use, 2-minute TTL hashed impersonation code for the clinic_owner,
     * record immutable audit log, and return domain redirect URL exchanged for an HttpOnly session cookie.
     */
    public function impersonateClinicOwner(string $tenantId, User $superAdmin, Request $request): array
    {
        $tenant = Tenant::with('domains')->findOrFail($tenantId);
        $code = Str::random(64);
        $expiresAt = now()->addMinutes(2);
        $cacheKey = 'impersonation_code:'.hash('sha256', $code);

        $owner = $tenant->run(function () {
            $owner = User::role('clinic_owner')->first()
                ?? User::where('email', 'LIKE', '%@%')->first();

            if (! $owner) {
                abort(404, 'لم يتم العثور على مالك أو مستخدم صالح لهذه العيادة للتقمص.');
            }

            return $owner;
        });

        $centralConnection = config('tenancy.database.central_connection', config('database.default'));
        DB::connection($centralConnection)->table('cache')->updateOrInsert(
            ['key' => $cacheKey],
            [
                'value' => json_encode([
                    'user_id' => $owner->id,
                    'tenant_id' => $tenant->id,
                ], JSON_THROW_ON_ERROR),
                'expiration' => $expiresAt->getTimestamp(),
            ]
        );

        // 3. Create immutable audit record
        PlatformAuditLog::create([
            'super_admin_id' => $superAdmin->id,
            'action' => 'impersonate_clinic_owner',
            'tenant_id' => $tenant->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => now(),
        ]);

        // 4. Construct domain redirect URL (hash fragment avoids server/referer leakage)
        $domain = $tenant->domains->first()?->domain ?? ($tenant->id.'.my-saas.test');
        $redirectUrl = "http://{$domain}:5173/dashboard#impersonation_code={$code}";

        return [
            'code' => $code,
            'tenant_id' => $tenant->id,
            'domain' => $domain,
            'redirect_url' => $redirectUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'impersonated_user' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ],
        ];
    }
}
