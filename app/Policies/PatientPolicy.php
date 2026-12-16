<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

class PatientPolicy extends ClinicalOperationsPolicy
{
    public function viewAny(User $user): bool { return $user->canViewClinicalHistory(); }
    public function view(User $user, \Illuminate\Database\Eloquent\Model $record): bool { return $user->canViewClinicalHistory() && (!$user->isClinicalUser() || ($user->hasClinicalAccess()&&$record->isIsraelPartner())); }
    public function exportHistory(User $user, Patient $record): bool
    {
        return $user->canManageClinicOperations();
    }
    public function exportClinicalHistory(User $user, Patient $record): bool
    {
        return $user->canWriteClinicalHistory() && $this->view($user, $record);
    }

}
