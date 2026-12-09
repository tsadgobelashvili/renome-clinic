<?php

namespace Tests\Support;

use App\Models\CashboxTransaction;
use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\PartnerPatientPayment;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\Payment;
use App\Models\TreatmentCase;
use App\Models\Visit;
use App\Services\DoctorCompensationCalculator;
use App\Services\PartnerFinanceSummary;
use App\Services\PartnerVisitPaymentRecorder;
use App\Services\SalarySettlementService;
use App\Services\VisitPaymentRouting;
use App\Services\VisitPaymentSubmission;
use App\Support\CashboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class VisitWithoutPaymentScenarios
{
    public const CASES = ['therapy', 'discounted', 'fractional percentage', 'fixed compensation', 'ordinary percentage',
        'editing', 'blocked payments', 'protected payment', 'protected cancelled payment', 'protected allocation', 'protected settlement',
        'separate later payment', 'CT only', 'mixed CT', 'CT insertion', 'clinic forbidden', 'normal Israeli', 'normal clinic'];

    private int $checks = 0;

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new RuntimeException($message);
        }
        $this->checks++;
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException) {
            $this->checks++;

            return;
        }
        throw new RuntimeException('Unsafe operation was accepted');
    }

    public function fixture(bool $mode = true, bool $clinic = false, float $price = 600, string $type = 'percent', float $discount = 0): Visit
    {
        $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Therapy', 'is_active' => true,
            'specialties' => ['therapy', 'tomography'], 'compensation_percentage' => 30,
            'israeli_visit_salary_type' => $type === 'ordinary' ? null : $type,
            'israeli_visit_salary_rate' => $type === 'ordinary' ? null : ($type === 'fixed' ? 75 : 30)]);
        $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Without payment',
            'patient_group_id' => $clinic ? PatientGroup::clinicId() : PatientGroup::israelPartnerId()]);
        $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_type' => 'treatment',
            'visit_date' => today(), 'currency' => 'GEL', 'total_price' => $price,
            'discount_type' => 'percent', 'discount_value' => $discount, 'israeli_without_payment' => $mode]);
        $service = TreatmentCase::create(['name' => 'Synthetic therapy', 'category' => 'therapy', 'is_active' => true]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $service->id, 'quantity' => 1, 'unit_price' => $price, 'currency' => 'GEL']);

        return $visit->fresh();
    }

    private function salary(Visit $visit): array
    {
        return app(DoctorCompensationCalculator::class)->calculate($visit->doctor_id, today()->startOfMonth()->toDateString(), today()->toDateString(),
            patientGroup: $visit->patient->isIsraelPartner() ? 'israel-partner' : 'clinic');
    }

    public function run(string $case): array
    {
        DB::beginTransaction();
        try {
            $normal = in_array($case, ['protected payment', 'protected cancelled payment', 'protected allocation', 'CT only', 'mixed CT', 'clinic forbidden', 'normal Israeli', 'normal clinic']);
            $visit = $this->fixture(! $normal, in_array($case, ['clinic forbidden', 'normal clinic']),
                $case === 'fractional percentage' ? 100.05 : 600, $case === 'fixed compensation' ? 'fixed' : ($case === 'ordinary percentage' ? 'ordinary' : 'percent'),
                $case === 'discounted' ? 10 : 0);
            if ($case === 'clinic forbidden') {
                $this->reject(fn () => $visit->update(['israeli_without_payment' => true]));
                $this->check(! $visit->fresh()->israeli_without_payment, 'Clinic mode persisted');
            } elseif (in_array($case, ['CT only', 'mixed CT', 'CT insertion'])) {
                $ct = TreatmentCase::create(['name' => 'Synthetic CT', 'category' => 'tomography', 'is_active' => true]);
                $add = fn () => $visit->treatmentCaseItems()->create(['treatment_case_id' => $ct->id, 'quantity' => 1, 'unit_price' => 60, 'currency' => 'GEL']);
                if ($case === 'CT insertion') {
                    $this->reject($add);
                } else {
                    if ($case === 'CT only') {
                        $visit->treatmentCaseItems()->delete();
                    }
                    $add();
                    $this->reject(fn () => $visit->fresh()->update(['israeli_without_payment' => true]));
                    $this->check(! $visit->fresh()->israeli_without_payment && $visit->fresh()->remaining_amount > 0, 'CT debt exempted');
                }
            } elseif ($case === 'protected allocation') {
                app(VisitPaymentSubmission::class)->run($visit->patient_id, ['payment_request_key' => (string) Str::uuid()], function ($submission) use ($visit) {
                    $receipt = $visit->patient->partnerPayments()->create(['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()]);
                    DB::table('visit_payment_allocations')->insert(['submission_id' => $submission, 'visit_id' => $visit->id,
                        'partner_patient_payment_id' => $receipt->id, 'bucket' => 'treatment', 'settled_amount' => 100,
                        'currency' => 'GEL', 'obligation_snapshot' => '{}', 'created_at' => now()]);

                    return $visit;
                });
                $before = PartnerPatientPayment::sole()->getRawOriginal();
                $this->reject(fn () => $visit->update(['israeli_without_payment' => true]));
                $this->check(PartnerPatientPayment::sole()->getRawOriginal() === $before && ! $visit->fresh()->israeli_without_payment, 'Allocated receipt was ignored');
            } elseif (in_array($case, ['normal Israeli', 'normal clinic', 'protected payment', 'protected cancelled payment'])) {
                if ($case === 'normal clinic') {
                    $key = (string) Str::uuid();
                    app(VisitPaymentSubmission::class)->run($visit->patient_id, ['payment_request_key' => $key], function ($submission) use ($visit) {
                        app(VisitPaymentRouting::class)->post($visit, ['amount' => 100], [['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash']], $submission);

                        return $visit;
                    });
                    $this->check(Payment::count() === 1 && PartnerPatientPayment::count() === 0, 'Clinic routing changed');
                    $this->check($visit->fresh()->remaining_amount === 500.0, 'Clinic debt changed');
                } else {
                    // Historical Israeli receipts retain the same mode-change protection.
                    $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 100,
                        'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()]);
                    $this->check(PartnerPatientPayment::count() === 1 && Payment::count() === 0, 'Historical Israeli receipt changed');
                    if ($case !== 'normal Israeli') {
                        if ($case === 'protected cancelled payment') {
                            PartnerPatientPayment::sole()->delete();
                        }
                        $old = PartnerPatientPayment::withTrashed()->sole()->getRawOriginal();
                        $this->reject(fn () => $visit->update(['israeli_without_payment' => true]));
                        $this->check(PartnerPatientPayment::withTrashed()->sole()->getRawOriginal() === $old, 'Historical payment changed');
                    }
                }
            } else {
                if ($case === 'editing') {
                    $visit->update(['israeli_without_payment' => false]);
                    $this->check(! $visit->fresh()->israeli_without_payment, 'Mode did not disable');
                    $visit->update(['israeli_without_payment' => true, 'comment' => 'Synthetic edit']);
                    $this->check($visit->fresh()->comment === 'Synthetic edit', 'Visit edit lost');
                }
                if ($case === 'blocked payments') {
                    $this->reject(fn () => $visit->payments()->create(['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash', 'payment_date' => today()]));
                    $this->reject(fn () => $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 100,
                        'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()]));
                    $this->reject(fn () => app(PartnerVisitPaymentRecorder::class)->record($visit->patient,
                        [['amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash']], visitId: $visit->id, requestKey: (string) Str::uuid()));
                    $this->check(DB::table('visit_payment_submissions')->count() === 0, 'Rejected request claim persisted');
                }
                $salary = $this->salary($visit);
                $row = $salary['details'][0];
                $expected = match ($case) {
                    'discounted' => 162.0, 'fractional percentage' => 30.02, 'fixed compensation' => 75.0, default => 180.0
                };
                $this->check($row['doctor_share'] === $expected, 'Wrong Israeli compensation: '.json_encode($row));
                $this->check($row['paid_total'] === 0.0 && $row['outstanding_total'] === 0.0, 'Salary pretends payment/debt');
                $this->check(array_sum(array_column($row['items'], 'doctor_share')) === $expected, 'Line shares do not match');
                $this->check($visit->fresh()->paid_amount === 0.0 && $visit->fresh()->remaining_amount === 0.0, 'Actual payment or debt is nonzero');
                $this->check($visit->fresh()->payment_status === 'without_payment', 'Falsely marked paid');
                $this->check($visit->fresh()->total_price === ($case === 'fractional percentage' ? '100.05' : '600.00'), 'Treatment price lost');
                $this->check(Payment::count() === 0 && PartnerPatientPayment::count() === 0 && FinanceTransaction::count() === 0
                    && PartnerFinanceTransaction::count() === 0 && CashboxTransaction::count() === 0
                    && DB::table('bank_transactions')->count() === 0, 'Fictitious financial movement');
                $this->check(app(PartnerFinanceSummary::class)->currentCashTotals()['GEL'] === 0.0
                    && app(CashboxManager::class)->physicalCashBalances()['GEL'] === 0.0, 'Cash changed');
                $this->check($visit->patient->getFinancialSummariesByCurrency() === [], 'Israeli patient debt exposed');
                if (in_array($case, ['protected settlement', 'separate later payment'])) {
                    $settlement = app(SalarySettlementService::class)->settle($visit->doctor_id, today()->startOfMonth()->toDateString(), today()->toDateString(),
                        30, auth()->id(), patientGroup: 'israel-partner', israeliLabOnly: true, deferIsraeliPayment: true)[0];
                    $this->check((float) $settlement->salary_total === 180.0, 'Snapshot differs from preview');
                    $snapshot = $settlement->items->sole()->getRawOriginal();
                    if ($case === 'separate later payment') {
                        $visit->patient->partnerPayments()->create(['amount' => 600, 'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()]);
                        $this->check($this->salary($visit)['details'] === [], 'Salary accrued a second time');
                        $this->check($visit->fresh()->paid_amount === 0.0, 'Separate receipt allocated to no-payment visit');
                        $this->check(app(PartnerFinanceSummary::class)->currentCashTotals()['GEL'] === 600.0
                            && app(CashboxManager::class)->physicalCashBalances()['GEL'] === 0.0, 'Separate receipt routed incorrectly');
                    }
                    $this->reject(fn () => $visit->update(['israeli_without_payment' => false]));
                    $this->check($settlement->items()->sole()->getRawOriginal() === $snapshot, 'Historical salary snapshot changed');
                }
            }

            return ['case' => $case, 'checks' => $this->checks];
        } finally {
            DB::rollBack();
        }
    }
}
