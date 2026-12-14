<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\PatientGroup;
use App\Models\SalaryPayout;
use App\Models\SalarySettlement;
use App\Models\User;
use App\Support\CashboxManager;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class IsraeliSalaryPayoutService
{
    public static function equivalent(array $row): float
    {
        return round(max(0, (float) ($row['amount'] ?? 0)) * (($row['currency'] ?? 'GEL') === 'USD' ? max(0, (float) ($row['exchange_rate'] ?? 0)) : 1), 2);
    }

    public function finalizeAndPay(int $doctorId, string $from, string $until, array $workIds, array $rows, string $key, User $actor, bool $deductExternal = false, array $manualCaseAmounts = [], array $manualCaseIds = [], ?array $selectedVisitIds = null, ?array $closure = null): SalaryPayout
    {
        if ($closure !== null) {
            abort_unless($actor->is_active && $actor->isOwner(), 403);
        }
        if ($manualCaseIds !== [] || $manualCaseAmounts !== []) {
            Gate::forUser($actor)->authorize('manageCompensation', Doctor::class);
            validator(['ids' => $manualCaseIds], ['ids' => 'array', 'ids.*' => 'integer|min:1|distinct'])->validate();
            $manualCaseIds = array_map('intval', $manualCaseIds);
            sort($manualCaseIds);
            $approved = [];
            foreach ($manualCaseIds as $id) {
                validator(['manual_case_amounts' => $manualCaseAmounts], [
                    'manual_case_amounts.'.$id => 'required|numeric|min:0|max:99999999999.99|decimal:0,2',
                ])->validate();
                $approved[$id] = Money::decimal($manualCaseAmounts[$id]);
            }
            $manualCaseAmounts = $approved;
        }
        if ($selectedVisitIds !== null) {
            validator(['selected_visit_ids' => $selectedVisitIds], ['selected_visit_ids' => 'array', 'selected_visit_ids.*' => 'integer|min:1|distinct'])->validate();
            $selectedVisitIds = array_map('intval', $selectedVisitIds);
            sort($selectedVisitIds);
        }
        $rows = $this->validate($rows, $key, $actor, $deductExternal, true);
        $workIds = array_values(array_unique(array_map('intval', $workIds)));
        sort($workIds);
        $hash = $this->hash(['new', $doctorId, $from, $until, $workIds, $rows, ...($deductExternal ? [true] : []),
            ...($manualCaseIds !== [] ? [$manualCaseIds, $manualCaseAmounts] : []), ...($selectedVisitIds !== null ? ['visits', $selectedVisitIds] : []), ...($closure !== null ? ['closure', $closure] : [])]);

        return IsraeliFinanceBalanceLock::transaction(function () use ($doctorId, $from, $until, $workIds, $rows, $key, $actor, $hash, $deductExternal, $manualCaseAmounts, $manualCaseIds, $selectedVisitIds, $closure) {
            Doctor::query()->where(fn ($q) => $q->whereKey($doctorId)->orWhereNotNull('owner_split_key'))->orderBy('id')->lockForUpdate()->get();
            if ($existing = $this->replay($key, $hash)) {
                return $existing;
            }
            $doctor = Doctor::findOrFail($doctorId);
            $settlements = app(SalarySettlementService::class)->settle($doctorId, $from, $until,
                (float) $doctor->compensation_percentage, $actor->id,
                patientGroup: PatientGroup::ISRAEL_PARTNER_SLUG, selectedLabWorkIds: $workIds, israeliLabOnly: true, deferIsraeliPayment: true,
                manualCaseAmounts: $manualCaseAmounts, selectedManualCaseIds: $manualCaseIds, selectedVisitIds: $selectedVisitIds);
            if (count($settlements) !== 1 || $settlements[0]->currency !== 'GEL') {
                throw ValidationException::withMessages(['allocations' => __('salary-payout.gel_basis')]);
            }

            return $this->post($settlements[0], $rows, $key, $hash, $actor, $deductExternal, $closure);
        });
    }

    public function payRemaining(int $settlementId, array $rows, string $key, User $actor, bool $deductExternal = false, ?array $closure = null): SalaryPayout
    {
        if ($closure !== null) {
            abort_unless($actor->is_active && $actor->isOwner(), 403);
        }
        $rows = $this->validate($rows, $key, $actor, $deductExternal, true);
        $hash = $this->hash(['existing', $settlementId, $rows, ...($deductExternal ? [true] : []), ...($closure !== null ? ['closure', $closure] : [])]);

        return IsraeliFinanceBalanceLock::transaction(function () use ($settlementId, $rows, $key, $hash, $actor, $deductExternal, $closure) {
            $doctorId = SalarySettlement::whereKey($settlementId)->value('doctor_id');
            Doctor::query()->whereKey($doctorId)->lockForUpdate()->firstOrFail();
            $settlement = SalarySettlement::query()->lockForUpdate()->findOrFail($settlementId);
            if ($existing = $this->replay($key, $hash)) {
                return $existing;
            }

            return $this->post($settlement, $rows, $key, $hash, $actor, $deductExternal, $closure);
        });
    }

    public function remaining(SalarySettlement $settlement): float
    {
        if ($settlement->roundingClosure()->exists()) {
            return 0.0;
        }

        return max(0, round((float) $settlement->amount_payable - (float) $settlement->payouts()->sum('total_gel'), 2));
    }

    private function post(SalarySettlement $settlement, array $rows, string $key, string $hash, User $actor, bool $deductExternal, ?array $closure = null): SalaryPayout
    {
        if (! $settlement->uses_allocations || $settlement->status !== 'confirmed'
            || $settlement->patient_group_slug !== PatientGroup::ISRAEL_PARTNER_SLUG || $settlement->currency !== 'GEL') {
            throw ValidationException::withMessages(['allocations' => __('salary-payout.unavailable')]);
        }
        $remaining = $this->remaining($settlement);
        if ($remaining <= 0 && $settlement->payouts()->exists()) {
            throw ValidationException::withMessages(['allocations' => __('salary-payout.unavailable')]);
        }
        $deduction = $deductExternal ? app(ExternalLabDebt::class)->balance($settlement->doctor_id) : 0;
        $carry = app(IsraeliSalaryPayoutCarry::class)->preview($settlement->doctor_id, $remaining, $rows, $deduction);
        $difference = round($carry['remaining_gel'] - $carry['advance_created_gel'], 2);
        if ($closure !== null) {
            abort_unless($actor->is_active && $actor->isOwner(), 403);
            $carry['owner_rounding_adjustment_gel'] = $difference;
            $carry['credits']['GEL'] = 0;
            $carry['advance_created_gel'] = 0;
            foreach ($carry['allocation_parts'] as &$part) {
                $part['rounding_surplus_gel'] = $part['advance_gel'];
                $part['advance_gel'] = 0;
            } unset($part);
        }
        $deduction = $carry['deducted_gel'];
        $total = (float) $carry['covered_gel'];
        $zeroManual = $total === 0.0 && $rows === [] && (float) $settlement->salary_total === 0.0
            && $settlement->items()->whereNotNull('manual_lab_case_id')->exists() && ! $settlement->payouts()->exists();
        $fullyAdvanced = $total === 0.0 && $rows === [] && (float) $settlement->salary_advance_applied > 0
            && $this->remaining($settlement) === 0.0 && ! $settlement->payouts()->exists();
        if ($total <= 0 && ! $zeroManual && ! $fullyAdvanced) {
            throw ValidationException::withMessages(['allocations' => __('salary-payout.positive')]);
        }
        // Same shared locks and balance services as existing salary cash funding.
        $method = $settlement->israeli_payment_method ?? 'cash';
        validator(['method' => $method], ['method' => 'required|in:cash,bank_transfer'])->validate();
        $withdrawn = collect($rows)->where('source', 'withdrawn_cash')->sum('amount');
        if ($withdrawn > 0) {
            // Existing held-cash consumers lock today's drawer too. Hold it through posting/carry.
            // Lock order: Israeli balance anchor, doctor/settlement, drawer; never invert it.
            $cashbox = app(CashboxManager::class);
            $day = $cashbox->today();
            $day = $day->newQuery()->whereKey($day->id)->lockForUpdate()->firstOrFail();
            $available = min($cashbox->availableCashForOpening($day)['GEL'],
                app(FinanceUsdUsageService::class)->cashBalances('clinic')['GEL']);
            if (Money::minorUnits($withdrawn) > Money::minorUnits($available)) {
                throw ValidationException::withMessages(['allocations' => __('salary-payout.insufficient', [
                    'source' => FinanceTransaction::CASH_SOURCES['withdrawn_cash'], 'currency' => 'GEL',
                ])]);
            }
        }
        $required = collect($rows)->where('source', 'israeli')->groupBy('currency')->map(fn ($rows) => round($rows->sum('amount'), 2));
        $account = $method === 'cash' ? 'cash' : 'bank';
        $balances = app(PartnerFinanceSummary::class)->accountBalances()[$account];
        $availableCash = $method === 'cash' ? app(FinanceUsdUsageService::class)->cashBalances('israeli') : $balances;
        foreach ($required as $currency => $amount) {
            if (Money::minorUnits($amount) > min(Money::minorUnits($balances[$currency] ?? 0), Money::minorUnits($availableCash[$currency] ?? 0))) {
                throw ValidationException::withMessages(['allocations' => __('salary-payout.insufficient', ['source' => __('salaries.israeli'), 'currency' => $currency])]);
            }
        }
        $composition = app(IsraeliPayoutComposition::class)->snapshot($settlement, $total, $deduction, $carry['advance_applied_gel']);
        if ($closure !== null && $composition !== null) {
            $composition['rounding_adjustment_gel'] = $difference;
            $composition['remaining_after'] = 0;
        }
        $payout = $settlement->payouts()->create(['composition_snapshot' => $composition, 'request_key' => $key, 'request_hash' => $hash,
            'total_gel' => $total, 'external_deduction_gel' => $deduction, 'created_by' => $actor->id,
            'actual_paid_gel' => $carry['actual_paid_gel'], 'advance_applied_gel' => $carry['advance_applied_gel'],
            'advance_created_gel' => $carry['advance_created_gel'], 'rounding_snapshot' => $carry]);
        if ($deduction > 0) {
            app(ExternalLabDebt::class)->deduct($payout, $deduction);
        }
        foreach ($rows as $row) {
            $allocation = $payout->allocations()->create($row);
            $description = __('salary-payout.title').' — '.$settlement->doctor->full_name.' #'.$settlement->id;
            if ($row['source'] === 'withdrawn_cash') {
                app(FinanceManager::class)->create([
                    'salary_payout_allocation_id' => $allocation->id, 'type' => 'expense', 'transaction_date' => now(),
                    'category' => 'salary', 'description' => $description, 'amount' => $row['amount'], 'currency' => 'GEL',
                    'payment_method' => 'cash', 'cash_source' => 'withdrawn_cash', 'funding_source' => 'clinic',
                    'created_by' => $actor->id,
                ]);

                continue;
            }
            PartnerFinanceTransaction::create(['salary_payout_allocation_id' => $allocation->id,
                'source' => 'israeli', 'type' => 'expense', 'category' => 'doctor_salary', 'transacted_at' => now(), 'from_account' => $method === 'cash' ? 'cash' : 'bank',
                'amount' => $row['amount'], 'currency' => $row['currency'], 'exchange_rate' => $row['exchange_rate'],
                'recipient' => $settlement->doctor->full_name, 'doctor_id' => $settlement->doctor_id,
                'notes' => $description, 'created_by' => $actor->id]);
        }

        if ($closure !== null) {
            app(SalaryRoundingClosureService::class)->approve($settlement, $closure, $actor, $difference, $remaining, $payout);
        }
        app(IsraeliSalaryPayoutCarry::class)->record($payout, $carry);

        return $payout->load('allocations');
    }

    private function validate(array $rows, string $key, User $actor, bool $deductExternal, bool $allowEmpty = false): array
    {
        abort_unless($actor->isOwner() || $actor->isAdministrator(), 403);
        validator(['allocations' => $rows, 'request_key' => $key], [
            'request_key' => 'required|uuid', 'allocations' => (($deductExternal || $allowEmpty) ? 'present|array|max:20' : 'required|array|min:1|max:20'),
            'allocations.*.source' => 'required|in:israeli,withdrawn_cash', 'allocations.*.currency' => 'required|in:GEL,USD',
            'allocations.*.amount' => 'required|numeric|gt:0|max:99999999999.99|decimal:0,2',
        ])->validate();
        $result = [];
        foreach ($rows as $index => $row) {
            if ($row['currency'] === 'USD') {
                validator(['allocations' => [$index => $row]], [
                    "allocations.$index.source" => 'in:israeli',
                    "allocations.$index.exchange_rate" => 'required|numeric|gt:0|max:99999999|decimal:0,6',
                ])->validate();
            }
            $row = ['source' => $row['source'], 'currency' => $row['currency'], 'amount' => round((float) $row['amount'], 2),
                'exchange_rate' => $row['currency'] === 'USD' ? round((float) $row['exchange_rate'], 6) : null];
            $row['gel_equivalent'] = self::equivalent($row);
            if ($row['gel_equivalent'] <= 0) {
                throw ValidationException::withMessages(["allocations.$index.amount" => __('salary-payout.positive')]);
            }
            $result[] = $row;
        }

        return $result;
    }

    private function replay(string $key, string $hash): ?SalaryPayout
    {
        $existing = SalaryPayout::where('request_key', $key)->first();
        if ($existing && ! hash_equals($existing->request_hash, $hash)) {
            throw ValidationException::withMessages(['allocations' => __('salary-payout.changed')]);
        }

        return $existing?->load('allocations');
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
