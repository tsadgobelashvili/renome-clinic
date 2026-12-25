<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class SalarySettlementItem extends Model
{
    protected static function booted(): void
    {
        $protectManualSnapshot = function (self $item): void {
            if ($item->getRawOriginal('manual_case_snapshot') !== null || $item->getRawOriginal('incremental_procedure_id') !== null) {
                throw ValidationException::withMessages(['manual_case_amounts' => __('salary-payout.immutable')]);
            }
        };
        static::updating($protectManualSnapshot);
        static::deleting($protectManualSnapshot);
    }

    protected $fillable = [
        'manual_lab_case_id', 'manual_case_snapshot', 'incremental_procedure_id',
        'salary_settlement_id', 'visit_id', 'visit_treatment_case_id', 'lab_main_work_id',
        'quantity_snapshot', 'unit_rate_snapshot',
        'revenue', 'direct_expense', 'salary_base', 'doctor_share',
        'salary_percentage_snapshot',
        'total_value_snapshot', 'paid_amount_snapshot', 'outstanding_amount_snapshot',
        'expense_snapshot', 'base_snapshot', 'doctor_share_snapshot', 'patient_group_slug',
        'is_full_discount_snapshot', 'potential_doctor_share_snapshot', 'salary_approved',
    ];

    protected function casts(): array
    {
        return [
            'manual_case_snapshot' => 'array',
            'revenue' => 'decimal:2',
            'direct_expense' => 'decimal:2',
            'salary_base' => 'decimal:2',
            'salary_percentage_snapshot' => 'decimal:2',
            'unit_rate_snapshot' => 'decimal:2',
            'doctor_share' => 'decimal:2',
            'total_value_snapshot' => 'decimal:2',
            'paid_amount_snapshot' => 'decimal:2',
            'outstanding_amount_snapshot' => 'decimal:2',
            'expense_snapshot' => 'decimal:2',
            'base_snapshot' => 'decimal:2',
            'doctor_share_snapshot' => 'decimal:2',
            'is_full_discount_snapshot' => 'boolean',
            'potential_doctor_share_snapshot' => 'decimal:2',
            'salary_approved' => 'boolean',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(SalarySettlement::class, 'salary_settlement_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function visitTreatmentCase(): BelongsTo
    {
        return $this->belongsTo(VisitTreatmentCase::class);
    }

    public function labMainWork(): BelongsTo
    {
        return $this->belongsTo(LabMainWork::class);
    }

    public function incrementalProcedure(): BelongsTo { return $this->belongsTo(VisitTreatmentCase::class,'incremental_procedure_id'); }
    public function receiptAllocation(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(ClinicCompensationAllocation::class); }
    public function getSourceProcedureIdAttribute(): ?int { return $this->visit_treatment_case_id ?? $this->incremental_procedure_id; }
}
