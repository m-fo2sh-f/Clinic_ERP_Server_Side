<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Encounter;
use App\Models\User;

class EncounterPolicy
{
    /**
     * Determine whether the user can view any encounters.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can view the encounter.
     */
    public function view(User $user, Encounter $encounter): bool
    {
        if (! $user->hasAnyRole(['doctor', 'clinic_owner'])) {
            return false;
        }

        if ($user->hasRole('clinic_owner')) {
            return true;
        }

        return $this->ownsEncounter($user, $encounter) && $this->hasBranchAccess($user, $encounter->branch_id);
    }

    /**
     * Determine whether the user can complete the encounter.
     */
    public function complete(User $user, Encounter $encounter): bool
    {
        if (! $user->hasAnyRole(['doctor', 'clinic_owner'])) {
            return false;
        }

        if ($user->hasRole('clinic_owner')) {
            return true;
        }

        return $this->ownsEncounter($user, $encounter) && $this->hasBranchAccess($user, $encounter->branch_id);
    }

    /**
     * Determine whether the user can abandon the encounter.
     */
    public function abandon(User $user, Encounter $encounter): bool
    {
        if (! $user->hasAnyRole(['doctor', 'clinic_owner'])) {
            return false;
        }

        if ($user->hasRole('clinic_owner')) {
            return true;
        }

        return $this->ownsEncounter($user, $encounter) && $this->hasBranchAccess($user, $encounter->branch_id);
    }

    private function ownsEncounter(User $user, Encounter $encounter): bool
    {
        return $user->id !== null
            && $encounter->doctor_id !== null
            && (string) $user->id === (string) $encounter->doctor_id;
    }

    private function hasBranchAccess(User $user, ?string $branchId): bool
    {
        return $branchId !== null
            && method_exists($user, 'branches')
            && $user->branches()->where('branches.id', $branchId)->exists();
    }
}
