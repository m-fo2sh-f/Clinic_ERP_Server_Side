<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

$authorizeTenantBranchChannel = static function (User $user, string $branchId): bool {
    if (! function_exists('tenancy') || ! tenancy()->initialized) {
        return false;
    }

    if (! (bool) (tenant('is_active') ?? true)) {
        return false;
    }

    if (! (bool) ($user->is_active ?? true)) {
        return false;
    }

    $tenantId = tenant('id');
    if (! empty($user->tenant_id) && (string) $user->tenant_id !== (string) $tenantId) {
        return false;
    }

    if (! Branch::whereKey($branchId)->exists()) {
        return false;
    }

    if (function_exists('setPermissionsTeamId')) {
        setPermissionsTeamId($tenantId);
    }

    if ($user->hasRole('clinic_owner')) {
        return true;
    }

    if (! $user->hasAnyRole(['doctor', 'receptionist'])) {
        return false;
    }

    return $user->branches()->where('branches.id', $branchId)->exists();
};

// 🎯 قناة طابور الانتظار الحي الخاصة بالفرع (Live Queue Private Channel)
Broadcast::channel('live-queue.{branchId}', function (User $user, string $branchId) use ($authorizeTenantBranchChannel): bool {
    return $authorizeTenantBranchChannel($user, $branchId);
});

// 🎯 قناة التحديثات العامة للفرع (Branch Private Channel)
Broadcast::channel('branch.{branchId}', function (User $user, string $branchId) use ($authorizeTenantBranchChannel): bool {
    return $authorizeTenantBranchChannel($user, $branchId);
});

Broadcast::channel('App.Models.User.{id}', function (User $user, string|int $id): bool {
    if (! (bool) ($user->is_active ?? true)) {
        return false;
    }

    if (function_exists('tenancy') && tenancy()->initialized) {
        if (! (bool) (tenant('is_active') ?? true)) {
            return false;
        }

        if (! empty($user->tenant_id) && (string) $user->tenant_id !== (string) tenant('id')) {
            return false;
        }
    }

    return $user->id !== null && $id !== null && (string) $user->id === (string) $id;
});
