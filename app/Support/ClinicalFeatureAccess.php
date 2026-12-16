<?php
namespace App\Support;

use App\Models\User;

/** Temporary development isolation; underlying role permissions remain unchanged. */
final class ClinicalFeatureAccess
{
    public static function allows(User $user): bool { return $user->is_active && ($user->isOwner()||$user->hasClinicalAccess()); }
}
