<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use RuntimeException;

trait ReadOnlyInTenantContext
{
    /**
     * Prevent central reference models from being mutated while a tenant context is initialized.
     */
    public static function bootReadOnlyInTenantContext(): void
    {
        $guard = static function ($model): void {
            if (function_exists('tenancy') && tenancy()->initialized) {
                throw new RuntimeException(
                    sprintf('Model [%s] is read-only inside an initialized tenant context.', static::class)
                );
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::saving($guard);
        static::deleting($guard);
    }
}
