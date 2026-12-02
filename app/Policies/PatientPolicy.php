<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

class PatientPolicy
{
    /**
     * Determine whether the user can view any patients.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can view the patient demographics.
     */
    public function view(User $user, Patient $patient): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can view full clinical medical history (PHI).
     */
    public function viewClinicalHistory(User $user, Patient $patient): bool
    {
        return $user->hasAnyRole(['doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can create patients.
     */
    public function create(User $user): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can update the patient.
     */
    public function update(User $user, Patient $patient): bool
    {
        return $user->hasAnyRole(['receptionist', 'doctor', 'clinic_owner']);
    }

    /**
     * Determine whether the user can delete the patient record.
     */
    public function delete(User $user, Patient $patient): bool
    {
        return $user->hasRole('clinic_owner');
    }
}
