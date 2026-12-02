<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Stancl\Tenancy\Database\Models\Domain;
use Symfony\Component\HttpFoundation\Response;

class PreventAccessFromTenantDomains
{
    /**
     * Block central/platform requests arriving from tenant domains or subdomains.
     * Allows explicit central domains and direct IP addresses when tenancy is not initialized.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            abort(404);
        }

        $host = strtolower($request->getHost());
        $centralDomains = array_map(
            static fn ($domain): string => strtolower(trim((string) $domain)),
            (array) config('tenancy.central_domains', [])
        );

        // Allow exact configured central domains and direct IP addresses
        if (in_array($host, $centralDomains, true) || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $next($request);
        }

        // Block registered tenant domains
        $domainModel = config('tenancy.domain_model', Domain::class);
        if ($domainModel::where('domain', $host)->exists()) {
            abort(404);
        }

        // Block any subdomain under a configured central domain (e.g., clinic1.localhost, evil.my-saas.test)
        foreach ($centralDomains as $centralDomain) {
            if ($centralDomain === '' || filter_var($centralDomain, FILTER_VALIDATE_IP) !== false) {
                continue;
            }

            if (str_ends_with($host, '.'.$centralDomain)) {
                abort(404);
            }
        }

        return $next($request);
    }
}
