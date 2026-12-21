<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Read-only union projection; never an alternative source of clinical or financial records. */
class ClinicalHistoryEntry extends Model
{
    protected $table = 'clinical_history';
    protected $primaryKey = 'entry_key';
    public $incrementing = false;
    public $timestamps = false;
    protected $keyType = 'string';
    protected function casts(): array { return ['treatment_date' => 'date']; }
    public function patient(): BelongsTo { return $this->belongsTo(Patient::class); }
    public function doctor(): BelongsTo { return $this->belongsTo(Doctor::class); }
    public function treatingEmployee(): BelongsTo { return $this->belongsTo(Employee::class, 'treating_employee_id'); }
    public function getTreatingDoctorAttribute(): Doctor|Employee|null { return $this->treating_employee_id ? $this->treatingEmployee : $this->doctor; }
    public function getTreatingDoctorKeyAttribute(): int|string|null { return $this->treating_employee_id ? 'employee:'.$this->treating_employee_id : $this->doctor_id; }
    public function author(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function clinicalRecord(): BelongsTo { return $this->belongsTo(ClinicalRecord::class, 'source_id'); }
    public function save(array $options = []) { throw new LogicException('Read-only clinical history projection.'); }
    public function delete() { throw new LogicException('Read-only clinical history projection.'); }
}
