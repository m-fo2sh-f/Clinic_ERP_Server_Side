<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    /**
     * Determine whether the user can view any appointments.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can view the appointment.
     */
    public function view(User $user, Appointment $appointment): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner'])
            && $this->hasBranchAccess($user, $appointment->branch_id);
    }

    /**
     * Determine whether the user can create appointments.
     */
    public function create(User $user): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can update the appointment.
     */
    public function update(User $user, Appointment $appointment): bool
    {
        if (! $this->hasBranchAccess($user, $appointment->branch_id)) {
            return false;
        }

        if ($user->hasAnyRole(['clinic_owner', 'receptionist'])) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return $appointment->doctor_id === null
                || ($user->id !== null && (string) $user->id === (string) $appointment->doctor_id);
        }

        return false;
    }

    /**
     * Determine whether the user can delete the appointment.
     */
    public function delete(User $user, Appointment $appointment): bool
    {
        if (! $this->hasBranchAccess($user, $appointment->branch_id)) {
            return false;
        }

        if ($user->hasAnyRole(['clinic_owner', 'receptionist'])) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return $user->id !== null
                && $appointment->doctor_id !== null
                && (string) $user->id === (string) $appointment->doctor_id;
        }

        return false;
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
