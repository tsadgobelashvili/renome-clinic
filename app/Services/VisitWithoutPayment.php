<?php

namespace App\Services;

use App\Models\PartnerPatientPayment;
use App\Models\Patient;
use App\Models\SalarySettlementItem;
use App\Models\TreatmentCase;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** An explicit non-receipt mode. Never simulates a payment, discount, or financial movement. */
final class VisitWithoutPayment
{
    public function eligible(array $data): bool
    {
        if (empty($data['patient_id']) || ($data['visit_type'] ?? 'treatment') !== 'treatment') {
            return false;
        }
        $ids = collect($data['treatmentCaseItems'] ?? [])->pluck('treatment_case_id')->filter();

        return Patient::whereKey($data['patient_id'])->whereHas('patientGroup', fn ($query) => $query->where('slug', 'israel-partner'))->exists()
            && ($ids->isEmpty() || ! TreatmentCase::whereKey($ids)->where('category', 'tomography')->exists());
    }

    public function validateForm(array $data, ?array $pending = null): void
    {
        if (empty($data['israeli_without_payment'])) {
            return;
        }
        if (! $this->eligible($data)) {
            $this->reject('ineligible');
        }
        if (collect($data['paymentSplits'] ?? [])->contains(fn ($row) => (float) ($row['amount'] ?? 0) > 0)
            || (float) ($pending['amount'] ?? 0) > 0 || filled($pending['products'] ?? [])) {
            $this->reject('confirm_clear');
        }
    }

    /** Caller holds the Israeli anchor, doctor, then visit row until the save commits. */
    public function validateVisit(Visit $visit, ?Visit $stored): void
    {
        if ($stored && (bool) $stored->israeli_without_payment !== (bool) $visit->israeli_without_payment) {
            if ($stored->payments()->withTrashed()->exists()
                || PartnerPatientPayment::withTrashed()->where('visit_id', $stored->id)->exists()
                || DB::table('visit_payment_allocations')->where('visit_id', $stored->id)->exists()
                || SalarySettlementItem::where('visit_id', $stored->id)
                    ->whereHas('settlement', fn ($q) => $q->where('status', 'confirmed'))->exists()) {
                $this->reject('protected');
            }
        }
        if ($visit->israeli_without_payment && (! $this->eligible($visit->getAttributes())
            || ($visit->exists && $visit->treatmentCaseItems()->whereHas('treatmentCase', fn ($q) => $q->where('category', 'tomography'))->exists()))) {
            $this->reject('ineligible');
        }
    }

    public function assertPaymentAllowed(?Visit $visit): void
    {
        if ($visit?->israeli_without_payment) {
            $this->reject('payment_blocked');
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['israeli_without_payment' => __('visit-without-payment.'.$message)]);
    }
}
