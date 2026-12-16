<?php
namespace App\Policies;

use App\Models\User;

class ClinicalRecordPolicy extends RecordPolicy
{
    protected function canManage(User $user): bool { return $user->canWriteClinicalHistory(); }
    protected function canDestroy(User $user): bool { return false; }
    public function viewAny(User $user): bool { return $user->canViewClinicalHistory(); }
    public function view(User $user, \Illuminate\Database\Eloquent\Model $record): bool { return $user->canViewClinicalHistory() && (!$user->isClinicalUser() || $record->patient?->isIsraelPartner()); }
    public function audit(User $user, \Illuminate\Database\Eloquent\Model $record): bool { return $user->is_active && $user->isOwner(); }
    public function update(User $user, \Illuminate\Database\Eloquent\Model $record): bool
    {
        return $user->is_active && ($user->isOwner() || ($user->hasClinicalAccess() && $record->created_by===$user->id && $record->patient?->isIsraelPartner()));
    }
}
