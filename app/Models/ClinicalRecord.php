<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class ClinicalRecord extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['request_key', 'payload_hash', 'content_fingerprint'];

    protected function casts(): array { return ['treatment_date' => 'date', 'version' => 'integer']; }
    protected static function booted(): void
    {
        static::deleting(fn () => throw ValidationException::withMessages(['record' => __('clinical.no_delete')]));
    }
    public function patient(): BelongsTo { return $this->belongsTo(Patient::class); }
    public function doctor(): BelongsTo { return $this->belongsTo(Doctor::class); }
    public function treatingEmployee(): BelongsTo { return $this->belongsTo(Employee::class, 'treating_employee_id'); }
    public function getTreatingDoctorAttribute(): Doctor|Employee|null { return $this->treating_employee_id ? $this->treatingEmployee : $this->doctor; }
    public function getTreatingDoctorKeyAttribute(): int|string|null { return $this->treating_employee_id ? 'employee:'.$this->treating_employee_id : $this->doctor_id; }
    public function author(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function modifier(): BelongsTo { return $this->belongsTo(User::class, 'updated_by'); }
    public function procedures(): HasMany { return $this->hasMany(ClinicalProcedure::class)->orderBy('sort_order')->orderBy('id'); }
    public function audits(): HasMany { return $this->hasMany(ClinicalRecordAudit::class)->orderBy('id'); }
}
