<?php

namespace App\Filament\Pages\Concerns;

use App\Services\ExpenseDimensions;
use App\Services\Finance\AccountingLedger;
use App\Services\Finance\CashOutflowReport;
use App\Services\Finance\EntryDetails;
use App\Services\Finance\LiquidityReport;
use App\Support\GroupedLedgerRows;

trait HasFinanceOverview
{
    public string $overviewSearch = '';

    public string $overviewType = '';

    public string $overviewClassification = '';

    public function updatedOverviewSearch(): void
    {
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public function updatedOverviewType(): void
    {
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public function updatedOverviewClassification(): void
    {
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public string $overviewCard = '';

    public string $overviewCategory = '';

    public string $overviewSubcategory = '';

    public string $moneySource = 'all';

    public string $businessSource = 'all';

    public string $overviewCurrency = '';

    public string $cashDirection = 'all';

    public function updatedCashDirection(): void
    {
        $this->resetPage('overviewPage');
    }

    public string $expenseGrouping = 'direction';

    public ?int $expenseDirectionFilter = null;

    public ?int $expenseTypeFilter = null;

    public function updatedExpenseGrouping(): void
    {
        $this->updatedMoneySource();
    }

    public function updatedExpenseDirectionFilter(): void
    {
        $this->updatedMoneySource();
    }

    public function updatedExpenseTypeFilter(): void
    {
        $this->updatedMoneySource();
    }

    public function selectOverviewCard(string $card): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($card, ['cash', 'bank', 'card', 'revenue', 'expenses', 'profit', 'cash_outflow', ''], true), 422);
        $this->overviewCard = $this->overviewCard === $card ? '' : $card;
        $this->cashDirection = 'all';
        $this->overviewCategory = '';
        $this->overviewSubcategory = '';
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public function selectExpenseCategory(string $key): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->overviewCard === 'expenses' && preg_match('/^(\d+|review)$/', $key), 422);
        $this->overviewCategory = $this->overviewCategory === $key ? '' : $key;
        $this->overviewSubcategory = '';
        $this->resetPage('overviewPage');
    }

    public function updatedMoneySource(): void
    {
        $this->overviewCategory = '';
        $this->overviewSubcategory = '';
        $this->resetPage('overviewPage');
    }

    public function selectCashOutflowGroup(string $group): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->overviewCard === 'cash_outflow' && in_array($group, ['expenses', 'bank_deposit', 'owner_withdrawal', 'other'], true), 422);
        $this->overviewCategory = $this->overviewCategory === $group ? '' : $group;
        $this->resetPage('overviewPage');
    }

    public function updatedOverviewCurrency(): void
    {
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public function updatedBusinessSource(): void
    {
        $this->overviewCategory = '';
        $this->overviewSubcategory = '';
        $this->resetPage('overviewPage');
        $this->resetPage('exchangePage');
    }

    public function selectExpenseSubcategory(string $key): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->overviewCard === 'expenses' && $this->overviewCategory !== ''
            && preg_match($this->expenseGrouping === 'direction' ? '/^(\d+|review|product-group:\d+)$/' : '/^(\d+|review)$/', $key), 422);
        $this->overviewSubcategory = $this->overviewSubcategory === $key ? '' : $key;
        $this->resetPage('overviewPage');
    }

    protected function overviewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $validator = validator($this->only(['dateFrom', 'dateUntil', 'moneySource', 'overviewCurrency', 'businessSource']), [
            'dateFrom' => 'required|date_format:Y-m-d', 'dateUntil' => 'required|date_format:Y-m-d|after_or_equal:dateFrom',
            'moneySource' => 'in:all,cash,bank', 'overviewCurrency' => 'nullable|regex:/^[A-Z]{3}$/',
            'businessSource' => 'in:all,clinic,israeli',
        ]);
        $liquidity = app(LiquidityReport::class)->current(in_array($this->businessSource, ['clinic', 'israeli'], true) ? $this->businessSource : 'all', $this->bogBalance);
        $ledger = app(AccountingLedger::class);
        $pnl = $validator->fails() ? collect() : $ledger->pnlTotals($this->dateFrom, $this->dateUntil, $this->moneySource, '', $this->businessSource)->keyBy('currency');
        $cardAmounts = $validator->fails() ? collect() : $ledger->cardAmounts($this->dateFrom, $this->dateUntil, $this->businessSource)
            ->selectRaw('currency, SUM(amount) AS amount')->groupBy('currency')->get()->keyBy('currency');
        $outflows = app(CashOutflowReport::class);
        $outflowTotals = $validator->fails() ? collect() : $outflows->independentTotals($this->dateFrom, $this->dateUntil, $this->businessSource);
        $currencies = collect(array_keys($liquidity['totals']))->merge($pnl->keys())->merge($outflowTotals->keys())->merge($cardAmounts->keys())->push($this->overviewCurrency)->filter()->unique()->sort();
        $figures = [];
        foreach ($currencies as $currency) {
            $figures[$currency] = [
                ...($liquidity['totals'][$currency] ?? ['cash' => 0, 'bank' => null, 'available' => null]),
                'card' => (float) ($cardAmounts->get($currency)?->amount ?? 0),
                'cash_outflow' => (float) ($outflowTotals->get($currency)?->amount ?? 0),
                'revenue' => (float) ($pnl->get($currency)?->revenue ?? 0), 'expenses' => (float) ($pnl->get($currency)?->expenses ?? 0), 'profit' => (float) ($pnl->get($currency)?->profit ?? 0),
            ];
        }
        $groups = collect();
        $subgroups = collect();
        $details = null;
        $cashMovementTotals = collect();
        $cashResultCount = 0;
        $outflowGroups = collect();
        $exchangeOperations = null;
        if ($this->overviewCard === 'cash') {
            $liquidity['cash'] = $outflows->equation($liquidity['cash'], in_array($this->businessSource, ['clinic', 'israeli'], true) ? $this->businessSource : 'all');
        }
        $recordFrom = trim($this->overviewSearch) !== '' ? null : $this->dateFrom;
        $recordUntil = trim($this->overviewSearch) !== '' ? null : $this->dateUntil;
        if (! $validator->fails()) {
            $query = null;
            if (in_array($this->overviewCard, ['revenue', 'expenses'], true)) {
                if ($this->overviewCard === 'expenses') {
                    $entries = $ledger->dimensionEntries($this->dateFrom, $this->dateUntil, $this->moneySource, $this->overviewCurrency,
                        $this->businessSource, $this->expenseGrouping, $this->expenseDirectionFilter, $this->expenseTypeFilter);
                    $groups = $ledger->dimensionGroups($entries);
                    if ($this->overviewCategory !== '') {
                        $subgroups = $ledger->dimensionGroups($entries, $this->overviewCategory);
                        if ($this->overviewSubcategory !== '') {
                            $query = $entries->where('dimension_group', $this->overviewCategory)->where('dimension_subgroup', $this->overviewSubcategory);
                        }
                    }
                } else {
                    $query = $ledger->pnl($this->dateFrom, $this->dateUntil, $this->moneySource, $this->businessSource)->where('metric', 'revenue');
                }
            } elseif ($this->overviewCard === 'cash_outflow') {
                $outflowGroups = $outflows->independentGroups($this->dateFrom, $this->dateUntil, $this->businessSource, $this->overviewCurrency);
                $exchangeOperations = $outflows->exchanges($recordFrom, $recordUntil, $this->businessSource, $this->overviewCurrency)
                    ->when(trim($this->overviewSearch) !== '', fn ($q) => $q->where(function ($q): void {
                        $search = '%'.mb_strtolower($this->overviewSearch).'%';
                        $q->whereRaw('LOWER(notes) LIKE ?', [$search])->orWhereRaw('LOWER(recipient) LIKE ?', [$search]);
                    }))
                    ->when($this->overviewType !== '', fn ($q) => $q->where('type', $this->overviewType))
                    // Exchanges have no operating-expense classification.
                    ->when($this->overviewClassification !== '', fn ($q) => $q->whereRaw('1 = 0'))
                    ->orderByDesc('transacted_at')->orderByDesc('id')->simplePaginate(25, pageName: 'exchangePage');
                if ($this->overviewCategory !== '') {
                    $query = $outflows->independentEntries($this->dateFrom, $this->dateUntil, $this->businessSource)->where('group_key', $this->overviewCategory);
                }
            } elseif ($this->overviewCard === 'card') {
                $query = $ledger->cardAmounts($this->dateFrom, $this->dateUntil, $this->businessSource);
            } elseif ($this->overviewCard === 'bank') {
                // Full banking history belongs on the separate Bank page.
                $query = null;
            } elseif ($this->overviewCard === 'cash') {
                $query = $outflows->movements($this->dateFrom, $this->dateUntil, $this->businessSource, $this->cashDirection);
            }
            // Only row queries use the search range; all summaries above retain the calendar range.
            $query = $this->overviewRecordQuery($recordFrom, $recordUntil);
            if ($query) {
                $query = app(EntryDetails::class)->query($query, rsClassification: $this->overviewCard === 'expenses' && $this->expenseGrouping === 'direction', searchable: $this->overviewCard === 'cash' && trim($this->overviewSearch) !== '')
                    ->when(trim($this->overviewSearch) !== '', function ($q) {
                        if ($this->overviewCard === 'cash') {
                            return app(\App\Services\Finance\CashMovementSearch::class)->apply($q, $this->overviewSearch);
                        }
                        return $q->where(function ($q) {
                            foreach (['detail_patient', 'detail_recipient', 'detail_notes', 'description'] as $field) {
                                $q->orWhereRaw('LOWER('.$field.') LIKE ?', ['%'.mb_strtolower($this->overviewSearch).'%']);
                            }
                        });
                    })
                    ->when($this->overviewType !== '', fn ($q) => $q->where('detail_type', $this->overviewType))
                    ->when($this->overviewClassification !== '', fn ($q) => $q->where(fn ($q) => $q
                        ->whereRaw('LOWER(detail_category) LIKE ?', ['%'.mb_strtolower($this->overviewClassification).'%'])
                        ->orWhereRaw('LOWER(detail_subcategory) LIKE ?', ['%'.mb_strtolower($this->overviewClassification).'%'])));
                $query->when($this->overviewCurrency !== '', fn ($q) => $q->where('currency', $this->overviewCurrency));
                if ($this->overviewCard === 'cash') {
                    $cashResultCount = (clone $query)->count();
                    $periodQuery = app(EntryDetails::class)->query($this->overviewRecordQuery($this->dateFrom, $this->dateUntil))
                        ->when($this->overviewType !== '', fn ($q) => $q->where('detail_type', $this->overviewType))
                        ->when($this->overviewClassification !== '', fn ($q) => $q->where(fn ($q) => $q
                            ->whereRaw('LOWER(detail_category) LIKE ?', ['%'.mb_strtolower($this->overviewClassification).'%'])
                            ->orWhereRaw('LOWER(detail_subcategory) LIKE ?', ['%'.mb_strtolower($this->overviewClassification).'%'])))
                        ->when($this->overviewCurrency !== '', fn ($q) => $q->where('currency', $this->overviewCurrency));
                    $cashMovementTotals = $periodQuery->selectRaw("currency, COUNT(*) AS row_count,
                        SUM(CASE WHEN metric = 'inflow' THEN amount ELSE 0 END) AS inflow,
                        SUM(CASE WHEN metric = 'outflow' THEN amount ELSE 0 END) AS outflow")
                        ->groupBy('currency')->orderBy('currency')->get();
                }
                $salaryCategory = app(ExpenseDimensions::class)->id('direction', 'employee_salaries');
                $isSalaryList = $this->overviewCard === 'expenses' && $salaryCategory
                    && ! (clone $query)->where(fn ($q) => $q->whereNull('expense_direction_id')->orWhere('expense_direction_id', '!=', $salaryCategory))->exists();
                if ($isSalaryList) {
                    $details = GroupedLedgerRows::paginate($query->select('*'),
                        "COALESCE(NULLIF(TRIM(counterparty), ''), entry_key)", 'entry_date', 'overviewPage');
                } else {
                    $details = $query->orderByDesc('entry_date')->orderBy('entry_key')->simplePaginate(25, pageName: 'overviewPage');
                    if ($this->overviewCard === 'expenses' && $this->expenseGrouping === 'direction') {
                        app(EntryDetails::class)->withRsInvoices($details->getCollection());
                    }
                }
            }
        }

        return ['figures' => $this->overviewCurrency ? array_intersect_key($figures, [$this->overviewCurrency => true]) : $figures,
            'overviewCurrencies' => $currencies, 'liquidity' => $liquidity, 'expenseGroups' => $groups, 'expenseSubgroups' => $subgroups, 'overviewDetails' => $details,
            'outflowGroups' => $outflowGroups, 'cashMovementTotals' => $cashMovementTotals, 'cashResultCount' => $cashResultCount, 'exchangeOperations' => $exchangeOperations,
            'dateError' => $validator->fails() ? $validator->errors()->first() : null];
    }
    /** Search results only. Report figures and eligibility never call this method. */
    private function overviewRecordQuery(?string $from, ?string $until)
    {
        $ledger = app(AccountingLedger::class);
        $outflows = app(CashOutflowReport::class);
        $searching = trim($this->overviewSearch) !== '';
        return match ($this->overviewCard) {
            'revenue' => $ledger->pnl($from, $until, $this->moneySource, $this->businessSource)->where('metric', 'revenue'),
            'expenses' => ($searching || ($this->overviewCategory !== '' && $this->overviewSubcategory !== ''))
                ? $ledger->dimensionEntries($from, $until, $this->moneySource, $this->overviewCurrency,
                    $this->businessSource, $this->expenseGrouping, $this->expenseDirectionFilter, $this->expenseTypeFilter)
                    ->when($this->overviewCategory !== '', fn ($q) => $q->where('dimension_group', $this->overviewCategory))
                    ->when($this->overviewSubcategory !== '', fn ($q) => $q->where('dimension_subgroup', $this->overviewSubcategory)) : null,
            'cash_outflow' => ($searching || $this->overviewCategory !== '')
                ? $outflows->independentEntries($from, $until, $this->businessSource)
                    ->when($this->overviewCategory !== '', fn ($q) => $q->where('group_key', $this->overviewCategory)) : null,
            'card' => $ledger->cardAmounts($from, $until, $this->businessSource),
            'cash' => $outflows->movements($from, $until, $this->businessSource, $this->cashDirection),
            default => null,
        };
    }

}
