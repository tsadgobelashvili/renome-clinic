<?php
namespace App\Policies;

use App\Models\User;

class ClinicalOptionPolicy extends RecordPolicy
{
    protected function canManage(User $user): bool { return $user->canManageOwnerModules(); }
    protected function canDestroy(User $user): bool { return false; }
}
