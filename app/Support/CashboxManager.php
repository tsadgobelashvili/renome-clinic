<?php

namespace App\Support;

use App\Models\CashboxClosingAudit;
use App\Models\CashboxDay;
use App\Models\CashboxTransaction;
use App\Models\CashTransfer;
use App\Models\FinanceOpeningBalance;
use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\PatientGroup;
use App\Models\Payment;
use App\Models\ProductSale;
use App\Services\AutomaticCashboxClosing;
use App\Services\CashboxCorrection;
use App\Services\CashboxWorkflow;
use App\Services\FinanceUsdUsageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashboxManager
{
    public const CLOSING_HANDOVER_DESCRIPTION = 'დღის დახურვისას სალაროდან ამოღებული ქეში';

    public function dayFor(string $date): CashboxDay
    {
        if ($day = CashboxDay::whereDate('date', $date)->first()) {
            return $day;
        }

        $previous = CashboxDay::cashContinuity()->whereDate('date', '<', $date)->latest('date')->first();
        $explicitOpening = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', '<=', $date)
            ->when($previous, fn ($query) => $query->whereDate('effective_date', '>', $previous->date->toDateString()))
            ->where('effective_date', fn ($query) => $query->from('finance_opening_balances')->selectRaw('MAX(effective_date)')
                ->where('source', 'cash')->whereDate('effective_date', '<=', $date))->pluck('amount', 'currency');

        try {
            return CashboxDay::create([
                'date' => $date,
                'opening_balance' => $explicitOpening->isNotEmpty() ? $explicitOpening->get('GEL', 0) : ($previous?->status === 'closed' ? $previous->carry_forward_balance : 0),
                'opening_balance_usd' => $explicitOpening->isNotEmpty() ? $explicitOpening->get('USD', 0) : ($previous?->status === 'closed' ? $previous->carry_forward_balance_usd : 0),
                'opened_at' => now(),
                'status' => 'open',
            ]);
        } catch (QueryException $exception) {
            return CashboxDay::whereDate('date', $date)->firstOrFail();
        }
    }

    public function today(): CashboxDay
    {
        return $this->dayFor(today()->toDateString());
    }

    public function unresolvedPreviousDay(): ?CashboxDay
    {
        return $this->unclosedOperationalDays()->whereDate('date', '<', today())->oldest('date')->first();
    }

    public function oldestUnclosedDay(): CashboxDay
    {
        return $this->unclosedOperationalDays()
            ->oldest('date')
            ->first() ?? $this->today();
    }

    public function ensureCalendarDaysThroughToday(): void
    {
        // Compatibility for existing callers: only prepare today's optional workspace.
        // Neither an opening's audit date nor a calendar gap creates business activity.
        $this->today();
    }

    private function unclosedOperationalDays(): Builder
    {
        return CashboxDay::operational()->whereDate('date', '<=', today())->where('status', 'open');
    }

    public function cashCutoverDate(?\DateTimeInterface $before = null): ?string
    {
        $date = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', '<=', today()->toDateString())
            ->when($before, fn ($query) => $query->where('effective_date', '<', $before))->max('effective_date');

        return $date ? Carbon::parse($date)->toDateString() : null;
    }

    public function syncPayment(Payment $payment, bool $allowClosedDayCorrection = false): void
    {
        if ($payment->trashed()) {
            CashboxTransaction::where('payment_id', $payment->getKey())->delete();

            return;
        }

        if ($payment->is_historical) {
            return;
        }

        $payment->loadMissing('visit', 'splits');

        if ($payment->splits->isEmpty()) {
            CashboxTransaction::where('payment_id', $payment->getKey())->delete();

            return;
        }

        $day = $this->dayFor($payment->payment_date->toDateString());

        if ($day->status === 'closed' && ! ($allowClosedDayCorrection && CashboxCorrection::active())) {
            throw ValidationException::withMessages([
                'payment_date' => 'ამ თარიღის სალარო უკვე დახურულია. აირჩიეთ ღია სალაროს დღე.',
            ]);
        }

        $transactionTime = ($payment->created_at ?? now())->copy()->timezone(config('app.timezone'));

        CashboxTransaction::where('payment_id', $payment->getKey())
            ->where(fn ($query) => $query->whereNull('payment_split_id')
                ->orWhereNotIn('payment_split_id', $payment->splits->modelKeys()))
            ->delete();
        foreach ($payment->splits as $split) {
            CashboxTransaction::updateOrCreate(['payment_split_id' => $split->getKey()], [
                'cashbox_day_id' => $day->getKey(), 'type' => 'patient_payment', 'amount' => $split->amount,
                'currency' => $split->currency, 'payment_method' => $split->payment_method,
                'transaction_date' => $payment->payment_date->copy()->setTimeFrom($transactionTime),
                'payment_id' => $payment->getKey(),
                'patient_id' => $payment->visit?->patient_id, 'visit_id' => $payment->visit_id,
                'description' => $payment->comment, 'created_by' => $payment->created_by,
            ]);
        }
    }

    public function syncFinanceTransaction(FinanceTransaction $finance): void
    {
        $amount = $finance->clinic_cash_gel ?? $finance->amount;
        $shouldPost = $finance->payment_method === 'cash' && $finance->cash_source === 'current_cashier' && (float) $amount > 0;

        if (! $shouldPost) {
            $this->removeFinanceTransaction($finance);

            return;
        }

        $day = $this->dayFor($finance->transaction_date->timezone(config('app.timezone'))->toDateString());

        if ($day->status === 'closed' && ! CashboxCorrection::active()) {
            throw ValidationException::withMessages([
                'transaction_date' => 'ამ თარიღის სალარო უკვე დახურულია.',
            ]);
        }

        CashboxTransaction::updateOrCreate(['finance_transaction_id' => $finance->getKey()], [
            'cashbox_day_id' => $day->getKey(),
            'type' => $finance->type === 'expense' ? 'expense' : 'other_income',
            'amount' => $amount,
            'currency' => $finance->currency,
            'payment_method' => 'cash',
            'transaction_date' => $finance->transaction_date,
            'expense_category' => $finance->type === 'expense' ? $finance->category : null,
            'description' => $finance->description,
            'created_by' => $finance->created_by,
        ]);
    }

    /** @param array<int, array<string, mixed>>|null $rows */
    public function syncProductSale(ProductSale $sale, ?array $rows = null): void
    {
        if (! in_array($sale->payment_method, ['cash', 'card'], true)) {
            CashboxTransaction::where('product_sale_id', $sale->getKey())->delete();

            return;
        }

        $localTime = $sale->sold_at->copy()->timezone(config('app.timezone'));
        $day = $this->dayFor($localTime->toDateString());

        if ($day->status === 'closed') {
            throw ValidationException::withMessages(['sold_at' => 'ამ თარიღის სალარო უკვე დახურულია.']);
        }

        $rows ??= CashboxTransaction::query()->where('product_sale_id', $sale->getKey())->get()
            ->map(fn (CashboxTransaction $transaction): array => [
                'payment_method' => $transaction->payment_method,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
            ])->all();
        $rows = $rows ?: [['payment_method' => $sale->payment_method, 'amount' => $sale->total, 'currency' => $sale->currency]];
        $keys = collect($rows)->map(fn (array $row): string => $row['payment_method'].'|'.($row['currency'] ?? $sale->currency));
        CashboxTransaction::where('product_sale_id', $sale->getKey())->get()->each(function (CashboxTransaction $transaction) use ($keys): void {
            if (! $keys->contains($transaction->payment_method.'|'.$transaction->currency)) {
                $transaction->delete();
            }
        });
        foreach ($rows as $row) {
            CashboxTransaction::updateOrCreate([
                'product_sale_id' => $sale->getKey(),
                'payment_method' => $row['payment_method'],
                'currency' => $row['currency'] ?? $sale->currency,
            ], [
                'cashbox_day_id' => $day->getKey(), 'type' => 'product_sale', 'amount' => $row['amount'],
                'transaction_date' => $sale->sold_at, 'patient_id' => $sale->patient_id,
                'visit_id' => $sale->visit_id, 'description' => 'პროდუქტის გაყიდვა', 'created_by' => $sale->created_by,
            ]);
        }
    }

    public function removeFinanceTransaction(FinanceTransaction $finance): void
    {
        $cashbox = CashboxTransaction::where('finance_transaction_id', $finance->getKey())->first();

        if (! $cashbox) {
            return;
        }
        if ($cashbox->day()->where('status', 'closed')->exists() && ! CashboxCorrection::active()) {
            throw ValidationException::withMessages(['transaction_date' => 'დახურული სალაროს მოძრაობის შეცვლა შეუძლებელია.']);
        }

        $cashbox->delete();
    }

    /** One neutral movement carries equal selected-source cash-out and card-in amounts. */
    public function withdrawIrrigator(CashboxDay $day, mixed $amount, ?string $note = null, ?string $requestKey = null, bool $usePhysicalCash = false, string $source = 'current_cashier'): CashboxTransaction
    {
        validator(['amount' => $amount, 'request_key' => $requestKey, 'source' => $source], [
            'amount' => 'required|numeric|min:0.01|max:99999999.99|decimal:0,2',
            'request_key' => 'nullable|uuid', 'source' => 'required|in:current_cashier,withdrawn_cash',
        ])->validate();

        return DB::transaction(function () use ($day, $amount, $note, $requestKey, $usePhysicalCash, $source): CashboxTransaction {
            CashboxWorkflow::lock();
            // Advances and opening allocations lock the same current drawer before consuming the held pool.
            $day = CashboxDay::query()->lockForUpdate()->findOrFail($day->getKey());
            $legacyDescription = 'ირიგატორის თანხის აღება — '.Currency::format($amount, 'GEL')
                .' · Cash -'.Currency::format($amount, 'GEL').' · Card +'.Currency::format($amount, 'GEL').' · Net 0.00 ₾'
                .(filled($note) ? ' · '.$note : '');
            $sourceLabel = FinanceTransaction::CASH_SOURCES[$source];
            $description = 'ირიგატორის თანხის აღება — '.Currency::format($amount, 'GEL')
                .' · წყარო: '.$sourceLabel
                .' · '.($source === 'withdrawn_cash' ? 'Accumulated cash' : 'Cash').' -'.Currency::format($amount, 'GEL')
                .' · Card +'.Currency::format($amount, 'GEL').' · Net 0.00 ₾'.(filled($note) ? ' · '.$note : '');
            if ($requestKey && ($existing = CashboxTransaction::where('cash_usage_key', $requestKey)->first())) {
                $matchingDescription = $existing->description === $description
                    || ($existing->cash_usage_source === null && $source === 'current_cashier' && $existing->description === $legacyDescription);
                if ($existing->type !== 'irrigator_withdrawal' || ! $matchingDescription
                    || ($existing->cash_usage_source ?? 'current_cashier') !== $source
                    || Money::minorUnits($existing->amount) !== Money::minorUnits($amount)
                    || (int) $existing->created_by !== (int) auth()->id()) {
                    throw ValidationException::withMessages(['amount' => __('cash-usage.changed_request')]);
                }

                return $existing;
            }
            if ($day->status !== 'open') {
                throw ValidationException::withMessages(['amount' => __('cash-usage.closed_day')]);
            }
            if (! $usePhysicalCash && $this->unresolvedPreviousDay() !== null) {
                throw ValidationException::withMessages(['amount' => 'ჯერ დახურეთ წინა დღის სალარო.']);
            }
            $physical = app(FinanceUsdUsageService::class)->cashBalances('clinic')['GEL'];
            $accumulated = $this->availableCashForOpening($day)['GEL'];
            $available = $source === 'withdrawn_cash'
                ? min($accumulated, $physical)
                : ($usePhysicalCash ? max(round($physical - max($accumulated, 0), 2), 0) : $this->summary($day)['expected']);
            if (Money::minorUnits($amount) > Money::minorUnits($available)) {
                throw ValidationException::withMessages(['amount' => __('cash-usage.insufficient_source', [
                    'source' => CashboxTransaction::cashUsageSources()[$source], 'available' => Currency::format($available, 'GEL'),
                ])]);
            }

            return $day->transactions()->create([
                'cash_usage_key' => $requestKey, 'cash_usage_source' => $source,
                'type' => 'irrigator_withdrawal', 'amount' => $amount, 'currency' => 'GEL',
                'payment_method' => 'cash', 'transaction_date' => now(), 'description' => $description,
            ]);
        });
    }

    public function reconcileIrrigator(mixed $amount, ?string $note, string $requestKey, string $source = 'current_cashier'): CashboxTransaction
    {
        validator(['request_key' => $requestKey, 'source' => $source], ['request_key' => 'required|uuid', 'source' => 'required|in:current_cashier,withdrawn_cash'])->validate();

        return DB::transaction(function () use ($amount, $note, $requestKey, $source): CashboxTransaction {
            CashboxWorkflow::lock();
            PatientGroup::whereKey(PatientGroup::clinicId())->lockForUpdate()->firstOrFail();
            $existing = CashboxTransaction::where('cash_usage_key', $requestKey)->first();

            return $this->withdrawIrrigator($existing?->day ?? $this->today(), $amount, $note, $requestKey, usePhysicalCash: true, source: $source);
        }, 3);
    }

    /** SQL aggregates for one or many days, including the canonical patient card splits. */
    public function summaryTotals(Collection $days): Collection
    {
        if ($days->isEmpty()) {
            return collect();
        }
        $ids = $days->pluck('id');
        $ledger = CashboxTransaction::query()->forCashier()->whereIn('cashbox_day_id', $ids)->toBase()
            ->where(fn ($query) => $query->where('type', '!=', 'patient_payment')->orWhere('payment_method', '!=', 'card'))
            ->selectRaw('cashbox_day_id, currency, type, payment_method, SUM(amount) AS aggregate_amount')
            ->groupBy('cashbox_day_id', 'currency', 'type', 'payment_method');
        $cards = DB::table('payment_splits')
            ->join('payments', 'payments.id', '=', 'payment_splits.payment_id')
            ->join('cashbox_days', DB::raw('DATE(cashbox_days.date)'), '=', DB::raw('DATE(payments.payment_date)'))
            ->whereIn('cashbox_days.id', $ids)->whereNull('payments.deleted_at')->where('payments.is_historical', false)
            ->where('payment_splits.payment_method', 'card')
            ->whereBetween('payments.payment_date', [$days->min('date')->toDateString(), $days->max('date')->copy()->endOfDay()])
            ->selectRaw("cashbox_days.id AS cashbox_day_id, payment_splits.currency, 'patient_payment' AS type, 'card' AS payment_method, SUM(payment_splits.amount) AS aggregate_amount")
            ->groupBy('cashbox_days.id', 'payment_splits.currency');

        // A backdated start entered after ERP launch is projected onto its first
        // drawer day without changing posted transactions or stored closing counts.
        // Include this in the batch query rather than querying once per history row.
        $openings = DB::table('cashbox_days as d')->join('finance_opening_balances as o', fn ($join) => $join->on('o.effective_date', '<=', 'd.date')->where('o.source', 'cash'))
            ->where('o.effective_date', fn ($q) => $q->from('finance_opening_balances as latest')->selectRaw('MAX(latest.effective_date)')
                ->where('latest.source', 'cash')->whereColumn('latest.effective_date', '<=', 'd.date'))
            ->whereIn('d.id', $ids)->whereNotExists(CashboxDay::operational()->selectRaw('1')
            ->whereColumn('cashbox_days.date', '>=', 'o.effective_date')->whereColumn('cashbox_days.date', '<', 'd.date')->toBase())
            ->selectRaw("d.id AS cashbox_day_id, o.currency, 'opening_balance' AS type, 'cash' AS payment_method, o.amount AS aggregate_amount");

        return $ledger->unionAll($cards)->unionAll($openings)->get()->groupBy('cashbox_day_id');
    }

    public function summary(CashboxDay $day, ?Collection $totals = null): array
    {
        $totals ??= $this->summaryTotals(collect([$day]))->get($day->id, collect());
        $sum = function (string $currency, array $types, ?string $method = null) use ($totals): float {
            return round((float) $totals->where('currency', $currency)->whereIn('type', $types)
                ->when($method, fn ($rows) => $rows->where('payment_method', $method))
                ->sum('aggregate_amount'), 2);
        };

        $opening = ['GEL' => (float) $day->opening_balance, 'USD' => (float) $day->opening_balance_usd];
        if ($totals->contains('type', 'opening_balance')) {
            foreach (array_keys(Currency::OPTIONS) as $currency) {
                $opening[$currency] = $sum($currency, ['opening_balance']);
            }
        }
        $cardAmount = $cardAdjustment = $cashIncome = $cardIncome = $cashExpenses = $cardExpenses = $expenses = $productSales = $withdrawals = $transferIn = $transferOut = $retained = $expected = $difference = [];

        foreach (array_keys(Currency::OPTIONS) as $currency) {
            $cashIncome[$currency] = $sum($currency, ['patient_payment', 'other_income', 'product_sale'], 'cash');
            $cardIncome[$currency] = $sum($currency, ['patient_payment', 'other_income', 'product_sale'], 'card');
            $cashExpenses[$currency] = $sum($currency, ['expense'], 'cash');
            $cardAdjustment[$currency] = $sum($currency, ['irrigator_withdrawal']);
            $cardAmount[$currency] = round($cardIncome[$currency] + $cardAdjustment[$currency], 2);
            $cardExpenses[$currency] = $sum($currency, ['expense'], 'card');
            $expenses[$currency] = $sum($currency, ['expense']);
            $productSales[$currency] = $sum($currency, ['product_sale']);
            $withdrawals[$currency] = $sum($currency, ['cash_withdrawal']);
            $transferIn[$currency] = $sum($currency, ['cash_transfer_in']);
            $transferOut[$currency] = $sum($currency, ['cash_transfer_out']);
            $expected[$currency] = round($opening[$currency] + $cashIncome[$currency] + $transferIn[$currency] - $cashExpenses[$currency] - $withdrawals[$currency] - $cardAdjustment[$currency], 2);
            $actual = $currency === 'GEL' ? $day->actual_closing_balance : $day->actual_closing_balance_usd;
            $closedExpected = $currency === 'GEL' ? $day->expected_closing_balance : $day->expected_closing_balance_usd;
            $carry = $currency === 'GEL' ? $day->carry_forward_balance : $day->carry_forward_balance_usd;
            $retained[$currency] = $day->status === 'closed' && $actual !== null
                ? max(round((float) $actual - (float) $carry - $transferOut[$currency], 2), 0)
                : max(round($withdrawals[$currency] - $transferOut[$currency], 2), 0);
            $difference[$currency] = $actual === null ? null : round((float) $actual - (float) ($day->status === 'closed' ? $closedExpected : $expected[$currency]), 2);
        }

        return [
            'cardAmountByCurrency' => $cardAmount, 'cardAdjustmentByCurrency' => $cardAdjustment,
            'opening' => $opening, 'cashIncomeByCurrency' => $cashIncome, 'cardIncomeByCurrency' => $cardIncome,
            'cashExpensesByCurrency' => $cashExpenses, 'cardExpensesByCurrency' => $cardExpenses,
            'expensesByCurrency' => $expenses, 'productSalesByCurrency' => $productSales,
            'withdrawalsByCurrency' => $withdrawals, 'expectedByCurrency' => $expected, 'differenceByCurrency' => $difference,
            'transferInByCurrency' => $transferIn, 'transferOutByCurrency' => $transferOut, 'retainedCashByCurrency' => $retained,
            'cashIncome' => $cashIncome['GEL'], 'cardIncome' => $cardIncome['GEL'], 'bankTransferIncome' => 0.0,
            'cashExpenses' => $cashExpenses['GEL'], 'cardExpenses' => $cardExpenses['GEL'],
            'withdrawals' => $withdrawals['GEL'], 'expected' => $expected['GEL'], 'difference' => $difference['GEL'],
        ];
    }

    public function retainedCash(CashboxDay $day, string $currency): float
    {
        if (! array_key_exists($currency, Currency::OPTIONS)) {
            return 0;
        }

        return $this->summary($day)['retainedCashByCurrency'][$currency];
    }

    public function transferCash(
        CashboxDay $source,
        CashboxDay $destination,
        float $amount,
        string $currency,
        ?string $note,
        string $idempotencyKey,
    ): CashTransfer {
        $amount = round($amount, 2);
        if ($amount <= 0 || ! array_key_exists($currency, Currency::OPTIONS)) {
            throw ValidationException::withMessages(['amount' => 'მიუთითეთ სწორი თანხა და ვალუტა.']);
        }
        if ($source->is($destination) || $source->date->gte($destination->date)) {
            throw ValidationException::withMessages(['source_cashbox_day_id' => 'წყარო უნდა იყოს წინა დახურული სალაროს დღე.']);
        }

        $key = Str::isUuid($idempotencyKey) ? $idempotencyKey : (string) Str::uuid();

        return DB::transaction(function () use ($source, $destination, $amount, $currency, $note, $key): CashTransfer {
            CashboxWorkflow::lock();
            $days = CashboxDay::query()->whereKey([$source->getKey(), $destination->getKey()])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedSource = $days->get($source->getKey());
            $lockedDestination = $days->get($destination->getKey());

            if ($existing = CashTransfer::where('idempotency_key', $key)->first()) {
                return $existing;
            }
            if (! $lockedSource || $lockedSource->status !== 'closed') {
                throw ValidationException::withMessages(['source_cashbox_day_id' => 'წყარო სალაროს დღე დახურული უნდა იყოს.']);
            }
            if (! $lockedDestination || $lockedDestination->status !== 'open') {
                throw ValidationException::withMessages(['destination_cashbox_day_id' => 'მიმღები სალაროს დღე ღია უნდა იყოს.']);
            }
            if ($amount > $this->retainedCash($lockedSource, $currency)
                || $amount > $this->availableCashForOpening($lockedDestination)[$currency]) {
                throw ValidationException::withMessages(['amount' => 'წყაროში საკმარისი შენახული ქეში არ არის.']);
            }

            $transfer = CashTransfer::create([
                'source_cashbox_day_id' => $lockedSource->getKey(),
                'destination_cashbox_day_id' => $lockedDestination->getKey(),
                'amount' => $amount, 'currency' => $currency, 'transferred_at' => now(),
                'created_by' => auth()->id(), 'note' => $note, 'idempotency_key' => $key,
            ]);
            $description = 'ქეშის გადატანა '.$lockedSource->date->format('d.m.Y').' → '.$lockedDestination->date->format('d.m.Y');
            foreach ([[$lockedSource, 'cash_transfer_out'], [$lockedDestination, 'cash_transfer_in']] as [$day, $type]) {
                $day->transactions()->create([
                    'cash_transfer_id' => $transfer->getKey(), 'type' => $type,
                    'amount' => $amount, 'currency' => $currency, 'payment_method' => 'cash',
                    'transaction_date' => $transfer->transferred_at, 'description' => $description.($note ? ' · '.$note : ''),
                    'created_by' => auth()->id(),
                ]);
            }

            return $transfer->load('transactions');
        }, 3);
    }

    public function addOpeningBalance(CashboxDay $day, float $gel = 0, float $usd = 0): void
    {
        $gel = round($gel, 2);
        $usd = round($usd, 2);

        if ($day->status === 'closed' || $gel < 0 || $usd < 0 || ($gel <= 0 && $usd <= 0)) {
            throw ValidationException::withMessages(['opening_balance' => 'მიუთითეთ დასამატებელი საწყისი ნაშთი.']);
        }

        DB::transaction(function () use ($day, $gel, $usd): void {
            CashboxWorkflow::lock();
            $lockedDay = CashboxDay::query()->lockForUpdate()->findOrFail($day->getKey());
            if ($lockedDay->status !== 'open') {
                throw ValidationException::withMessages(['opening_balance' => __('cashbox.closed_required_open')]);
            }
            $before = $lockedDay->getAttributes();
            $available = $this->availableCashForOpening($lockedDay);

            if ($gel > $available['GEL'] || $usd > $available['USD']) {
                throw ValidationException::withMessages([
                    'opening_balance' => 'საწყისი ნაშთი ხელმისაწვდომ ნაღდ თანხას ვერ გადააჭარბებს.',
                ]);
            }

            $lockedDay->increment('opening_balance', $gel);
            $lockedDay->increment('opening_balance_usd', $usd);
            CashboxClosingAudit::create(['cashbox_day_id' => $lockedDay->id, 'user_id' => auth()->id(),
                'action' => 'cash_addition', 'reason' => 'Explicit accumulated-cash allocation',
                'before_values' => $before, 'after_values' => $lockedDay->fresh()->getAttributes(), 'created_at' => now()]);
        });
    }

    /** @return array{GEL: float, USD: float} */
    public function availableCashForOpening(CashboxDay $day): array
    {
        $balances = $this->retainedCashByCurrency($day->date->copy()->startOfDay(), $day->date->copy()->addDay()->startOfDay());
        $previous = CashboxDay::query()->whereDate('date', '<', $day->date)->latest('date')->first();

        foreach (array_keys(Currency::OPTIONS) as $currency) {
            $opening = $currency === 'GEL'
                ? (float) $day->opening_balance
                : (float) $day->opening_balance_usd;
            $inheritedCarry = $previous?->status === 'closed'
                ? (float) ($currency === 'GEL' ? $previous->carry_forward_balance : $previous->carry_forward_balance_usd)
                : 0.0;
            $allocated = max(round($opening - $inheritedCarry, 2), 0);

            $balances[$currency] = max(round($balances[$currency] - $allocated, 2), 0);
        }

        return $balances;
    }

    /** @return array{GEL: float, USD: float} */
    public function retainedCashByCurrency(?\DateTimeInterface $before = null, ?\DateTimeInterface $movementsBefore = null): array
    {
        $pool = array_fill_keys(array_keys(Currency::OPTIONS), 0.0);
        $days = CashboxDay::query()
            ->when($before, fn ($query) => $query->where('date', '<', $before))
            ->when($this->cashCutoverDate($before), fn ($query, $cutover) => $query->whereDate('date', '>=', $cutover))
            ->with('transactions')
            ->orderBy('date')
            ->orderBy('id')
            ->get();
        $previous = null;

        foreach ($days as $day) {
            foreach (array_keys(Currency::OPTIONS) as $currency) {
                $opening = (float) ($currency === 'GEL' ? $day->opening_balance : $day->opening_balance_usd);
                $inheritedCarry = $previous?->status === 'closed'
                    ? (float) ($currency === 'GEL' ? $previous->carry_forward_balance : $previous->carry_forward_balance_usd)
                    : 0.0;
                $poolAllocation = max(round($opening - $inheritedCarry, 2), 0);
                $pool[$currency] = max(round($pool[$currency] - $poolAllocation, 2), 0);

                if ($day->status !== 'closed') {
                    continue;
                }

                $cash = $day->transactions
                    ->where('currency', $currency)
                    ->where('payment_method', 'cash');
                $inflows = (float) $cash->whereIn('type', ['patient_payment', 'other_income', 'product_sale', 'cash_transfer_in'])->sum('amount');
                $expenses = (float) $cash->where('type', 'expense')->sum('amount');
                $withdrawals = (float) $cash->whereIn('type', ['cash_withdrawal', 'irrigator_withdrawal'])
                    ->filter(fn (CashboxTransaction $transaction): bool => $transaction->description !== self::CLOSING_HANDOVER_DESCRIPTION
                        && ! ($transaction->type === 'irrigator_withdrawal' && ($transaction->cash_usage_closed_source ?? $transaction->cash_usage_source) === 'withdrawn_cash'))
                    ->sum('amount');
                $transferOut = (float) $cash->where('type', 'cash_transfer_out')->sum('amount');
                $carry = (float) ($currency === 'GEL' ? $day->carry_forward_balance : $day->carry_forward_balance_usd);
                $actual = $currency === 'GEL' ? $day->actual_closing_balance : $day->actual_closing_balance_usd;
                $ledgerRetained = max(round($opening + $inflows - $expenses - $withdrawals - $carry, 2), 0);
                // A real physical count is authoritative, including shortages. Never replace
                // it with a larger theoretical ledger balance or erase its discrepancy.
                $countedRetained = $actual === null ? $ledgerRetained : max(round((float) $actual - $carry, 2), 0);

                $pool[$currency] = max(round($pool[$currency] + $countedRetained - $transferOut, 2), 0);
            }

            $previous = $day;
        }

        // Held-cash advances never touch a drawer day, but consume/restore its retained pool.
        $advanceMovements = PartnerFinanceTransaction::query()->where('type', 'employee_advance')->where('source', 'clinic')
            ->when($movementsBefore ?? $before, fn ($q, $date) => $q->where('transacted_at', '<', $date))
            ->when($this->cashCutoverDate($before), fn ($q, $cutover) => $q->where('transacted_at', '>=', $cutover))
            ->selectRaw("currency, SUM(CASE WHEN from_account = 'cash' THEN -amount ELSE amount END) AS adjustment")
            ->groupBy('currency')->pluck('adjustment', 'currency');
        foreach ($advanceMovements as $currency => $adjustment) {
            $pool[$currency] = round(($pool[$currency] ?? 0) + (float) $adjustment, 2);
        }

        foreach (array_keys($pool) as $currency) {
            $pool[$currency] = round($pool[$currency] + $this->heldCashAdjustment($movementsBefore ?? $before, $currency) + $this->historicalCashReceipts($movementsBefore ?? $before, $currency)
                - $this->accumulatedIrrigatorWithdrawals($movementsBefore ?? $before, $currency), 2);
        }

        return $pool;
    }

    private function accumulatedIrrigatorWithdrawals(?\DateTimeInterface $before, string $currency): float
    {
        return (float) CashboxTransaction::where('type', 'irrigator_withdrawal')->where('cash_usage_source', 'withdrawn_cash')
            ->where('currency', $currency)->when($before, fn ($query, $date) => $query->where('transaction_date', '<', $date))
            ->when($this->cashCutoverDate($before), fn ($query, $cutover) => $query->where('transaction_date', '>=', $cutover))
            ->sum('amount');
    }

    private function historicalCashReceipts(?\DateTimeInterface $before, string $currency): float
    {
        return (float) DB::table('payment_splits')->join('payments', 'payments.id', '=', 'payment_splits.payment_id')
            ->where('payments.is_historical', true)->whereNull('payments.deleted_at')
            ->where('payment_splits.payment_method', 'cash')->where('payment_splits.currency', $currency)
            ->when($before, fn ($q) => $q->where('payments.payment_date', '<', $before))
            ->when($this->cashCutoverDate($before), fn ($q, $cutover) => $q->where('payments.payment_date', '>=', $cutover))
            ->sum('payment_splits.amount');
    }

    private function heldCashAdjustment(?\DateTimeInterface $before = null, string $currency = 'GEL'): float
    {
        $query = FinanceTransaction::query()->where('cash_source', 'withdrawn_cash')->where('payment_method', 'cash')->where('currency', $currency)
            ->when($before, fn ($q) => $q->where('transaction_date', '<', $before))
            ->when($this->cashCutoverDate($before), fn ($q, $cutover) => $q->where('transaction_date', '>=', $cutover));

        return (float) $query->selectRaw("COALESCE(SUM(CASE WHEN type = 'expense' THEN -COALESCE(clinic_cash_gel, amount) ELSE COALESCE(clinic_cash_gel, amount) END), 0) AS adjustment")->value('adjustment');
    }

    /** The same physical ledger funds Finance cash operations and the current balance card. */
    public function physicalCashSnapshot(?\DateTimeInterface $before = null): array
    {
        $before ??= today()->addDay();
        $opening = FinanceOpeningBalance::where('source', 'cash')->where('effective_date', '<', $before)
            ->whereDate('effective_date', '<=', today())
            ->where('effective_date', function ($query) use ($before) {
                $query->from('finance_opening_balances')->selectRaw('MAX(effective_date)')->where('source', 'cash')
                    ->where('effective_date', '<', $before)->whereDate('effective_date', '<=', today());
            })->get()->keyBy('currency');
        // Legacy starting cash may predate explicit go-live openings. Later drawer
        // openings/carryovers move existing money and must never be added again.
        $first = $opening->isEmpty() ? CashboxDay::where('date', '<', $before)->oldest('date')->first() : null;
        $from = $opening->first()?->effective_date?->toDateString() ?? $first?->date->toDateString();
        $totals = $this->physicalCashQuery($before, $from)->toBase()
            ->selectRaw("currency, SUM(CASE WHEN type IN ('patient_payment','other_income','product_sale','cash_transfer_in') THEN amount ELSE 0 END) AS received,
                SUM(CASE WHEN type IN ('expense','cash_transfer_out','cash_withdrawal','irrigator_withdrawal') THEN amount ELSE 0 END) AS spent,
                SUM(CASE WHEN cash_transfer_id IS NOT NULL AND type = 'cash_transfer_in' THEN amount ELSE 0 END) AS internal_received,
                SUM(CASE WHEN cash_transfer_id IS NOT NULL AND type = 'cash_transfer_out' THEN amount ELSE 0 END) AS internal_spent")
            ->groupBy('currency')->get()->keyBy('currency');
        $cash = [];
        foreach (array_keys(Currency::OPTIONS) as $currency) {
            $initial = $opening->isNotEmpty() ? (float) ($opening->get($currency)?->amount ?? 0)
                : (float) ($currency === 'GEL' ? $first?->opening_balance : $first?->opening_balance_usd);
            $received = (float) ($totals->get($currency)?->received ?? 0);
            $spent = (float) ($totals->get($currency)?->spent ?? 0);
            $cash[$currency] = ['amount' => round($initial + $received - $spent, 2), 'opening' => $initial,
                'received' => round($received - (float) ($totals->get($currency)?->internal_received ?? 0), 2),
                'spent' => round($spent - (float) ($totals->get($currency)?->internal_spent ?? 0), 2), 'from_date' => $from,
                'as_of' => today()->toDateString(), 'day_id' => null, 'status' => 'ledger'];
        }

        foreach (array_keys($cash) as $currency) {
            $historical = $this->historicalCashReceipts($before, $currency);
            $cash[$currency]['amount'] = round($cash[$currency]['amount'] + $historical, 2);
            $cash[$currency]['received'] = round($cash[$currency]['received'] + $historical, 2);
            $adjustment = $this->heldCashAdjustment($before, $currency);
            $cash[$currency]['amount'] = round($cash[$currency]['amount'] + $adjustment, 2);
            $cash[$currency]['spent'] = round($cash[$currency]['spent'] - $adjustment, 2);
        }

        return $cash;
    }

    public function physicalCashQuery(?\DateTimeInterface $before = null, ?string $from = null): Builder
    {
        return CashboxTransaction::query()->where('payment_method', 'cash')
            ->where('transaction_date', '<', $before ?? today()->addDay())
            ->when($from, fn ($q) => $q->where('transaction_date', '>=', $from))
            ->whereIn('type', ['patient_payment', 'other_income', 'product_sale', 'cash_transfer_in', 'expense', 'cash_transfer_out', 'cash_withdrawal', 'irrigator_withdrawal'])
            ->where(fn ($q) => $q->where('type', '!=', 'cash_withdrawal')->orWhereNull('description')->orWhere('description', '!=', self::CLOSING_HANDOVER_DESCRIPTION));
    }

    /** @return array{GEL: float, USD: float} */
    public function physicalCashBalances(?\DateTimeInterface $before = null): array
    {
        return array_map(fn ($cash) => $cash['amount'], $this->physicalCashSnapshot($before));
    }

    public function close(CashboxDay $day, float $actual, float $carry, ?string $notes = null, float $actualUsd = 0, float $carryUsd = 0, bool $automatic = false): void
    {
        if ($day->date->gt(today())) {
            throw ValidationException::withMessages(['actual_closing_balance' => 'მომავალი დღის სალაროს დახურვა შეუძლებელია.']);
        }
        $oldestUnclosed = $this->unclosedOperationalDays()->whereDate('date', '<', $day->date)->oldest('date')->first();

        if ($oldestUnclosed) {
            throw ValidationException::withMessages([
                'actual_closing_balance' => 'ჯერ უნდა დაიხუროს '.$oldestUnclosed->date->format('d.m.Y').' დღის სალარო.',
            ]);
        }

        if ($day->status === 'closed') {
            throw ValidationException::withMessages(['actual_closing_balance' => 'ეს დღე უკვე დახურულია.']);
        }
        if ($actual < 0 || $carry < 0 || $carry > $actual || $actualUsd < 0 || $carryUsd < 0 || $carryUsd > $actualUsd) {
            throw ValidationException::withMessages(['carry_forward_balance' => 'დასატოვებელი თანხა უნდა იყოს 0-დან ფაქტობრივ ნაშთამდე.']);
        }

        DB::transaction(function () use ($day, $actual, $carry, $notes, $actualUsd, $carryUsd, $automatic): void {
            CashboxWorkflow::lock();
            $lockedDay = CashboxDay::query()->lockForUpdate()->findOrFail($day->getKey());

            if ($lockedDay->status === 'closed') {
                throw ValidationException::withMessages(['actual_closing_balance' => 'ეს დღე უკვე დახურულია.']);
            }

            $lockedOldest = $this->unclosedOperationalDays()
                ->whereDate('date', '<', $lockedDay->date)
                ->oldest('date')
                ->lockForUpdate()
                ->first();

            if ($lockedOldest) {
                throw ValidationException::withMessages([
                    'actual_closing_balance' => 'ჯერ უნდა დაიხუროს '.($lockedOldest?->date->format('d.m.Y') ?? 'უფრო ძველი').' დღის სალარო.',
                ]);
            }

            $summary = $this->summary($lockedDay);
            if ($automatic && ($lockedDay->date->toDateString() < AutomaticCashboxClosing::START
                || $carry != 0 || $carryUsd != 0 || $actual < 0 || $actualUsd < 0
                || Money::minorUnits($actual) !== Money::minorUnits($summary['expectedByCurrency']['GEL'])
                || Money::minorUnits($actualUsd) !== Money::minorUnits($summary['expectedByCurrency']['USD']))) {
                throw ValidationException::withMessages(['actual_closing_balance' => __('cashbox.inconsistent_balance')]);
            }
            $before = $lockedDay->getAttributes();
            $lockedDay->update([
                'expected_closing_balance' => $summary['expectedByCurrency']['GEL'],
                'expected_closing_balance_usd' => $summary['expectedByCurrency']['USD'],
                'actual_closing_balance' => $actual, 'actual_closing_balance_usd' => $actualUsd,
                'cash_withdrawal_total' => $summary['withdrawalsByCurrency']['GEL'],
                'cash_withdrawal_total_usd' => $summary['withdrawalsByCurrency']['USD'],
                'carry_forward_balance' => $carry, 'carry_forward_balance_usd' => $carryUsd,
                'status' => 'closed', 'closed_at' => now(), 'closed_by' => auth()->id(), 'notes' => $notes,
                'automatically_closed' => $automatic,
            ]);

            $following = $automatic ? CashboxDay::whereDate('date', '>', $lockedDay->date)->oldest('date')->first() : null;
            if ($following?->status === 'closed') {
                $previous = CashboxDay::cashContinuity()->whereDate('date', '<', $lockedDay->date)->latest('date')->first();
                $anchor = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', $following->date)->exists();
                if (! $anchor && $previous?->status === 'closed'
                    && ((float) $previous->carry_forward_balance != 0 || (float) $previous->carry_forward_balance_usd != 0)) {
                    throw ValidationException::withMessages(['opening_balance' => __('cashbox.manual_review_required')]);
                }
            }
            $next = CashboxDay::whereDate('date', '>', $lockedDay->date)
                ->where('status', 'open')
                ->when($following?->status === 'closed', fn ($query) => $query->whereDate('date', '<', $following->date))
                ->when(! $automatic, fn ($query) => $query->where(fn (Builder $query) => $query->operational()->orWhereDate('date', today())))
                ->oldest('date')
                ->first();
            if ($next) {
                $explicit = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', $next->date)->pluck('amount', 'currency');
                $oldBase = ['GEL' => 0, 'USD' => 0];
                // A later workspace can predate creation of a missed earlier day.
                // Remove only an inherited carry proven by the original creation chronology.
                if ($explicit->isEmpty() && $next->id < $lockedDay->id) {
                    $predecessor = CashboxDay::cashContinuity()->whereKeyNot($lockedDay->id)->whereDate('date', '<', $next->date)->latest('date')->first();
                    if ($predecessor?->status === 'closed') {
                        if (! $predecessor->closed_at || ! $next->opened_at) {
                            if ((float) $predecessor->carry_forward_balance != 0 || (float) $predecessor->carry_forward_balance_usd != 0) {
                                throw ValidationException::withMessages(['opening_balance' => __('cashbox.inconsistent_balance')]);
                            }
                        } elseif ($predecessor->closed_at->lte($next->opened_at)) {
                            $oldBase = ['GEL' => (float) $predecessor->carry_forward_balance, 'USD' => (float) $predecessor->carry_forward_balance_usd];
                        }
                    }
                }
                $newOpening = ['GEL' => round((float) $next->opening_balance - $oldBase['GEL'] + $carry, 2),
                    'USD' => round((float) $next->opening_balance_usd - $oldBase['USD'] + $carryUsd, 2)];
                if (min($newOpening) < 0) {
                    throw ValidationException::withMessages(['opening_balance' => __('cashbox.inconsistent_balance')]);
                }
                $next->update(['opening_balance' => $explicit->isNotEmpty() ? $explicit->get('GEL', 0) : $newOpening['GEL'],
                    'opening_balance_usd' => $explicit->isNotEmpty() ? $explicit->get('USD', 0) : $newOpening['USD']]);
            }
            if (! $automatic) {
                CashboxClosingAudit::create(['cashbox_day_id' => $lockedDay->id, 'user_id' => auth()->id(),
                    'action' => 'manual_close', 'reason' => $notes ?: 'Explicit manual closing',
                    'before_values' => $before, 'after_values' => $lockedDay->fresh()->getAttributes(), 'created_at' => now()]);
            }
        });

        $day->refresh();
    }
}
