<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetApiLocale
{
    /**
     * Immutable allowlist of permitted language codes.
     * Prevents Header Injection, Path Traversal, and invalid locale execution.
     */
    private const ALLOWED_LOCALES = ['ar', 'en'];

    /**
     * Default application fallback locale.
     */
    private const DEFAULT_LOCALE = 'ar';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolveLocale($request);

        app()->setLocale($locale);

        $response = $next($request);

        $this->appendVaryHeader($response);

        return $response;
    }

    /**
     * Safely resolve locale against strict allowlist.
     */
    private function resolveLocale(Request $request): string
    {
        $rawHeader = $request->header('Accept-Language');

        if (is_string($rawHeader) && trim($rawHeader) !== '') {
            // Extract the primary language tag before any quality factor or secondary tags
            // Examples: "ar-EG,ar;q=0.9", "en-US,en;q=0.8", "ar"
            $primary = strtolower(trim(explode(',', explode(';', $rawHeader)[0])[0]));

            if (preg_match('/^(ar|en)(?:[-_][a-z]{2,8})?$/i', $primary, $matches) === 1) {
                $langCode = strtolower($matches[1]);
                if (in_array($langCode, self::ALLOWED_LOCALES, true)) {
                    return $langCode;
                }
            }
        }

        // Fallback to authenticated user's saved preference if valid
        $userLocale = $request->user()?->locale;
        if (is_string($userLocale) && in_array(strtolower($userLocale), self::ALLOWED_LOCALES, true)) {
            return strtolower($userLocale);
        }

        return self::DEFAULT_LOCALE;
    }

    /**
     * Safely append 'Accept-Language' to the response Vary header without wiping existing values (e.g. Origin).
     */
    private function appendVaryHeader(Response $response): void
    {
        $existing = $response->headers->get('Vary', null);

        $parts = [];
        if (is_string($existing) && trim($existing) !== '') {
            $parts = array_map('trim', explode(',', $existing));
        }

        if (! in_array('Accept-Language', $parts, true)) {
            $parts[] = 'Accept-Language';
        }

        $uniqueParts = array_values(array_unique(array_filter($parts)));

        if (! empty($uniqueParts)) {
            $response->headers->set('Vary', implode(', ', $uniqueParts));
        }
    }
}
