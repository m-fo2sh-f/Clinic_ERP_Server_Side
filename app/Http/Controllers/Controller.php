<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    use AuthorizesRequests;

    /**
     * Verify that the authenticated user has authorization to access the specified branch ID.
     */
    protected function authorizeBranchAccess(?User $user, string|int $branchId): void
    {
        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if (! Branch::whereKey($branchId)->exists()) {
            abort(404, 'Branch not found.');
        }

        if ($user->hasRole('clinic_owner')) {
            return;
        }

        if (method_exists($user, 'branches') && ! $user->branches()->where('branches.id', $branchId)->exists()) {
            abort(403, 'You are not authorized to access this branch.');
        }
    }
}
