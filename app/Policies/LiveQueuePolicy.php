<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LiveQueue;
use App\Models\User;

class LiveQueuePolicy
{
    /**
     * Determine whether the user can view any queue items.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can view the queue item.
     */
    public function view(User $user, LiveQueue $liveQueue): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner'])
            && $this->hasBranchAccess($user, $liveQueue->branch_id);
    }

    /**
     * Determine whether the user can update the queue item.
     */
    public function update(User $user, LiveQueue $liveQueue): bool
    {
        if (! $this->hasBranchAccess($user, $liveQueue->branch_id)) {
            return false;
        }

        if ($user->hasAnyRole(['clinic_owner', 'receptionist'])) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return $liveQueue->doctor_id === null
                || ($user->id !== null && (string) $user->id === (string) $liveQueue->doctor_id);
        }

        return false;
    }

    /**
     * Determine whether the user can delete the queue item.
     */
    public function delete(User $user, LiveQueue $liveQueue): bool
    {
        if (! $this->hasBranchAccess($user, $liveQueue->branch_id)) {
            return false;
        }

        if ($user->hasAnyRole(['clinic_owner', 'receptionist'])) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return $user->id !== null
                && $liveQueue->doctor_id !== null
                && (string) $user->id === (string) $liveQueue->doctor_id;
        }

        return false;
    }

    /**
     * Determine whether the user can cancel the queue item.
     */
    public function cancel(User $user, LiveQueue $liveQueue): bool
    {
        return $this->hasBranchAccess($user, $liveQueue->branch_id)
            && $user->hasAnyRole(['receptionist', 'clinic_owner']);
    }

    private function hasBranchAccess(User $user, ?string $branchId): bool
    {
        if ($user->hasRole('clinic_owner')) {
            return true;
        }

        return $branchId !== null
            && method_exists($user, 'branches')
            && $user->branches()->where('branches.id', $branchId)->exists();
    }
}
