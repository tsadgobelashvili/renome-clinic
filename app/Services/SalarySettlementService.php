<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\EmployeeAdvanceEntry;
use App\Models\LabMainWork;
use App\Models\OwnerSalaryShare;
use App\Models\PatientGroup;
use App\Models\SalarySettlement;
use App\Models\SalarySettlementItem;
use App\Models\VisitTreatmentCase;
use App\Support\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalarySettlementService
{
    public function __construct(
        private readonly DoctorCompensationCalculator $calculator,
        private readonly FinanceUsdUsageService $finance,
        private readonly IsraeliSalaryCarryService $carry,
    ) {}

    /** @return array<int, SalarySettlement> */
    public function settle(
        int $doctorId,
        string $from,
        string $until,
        float $percentage,
        ?int $userId,
        ?int $cutoffVisitId = null,
        string $patientGroup = DoctorCompensationCalculator::GROUP_ALL,
        ?string $paymentCurrency = null,
        ?float $exchangeRate = null,
        ?float $actualPaidUsd = null,
        ?array $selectedLabWorkIds = null,
        bool $israeliLabOnly = false,
        array $approvedFullDiscountItemIds = [],
        ?int $clinicPayrollCycleId = null,
        bool $deferIsraeliPayment = false,
        array $manualCaseAmounts = [],
        array $selectedManualCaseIds = [],
        ?array $selectedVisitIds = null,
    ): array {
        abort_if($deferIsraeliPayment && ($patientGroup !== PatientGroup::ISRAEL_PARTNER_SLUG || ! $israeliLabOnly), 422);
        abort_if($clinicPayrollCycleId !== null && $patientGroup !== PatientGroup::CLINIC_SLUG, 422);

        if ($percentage < 0 || $percentage > 100 || ($percentage === 0.0 && ! ($israeliLabOnly && $patientGroup === PatientGroup::ISRAEL_PARTNER_SLUG))) {
            throw ValidationException::withMessages([
                'percentage' => 'ხელფასის დასაფიქსირებლად ექიმის პროცენტი უნდა იყოს 0-ზე მეტი და მაქსიმუმ 100.',
            ]);
        }

        abort_if(($selectedManualCaseIds !== [] || $manualCaseAmounts !== []) && $patientGroup !== PatientGroup::ISRAEL_PARTNER_SLUG, 422);

        $requestedVisitSelection = $selectedVisitIds !== null;
        if ($requestedVisitSelection) {
            validator(['selected_visit_ids' => $selectedVisitIds], ['selected_visit_ids' => 'array', 'selected_visit_ids.*' => 'integer|min:1|distinct'])->validate();
            $selectedVisitIds = array_map('intval', $selectedVisitIds);
        }
        return DB::transaction(function () use ($doctorId, $from, $until, $percentage, $userId, $cutoffVisitId, $patientGroup, $paymentCurrency, $exchangeRate, $actualPaidUsd, $selectedLabWorkIds, $israeliLabOnly, $approvedFullDiscountItemIds, $clinicPayrollCycleId, $deferIsraeliPayment, $manualCaseAmounts, $selectedManualCaseIds, $selectedVisitIds, $requestedVisitSelection): array {
            if ($patientGroup !== PatientGroup::CLINIC_SLUG) {
                IsraeliFinanceBalanceLock::acquire();
            }
            // Serialize payouts and undo, including generated Owner Split counterparts.
            Doctor::query()->where(fn ($query) => $query->whereKey($doctorId)->orWhereNotNull('owner_split_key'))
                ->orderBy('id')->lockForUpdate()->get();
            if (ClinicReceiptCompensation::enabled() && in_array($patientGroup,[PatientGroup::CLINIC_SLUG,DoctorCompensationCalculator::GROUP_ALL],true)) {
                // Parent visit first: the same order used by patient payment/correction workflows.
                // Bound the request to locked visits; newly arriving work waits for the next review.
                $locked = $this->calculator->eligibleVisitsQuery($doctorId,$from,$until,$patientGroup)
                    ->when($selectedVisitIds !== null,fn ($q)=>$q->whereKey($selectedVisitIds))->orderBy('id')->lockForUpdate()->pluck('id')->all();
                if (! $requestedVisitSelection) $selectedVisitIds = $locked;
                VisitTreatmentCase::whereIn('visit_id',$locked)->orderBy('id')->lockForUpdate()->get();
                \App\Models\DirectExpense::whereIn('visit_treatment_case_id',VisitTreatmentCase::whereIn('visit_id',$locked)->select('id'))
                    ->orderBy('id')->lockForUpdate()->get();
                \App\Models\TreatmentCase::whereIn('id',VisitTreatmentCase::whereIn('visit_id',$locked)->select('treatment_case_id'))
                    ->orderBy('id')->lockForUpdate()->get();
                \App\Models\Payment::withTrashed()->whereIn('visit_id',$locked)->orderBy('id')->lockForUpdate()->get();
            }
            if ($selectedVisitIds !== null && $requestedVisitSelection) {
                validator(['selected_visit_ids' => $selectedVisitIds], ['selected_visit_ids' => 'array', 'selected_visit_ids.*' => 'integer|min:1|distinct'])->validate();
                $selectedVisitIds = array_map('intval', $selectedVisitIds);
                $available = $this->calculator->calculate($doctorId, $from, $until, $percentage, $cutoffVisitId, $patientGroup, $selectedLabWorkIds, $israeliLabOnly, $approvedFullDiscountItemIds);
                $eligible = collect($available['details'])->where('source_type', 'visit')->pluck('visit_id')->map(fn ($id) => (int) $id)->all();
                if (array_diff($selectedVisitIds, $eligible)) {
                    throw ValidationException::withMessages(['selected_visit_ids' => 'არჩეული ვიზიტი აღარ არის ხელმისაწვდომი. განაახლეთ სია.']);
                }
            }
            $manual = app(IsraeliManualLabSalaryCases::class);
            $manual->lockGroups($selectedManualCaseIds);
            $manual->approve(Doctor::findOrFail($doctorId), $from, $until, $selectedManualCaseIds, $manualCaseAmounts, $userId);
            $report = $this->calculator->calculate($doctorId, $from, $until, $percentage, $cutoffVisitId, $patientGroup, $selectedLabWorkIds, $israeliLabOnly, $approvedFullDiscountItemIds, $manualCaseAmounts, $selectedManualCaseIds, selectedVisitIds: $selectedVisitIds);
            if (!$requestedVisitSelection && ClinicReceiptCompensation::enabled()
                && in_array($patientGroup,[PatientGroup::CLINIC_SLUG,DoctorCompensationCalculator::GROUP_ALL],true)) {
                // Default finalization quarantines review visits; an explicitly
                // supplied blocked selection still fails independently below.
                $report['details'] = collect($report['details'])->filter(fn($row)=>
                    $row['source_type'] !== 'visit' || (empty($row['owner_review_reasons']) && empty($row['historical_rounding_information'])))->values()->all();
                $selectedVisitIds = collect($report['details'])->where('source_type','visit')->pluck('visit_id')->all();
            }
            if (collect($report['details'])->contains(fn ($row)=>!empty($row['owner_review_reasons']))) {
                throw ValidationException::withMessages(['payroll'=>__('clinic-compensation.review')]);
            }
            $report = $this->calculator->finalizableClinicReport($report);
            $items = collect($report['details'])->flatMap(fn (array $row): array => $row['items']);
            $visitItemIds = $items->where('source_type', 'visit')->pluck('id')->all();
            $labItemIds = $items->where('source_type', 'lab')->pluck('id')->all();
            $incomingShareIds = collect($report['owner_split_income'])->pluck('id')->all();
            if ($visitItemIds === [] && $labItemIds === [] && $incomingShareIds === []) {
                throw ValidationException::withMessages(['settlement' => 'არჩეულ პერიოდში დაუხურავი სამუშაო არ მოიძებნა.']);
            }

            VisitTreatmentCase::query()->whereKey($visitItemIds)->lockForUpdate()->get();
            LabMainWork::query()->whereKey($labItemIds)->lockForUpdate()->get();
            OwnerSalaryShare::query()->whereKey($incomingShareIds)->lockForUpdate()->get();
            $report = $this->calculator->finalizableClinicReport($this->calculator->calculate($doctorId, $from, $until, $percentage, $cutoffVisitId, $patientGroup, $selectedLabWorkIds, $israeliLabOnly, $approvedFullDiscountItemIds, $manualCaseAmounts, $selectedManualCaseIds, selectedVisitIds: $selectedVisitIds));
            $rowsByKey = collect($report['details'])->groupBy(fn (array $row): string => $row['patient_group_slug'].'|'.$row['currency']);
            $sharesByKey = collect($report['owner_split_income'])->groupBy(fn (array $share): string => $share['patient_group_slug'].'|'.$share['currency']);

            if ($actualPaidUsd !== null && $rowsByKey->keys()->merge($sharesByKey->keys())->unique()
                ->filter(fn (string $key): bool => str_starts_with($key, PatientGroup::ISRAEL_PARTNER_SLUG.'|'))->count() > 1) {
                throw ValidationException::withMessages(['actual_paid_usd' => 'Finalize each Israeli salary basis currency separately when entering an actual USD payment.']);
            }

            return $rowsByKey->keys()->merge($sharesByKey->keys())->unique()->map(
                function (string $key) use ($rowsByKey, $sharesByKey, $doctorId, $from, $until, $percentage, $userId, $paymentCurrency, $exchangeRate, $actualPaidUsd, $clinicPayrollCycleId, $deferIsraeliPayment): SalarySettlement {
                    $rows = $rowsByKey->get($key, collect());
                    $incomingShares = $sharesByKey->get($key, collect());
                    [$groupSlug, $currency] = explode('|', $key, 2);
                    $normalMinor = $rows->sum(fn ($row)=>CompensationAllocation::minor($row['doctor_share']));
                    $incomingMinor = $incomingShares->sum(fn ($row)=>CompensationAllocation::minor($row['amount']));
                    $normalSalary = $normalMinor/100.0;
                    $incomingSalary = $incomingMinor/100.0;
                    $salaryTotal = ($normalMinor+$incomingMinor)/100.0;
                    $advanceAllocation = app(EmployeeAdvanceService::class)->doctorSalaryAllocation($doctorId, $currency, $salaryTotal, true);
                    $advanceApplied = array_sum($advanceAllocation);
                    $payable = round($salaryTotal - $advanceApplied, 2);
                    $payment = $deferIsraeliPayment ? ['payment_currency' => null, 'payment_exchange_rate' => null, 'payment_amount' => null] : $this->paymentSnapshot($groupSlug, $currency, $payable, $paymentCurrency, $exchangeRate);
                    $payment = $this->withCarrySnapshot($doctorId, $currency, $payable, $payment, $actualPaidUsd);

                    $method = $groupSlug === PatientGroup::CLINIC_SLUG ? (Doctor::findOrFail($doctorId)->clinic_salary_payment_method ?? 'bank_transfer') : null;
                    validator(['method' => $method], ['method' => 'nullable|in:cash,bank_transfer'])->validate();
                    $settlement = SalarySettlement::query()->create([
                        'uses_allocations' => $deferIsraeliPayment,
                        'israeli_payment_method' => $deferIsraeliPayment ? (Doctor::findOrFail($doctorId)->israeli_salary_payment_method ?? 'cash') : null,
                        'clinic_payment_method' => $method,
                        'clinic_payroll_cycle_id' => $clinicPayrollCycleId,
                        'doctor_id' => $doctorId,
                        'period_start' => $from,
                        'period_end' => $until,
                        'settled_at' => now(),
                        'currency' => $currency,
                        ...$payment,
                        'patient_group_slug' => $groupSlug,
                        'performed_total' => round((float) $rows->sum(fn ($row)=>!empty($row['receipt_based'])
                            ? $row['incremental_performed_total']
                            : $row[$groupSlug === PatientGroup::ISRAEL_PARTNER_SLUG ? 'work_total' : 'total_value']), 2),
                        'paid_amount' => round((float) $rows->sum('paid_total'), 2),
                        'outstanding_amount' => round((float) $rows->sum('outstanding_total'), 2),
                        'direct_expense_total' => round((float) $rows->sum('expense_total'), 2),
                        'base_total' => round((float) $rows->sum('base_total'), 2),
                        'percentage' => $percentage,
                        'normal_salary_total' => $normalSalary,
                        'owner_split_received_total' => $incomingSalary,
                        'salary_total' => $salaryTotal,
                        'salary_advance_applied' => $advanceApplied,
                        'status' => 'confirmed',
                        'created_by' => $userId,
                    ]);

                    app(EmployeeAdvanceService::class)->applyDoctorSalary($settlement, $advanceAllocation);

                    $rows->each(function (array $row) use ($settlement, $groupSlug): void {
                        foreach ($row['items'] as $item) {
                            $detail = $settlement->items()->create([
                                'manual_lab_case_id' => $item['manual_lab_case_id'] ?? null,
                                'manual_case_snapshot' => $item['manual_case_snapshot'] ?? null,
                                'visit_id' => $row['visit_id'],
                                'visit_treatment_case_id' => $item['source_type'] === 'visit' && empty($item['receipt_allocation']) ? $item['id'] : null,
                                ...(!empty($item['receipt_allocation']) ? ['incremental_procedure_id'=>$item['id']] : []),
                                'lab_main_work_id' => $item['source_type'] === 'lab' ? $item['id'] : null,
                                'quantity_snapshot' => $item['quantity'],
                                'unit_rate_snapshot' => $item['unit_rate'] ?? null,
                                'revenue' => $item['revenue'],
                                'direct_expense' => $item['direct_expense'],
                                'salary_base' => $item['salary_base'],
                                'salary_percentage_snapshot' => $item['applied_percentage'],
                                'doctor_share' => $item['doctor_share'],
                                'total_value_snapshot' => $item['revenue'],
                                'paid_amount_snapshot' => $item['paid_amount'],
                                'outstanding_amount_snapshot' => $item['outstanding_amount'],
                                'expense_snapshot' => $item['direct_expense'],
                                'base_snapshot' => $item['salary_base'],
                                'doctor_share_snapshot' => $item['doctor_share'],
                                'is_full_discount_snapshot' => $item['is_full_discount'] ?? null,
                                'potential_doctor_share_snapshot' => ($item['is_full_discount'] ?? false)
                                    ? $item['potential_doctor_share'] : null,
                                'salary_approved' => $item['salary_approved'] ?? null,
                                'patient_group_slug' => $groupSlug,
                            ]);
                            if (!empty($item['receipt_allocation'])) {
                                $detail->setRelation('settlement',$settlement);
                                app(ClinicReceiptCompensation::class)->record($detail,$item['receipt_allocation']);
                            }
                        }
                    });

                    $ownerDoctor = Doctor::query()->findOrFail($doctorId);
                    $otherOwnerId = $ownerDoctor->isOwnerSplitDoctor()
                        ? Doctor::query()->whereKeyNot($doctorId)->whereNotNull('owner_split_key')->value('id')
                        : null;
                    foreach ($rows->where('owner_split', true) as $row) {
                        if (! $otherOwnerId) {
                            throw ValidationException::withMessages(['settlement' => 'Owner Split-ის მეორე ექიმი კონფიგურირებული არ არის.']);
                        }
                        OwnerSalaryShare::query()->firstOrCreate([
                            'source_salary_settlement_id' => $settlement->getKey(),
                            'visit_id' => $row['visit_id'],
                            'recipient_doctor_id' => $otherOwnerId,
                        ], [
                            'source_doctor_id' => $doctorId,
                            'patient_group_slug' => $groupSlug,
                            'currency' => $currency,
                            'amount' => $row['counterpart_share'],
                            'status' => 'pending',
                        ]);
                    }

                    if ($groupSlug !== PatientGroup::CLINIC_SLUG || $clinicPayrollCycleId !== null) {
                        $this->finalizeCounterpartOwnerSplit($settlement, $userId);
                    }

                    OwnerSalaryShare::query()->whereKey($incomingShares->pluck('id'))->where('status', 'pending')->update([
                        'recipient_salary_settlement_id' => $settlement->getKey(),
                        'status' => 'settled',
                        'settled_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $this->carry->record($settlement);
                    $this->finance->recordIsraeliDoctorSalary($settlement);
                    app(ClinicPayrollCashPosting::class)->record($settlement);

                    return $settlement->load('items');
                }
            )->values()->all();
        });
    }

    public function undo(int $settlementId, ?int $doctorId = null): bool
    {
        return DB::transaction(function () use ($settlementId, $doctorId): bool {
            if (SalarySettlement::whereKey($settlementId)->value('patient_group_slug') === PatientGroup::ISRAEL_PARTNER_SLUG) {
                IsraeliFinanceBalanceLock::acquire();
            }
            $targetDoctorId = SalarySettlement::query()->whereKey($settlementId)->value('doctor_id');
            Doctor::query()->where(fn ($query) => $query->whereKey($targetDoctorId)->orWhereNotNull('owner_split_key'))
                ->orderBy('id')->lockForUpdate()->get();
            $settlement = SalarySettlement::query()
                ->when($doctorId !== null, fn ($query) => $query->where('doctor_id', $doctorId))
                ->lockForUpdate()->find($settlementId);
            if (! $settlement) {
                return false;
            }

            if ($settlement->uses_allocations || $settlement->patient_group_slug === PatientGroup::CLINIC_SLUG || $settlement->clinic_payroll_cycle_id || $settlement->outgoingOwnerShares()->whereHas('recipientSettlement', fn ($query) => $query->whereNotNull('clinic_payroll_cycle_id'))->exists()) {
                throw ValidationException::withMessages(['settlement' => __($settlement->uses_allocations ? 'salary-payout.immutable' : 'clinic-payroll.immutable')]);
            }

            $outgoingShares = OwnerSalaryShare::query()
                ->where('source_salary_settlement_id', $settlementId)
                ->lockForUpdate()
                ->get();
            $generatedSettlementIds = $outgoingShares->pluck('recipient_salary_settlement_id')->filter()->unique();
            if (EmployeeAdvanceEntry::whereIn('salary_settlement_id', $generatedSettlementIds->concat([$settlementId]))->exists()) {
                throw ValidationException::withMessages(['settlement' => 'A salary with an applied advance cannot be undone. Its advance settlement history is preserved.']);
            }
            $this->carry->reverse($generatedSettlementIds->concat([$settlementId])->unique()->values());
            $this->finance->reverseIsraeliDoctorSalaries(
                $generatedSettlementIds->concat([$settlementId])->unique()->values(),
            );
            OwnerSalaryShare::query()->whereKey($outgoingShares->modelKeys())->delete();
            SalarySettlement::query()
                ->whereKey($generatedSettlementIds)
                ->where('normal_salary_total', 0)
                ->where('owner_split_received_total', '>', 0)
                ->delete();

            if (OwnerSalaryShare::query()->where('source_salary_settlement_id', $settlementId)->where('status', 'settled')->exists()) {
                throw ValidationException::withMessages([
                    'settlement' => 'ხელფასი ვერ გაუქმდება: Owner Split-ის წილი უკვე დაფიქსირდა მეორე ექიმის ხელფასში.',
                ]);
            }

            OwnerSalaryShare::query()->where('recipient_salary_settlement_id', $settlementId)->where('status', 'settled')->update([
                'recipient_salary_settlement_id' => null,
                'status' => 'pending',
                'settled_at' => null,
                'updated_at' => now(),
            ]);
            OwnerSalaryShare::query()->where('source_salary_settlement_id', $settlementId)->where('status', 'pending')->delete();

            $itemIds = SalarySettlementItem::query()->where('salary_settlement_id', $settlementId)->lockForUpdate()->pluck('id');
            SalarySettlementItem::query()->whereKey($itemIds)->delete();
            $settlement->delete();

            if (SalarySettlementItem::query()->where('salary_settlement_id', $settlementId)->exists()) {
                throw new \RuntimeException('Salary settlement link cleanup failed.');
            }

            return true;
        });
    }

    private function finalizeCounterpartOwnerSplit(SalarySettlement $source, ?int $userId): void
    {
        $shares = OwnerSalaryShare::query()
            ->where('source_salary_settlement_id', $source->getKey())
            ->whereNull('recipient_salary_settlement_id')
            ->lockForUpdate()
            ->get();

        if ($shares->isEmpty()) {
            return;
        }

        $amount = $shares->sum(fn ($share)=>CompensationAllocation::minor($share->amount))/100.0;
        $advanceAllocation = app(EmployeeAdvanceService::class)->doctorSalaryAllocation((int) $shares->first()->recipient_doctor_id, $source->currency, $amount, true);
        $advanceApplied = array_sum($advanceAllocation);
        $basis = round((float) $source->items()
            ->whereIn('visit_id', $shares->pluck('visit_id'))
            ->sum('base_snapshot'), 2);
        $payment = $this->paymentSnapshot(
            $source->patient_group_slug,
            $source->currency,
            round($amount - $advanceApplied, 2),
            $source->payment_currency,
            filled($source->payment_exchange_rate) ? (float) $source->payment_exchange_rate : null,
        );
        $payment = $this->withCarrySnapshot((int) $shares->first()->recipient_doctor_id, $source->currency, round($amount - $advanceApplied, 2), $payment);
        $counterpart = SalarySettlement::query()->create([
            'clinic_payment_method' => $source->patient_group_slug === PatientGroup::CLINIC_SLUG ? (Doctor::findOrFail($shares->first()->recipient_doctor_id)->clinic_salary_payment_method ?? 'bank_transfer') : null,
            'clinic_payroll_cycle_id' => $source->clinic_payroll_cycle_id,
            'doctor_id' => $shares->first()->recipient_doctor_id,
            'period_start' => $source->period_start,
            'period_end' => $source->period_end,
            'settled_at' => $source->settled_at,
            'currency' => $source->currency,
            ...$payment,
            'patient_group_slug' => $source->patient_group_slug,
            'performed_total' => $basis,
            'paid_amount' => $basis,
            'outstanding_amount' => 0,
            'direct_expense_total' => 0,
            'base_total' => $basis,
            'percentage' => 50,
            'normal_salary_total' => 0,
            'owner_split_received_total' => $amount,
            'salary_total' => $amount,
            'salary_advance_applied' => $advanceApplied,
            'status' => 'confirmed',
            'created_by' => $userId,
        ]);
        app(EmployeeAdvanceService::class)->applyDoctorSalary($counterpart, $advanceAllocation);

        OwnerSalaryShare::query()->whereKey($shares->modelKeys())->update([
            'recipient_salary_settlement_id' => $counterpart->getKey(),
            'status' => 'settled',
            'settled_at' => now(),
            'updated_at' => now(),
        ]);

        $this->carry->record($counterpart);
        $this->finance->recordIsraeliDoctorSalary($counterpart);
        app(ClinicPayrollCashPosting::class)->record($counterpart);
    }

    private function withCarrySnapshot(int $doctorId, string $basisCurrency, float $salaryTotal, array $payment, ?float $actualPaidUsd = null): array
    {
        if ($payment['payment_currency'] !== 'USD') {
            return $payment;
        }

        $snapshot = $this->carry->preview($doctorId, (float) $payment['payment_amount'], $actualPaidUsd);

        return [...$payment, ...$snapshot,
            'gel_salary_basis' => $basisCurrency === 'GEL' ? $salaryTotal : null,
            'payment_amount' => $snapshot['actual_paid_usd'],
        ];
    }

    /** @return array{payment_currency: ?string, payment_exchange_rate: ?float, payment_amount: ?float} */
    private function paymentSnapshot(
        string $groupSlug,
        string $basisCurrency,
        float $salaryTotal,
        ?string $paymentCurrency,
        ?float $exchangeRate,
    ): array {
        if ($groupSlug !== PatientGroup::ISRAEL_PARTNER_SLUG) {
            return ['payment_currency' => null, 'payment_exchange_rate' => null, 'payment_amount' => null];
        }

        $paymentCurrency = strtoupper($paymentCurrency ?: $basisCurrency);
        if (! in_array($paymentCurrency, ['GEL', 'USD'], true)) {
            throw ValidationException::withMessages(['payment_currency' => 'Payment currency must be GEL or USD.']);
        }

        $requiresConversion = $paymentCurrency !== $basisCurrency;
        if ($requiresConversion && (! is_numeric($exchangeRate) || $exchangeRate <= 0)) {
            throw ValidationException::withMessages(['exchange_rate' => 'A positive GEL/USD exchange rate is required.']);
        }

        $paymentAmount = match ([$basisCurrency, $paymentCurrency]) {
            ['GEL', 'USD'] => round($salaryTotal / $exchangeRate, 2),
            ['USD', 'GEL'] => round($salaryTotal * $exchangeRate, 2),
            default => $salaryTotal,
        };

        if (! Currency::isSupported($basisCurrency)) {
            throw ValidationException::withMessages(['currency' => 'The salary basis currency is invalid.']);
        }

        return [
            'payment_currency' => $paymentCurrency,
            'payment_exchange_rate' => $requiresConversion ? $exchangeRate : null,
            'payment_amount' => $paymentAmount,
        ];
    }
}
