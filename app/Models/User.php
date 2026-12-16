<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\Rule;

#[Fillable(['name', 'email', 'password', 'role', 'locale', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_LAB_TECHNICIAN = 'lab_technician';

    public const ROLE_ADMINISTRATOR = 'administrator';
    public const ROLE_ASSISTANT = 'assistant';
    public const ROLE_CLINICAL = 'clinical';

    public const ROLES = [self::ROLE_OWNER, self::ROLE_ADMINISTRATOR, self::ROLE_LAB_TECHNICIAN, self::ROLE_ASSISTANT,self::ROLE_CLINICAL];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            validator(['role' => $user->role], ['role' => ['required', Rule::in(self::ROLES)]])->validate();
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if($this->isClinicalUser())return $this->hasClinicalAccess();
        return (bool) $this->is_active && in_array($this->role, [
            self::ROLE_OWNER,
            self::ROLE_ADMINISTRATOR,
            self::ROLE_LAB_TECHNICIAN,
            self::ROLE_ASSISTANT,
        ], true);
    }

    public function canViewSalaryHistory(): bool
    {
        return $this->canManageOwnerModules();
    }

    public function canManageOwnerModules(): bool
    {
        return $this->is_active && $this->isOwner();
    }

    public function canManageClinicOperations(): bool
    {
        return $this->is_active && ($this->isOwner() || $this->isAdministrator());
    }

    public function canAccessLab(): bool
    {
        return $this->is_active && in_array($this->role, [self::ROLE_OWNER, self::ROLE_LAB_TECHNICIAN], true);
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    public function isAdministrator(): bool
    {
        return $this->role === self::ROLE_ADMINISTRATOR;
    }

    public function isLabTechnician(): bool
    {
        return $this->role === self::ROLE_LAB_TECHNICIAN;
    }

    public function isAssistant(): bool { return $this->role === self::ROLE_ASSISTANT; }
    public function isClinicalUser(): bool {return $this->role===self::ROLE_CLINICAL;}
    public function clinicalAccess(): HasOne {return $this->hasOne(ClinicalUserAccess::class);}
    public function hasClinicalAccess(): bool {
        if(!$this->is_active||!$this->isClinicalUser())return false;
        $a=$this->clinicalAccess()->where('enabled',true)->first();
        return $a && ($a->doctor_id ? Doctor::whereKey($a->doctor_id)->where('is_active',true)->exists() : Employee::whereKey($a->employee_id)->where('is_active',true)->where('user_id',$this->id)->whereHas('position',fn($q)=>$q->assistant())->exists());
    }
    public function canViewClinicalHistory(): bool { return $this->is_active && ($this->isOwner() || $this->isAdministrator() || $this->isAssistant() || $this->hasClinicalAccess()); }
    public function canWriteClinicalHistory(): bool { return $this->is_active && ($this->isOwner() || $this->isAssistant() || $this->hasClinicalAccess()); }

    public function labWorkItems(): HasMany
    {
        return $this->hasMany(LabWorkItem::class, 'technician_id');
    }

    public function modeledLabCases(): HasMany
    {
        return $this->hasMany(LabCase::class, 'modeled_by');
    }

    public function milledLabCases(): HasMany
    {
        return $this->hasMany(LabCase::class, 'milled_by');
    }
}
