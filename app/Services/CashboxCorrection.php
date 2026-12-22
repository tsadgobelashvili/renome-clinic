<?php

namespace App\Services;

use App\Models\CashboxClosingAudit;
use App\Models\CashboxDay;
use App\Models\CashboxTransaction;
use App\Models\FinanceOpeningBalance;
use App\Models\Payment;
use App\Support\CashboxManager;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Explicit Owner corrections only. Never run by the scheduler or on page load. */
final class CashboxCorrection
{
    private static bool $active = false;

    public static function active(): bool
    {
        return self::$active;
    }

    public static function isCalculatedClosing(CashboxDay $day): bool
    {
        return $day->automatically_closed && $day->date->toDateString() >= AutomaticCashboxClosing::START;
    }

    public static function affectsCashbox(Model $source, array $data = []): bool
    {
        return $source instanceof Payment || $source instanceof CashboxDay
            || in_array($source->cash_source, ['current_cashier', 'withdrawn_cash'], true)
            || in_array($data['cash_source'] ?? null, ['current_cashier', 'withdrawn_cash'], true);
    }

    public function run(Model $source, array $options, callable $change): mixed
    {
        if (self::$active) {
            return $change();
        }

        return DB::transaction(function () use ($source, $options, $change) {
            CashboxWorkflow::lock();
            $source = $source->newQuery()->lockForUpdate()->findOrFail($source->id);
            $dates = array_filter([
                substr((string) ($source->payment_date ?? $source->transaction_date ?? $source->date), 0, 10),
                isset($options['payment_date']) ? substr($options['payment_date'], 0, 10) : null,
                isset($options['transaction_date']) ? substr($options['transaction_date'], 0, 10) : null,
            ]);
            $from = min($dates);
            $days = CashboxDay::whereDate('date', '>=', $from)->orderBy('date')->lockForUpdate()->get();
            $closed = $days->where('status', 'closed');
            // Even an earlier open-day receipt can affect later accumulated-cash allocations.
            if ($closed->isEmpty()) {
                self::$active = true;
                try {
                    return $change();
                } finally {
                    self::$active = false;
                }
            }
            abort_unless(auth()->user()?->canManageOwnerModules(), 403);
            $reason = trim((string) ($options['correction_reason'] ?? ''));
            if ($reason === '') {
                $this->fail('reason_required');
            }
            $beforeSource = $this->snapshot($source);
            $before = $days->mapWithKeys(fn ($day) => [$day->id => $day->getAttributes()])->all();
            self::$active = true;
            try {
                $result = $change();
                $this->reconcile($days, $before, (bool) ($options['review_manual_closing'] ?? false));
                $this->validateBalances($from);
                $afterSource = $source->fresh();
                CashboxClosingAudit::create([
                    'cashbox_day_id' => $source instanceof CashboxDay ? $source->id : null,
                    'user_id' => auth()->id(), 'action' => 'owner_correction',
                    'subject' => $source->getMorphClass().':'.$source->id, 'reason' => $reason,
                    'before_values' => ['source' => $beforeSource, 'days' => $before],
                    'after_values' => ['source' => $afterSource ? $this->snapshot($afterSource) : null,
                        'days' => $days->mapWithKeys(fn ($day) => [$day->id => $day->fresh()->getAttributes()])->all(),
                        'manual_review' => (bool) ($options['review_manual_closing'] ?? false)],
                    'created_at' => now(),
                ]);

                return $result;
            } finally {
                self::$active = false;
            }
        }, 3);
    }

    public function correctClosing(CashboxDay $day, array $data): void
    {
        abort_unless(auth()->user()?->canManageOwnerModules(), 403);
        $this->run($day, $data, function () use ($day, $data): void {
            $day = CashboxDay::lockForUpdate()->findOrFail($day->id);
            if ($day->status !== 'closed') {
                $this->fail('closed_required');
            }
            if (! ($data['review_manual_closing'] ?? false)) {
                $this->fail('manual_review_required');
            }
            if (self::isCalculatedClosing($day)) {
                // System counts are derived, never replaced by an arbitrary physical count.
                $day->update(['notes' => $data['notes'] ?? $day->notes]);

                return;
            }
            $values = validator($data, [
                'actual_closing_balance' => 'required|numeric|min:0|decimal:0,2',
                'actual_closing_balance_usd' => 'required|numeric|min:0|decimal:0,2',
                'carry_forward_balance' => 'required|numeric|min:0|decimal:0,2',
                'carry_forward_balance_usd' => 'required|numeric|min:0|decimal:0,2',
                'notes' => 'nullable|string|max:2000',
            ])->validate();
            $day->update($values);
        });
    }

    private function reconcile($days, array $before, bool $review): void
    {
        $manager = app(CashboxManager::class);
        foreach ($days as $original) {
            $day = $original->fresh();
            $old = $before[$day->id];
            $updates = [];
            $anchor = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', $day->date)->exists();
            $previous = CashboxDay::cashContinuity()->whereDate('date', '<', $day->date)->latest('date')->first();
            foreach (['GEL' => '', 'USD' => '_usd'] as $currency => $suffix) {
                $delta = $previous?->status === 'closed' && isset($before[$previous->id])
                    ? round((float) $previous->{'carry_forward_balance'.$suffix} - (float) $before[$previous->id]['carry_forward_balance'.$suffix], 2) : 0;
                if ($delta != 0 && ! $anchor) {
                    $updates['opening_balance'.$suffix] = round((float) $day->{'opening_balance'.$suffix} + $delta, 2);
                }
            }
            if ($updates) {
                $day->update($updates);
            }
            if ($day->status !== 'closed') {
                continue;
            }
            $summary = $manager->summary($day);
            $updates = [];
            foreach (['GEL' => '', 'USD' => '_usd'] as $currency => $suffix) {
                $expected = $summary['expectedByCurrency'][$currency];
                $actual = (float) $day->{'actual_closing_balance'.$suffix};
                $carry = (float) $day->{'carry_forward_balance'.$suffix};
                $changed = Money::minorUnits($expected) !== Money::minorUnits($old['expected_closing_balance'.$suffix])
                    || Money::minorUnits($actual) !== Money::minorUnits($old['actual_closing_balance'.$suffix])
                    || Money::minorUnits($carry) !== Money::minorUnits($old['carry_forward_balance'.$suffix])
                    || Money::minorUnits($summary['withdrawalsByCurrency'][$currency]) !== Money::minorUnits($old['cash_withdrawal_total'.$suffix]);
                if (! $changed) {
                    continue;
                }
                if ($expected < 0 || $actual < 0 || $carry < 0) {
                    $this->fail('inconsistent_balance');
                }
                if (self::isCalculatedClosing($day)) {
                    if ($carry !== 0.0) {
                        $this->fail('inconsistent_balance');
                    }
                    $updates['actual_closing_balance'.$suffix] = $actual = $expected;
                } else {
                    $oldDiscrepancy = Money::minorUnits($old['actual_closing_balance'.$suffix]) - Money::minorUnits($old['expected_closing_balance'.$suffix]);
                    $newDiscrepancy = Money::minorUnits($actual) - Money::minorUnits($expected);
                    if (! $review && ($old['actual_closing_balance'.$suffix] === null || $oldDiscrepancy !== 0 || $newDiscrepancy !== 0
                        || Money::minorUnits($carry) !== Money::minorUnits($old['carry_forward_balance'.$suffix]))) {
                        $this->fail('manual_review_required');
                    }
                    // Original physical count and chosen carry remain unchanged unless the Owner
                    // explicitly edits this closing. The immutable audit retains every old discrepancy.
                }
                $transferOut = (float) $day->transactions()->where('type', 'cash_transfer_out')->where('currency', $currency)->sum('amount');
                if ($carry > $actual || $transferOut > round($actual - $carry, 2)) {
                    $this->fail('invalid_carry');
                }
                $updates['expected_closing_balance'.$suffix] = $expected;
                $updates['cash_withdrawal_total'.$suffix] = $summary['withdrawalsByCurrency'][$currency];
            }
            if ($updates) {
                $day->update($updates);
            }
        }
    }

    public function validateBalances(string $from): void
    {
        $manager = app(CashboxManager::class);
        foreach (CashboxDay::whereDate('date', '>=', $from)->orderBy('date')->get() as $day) {
            $previous = CashboxDay::cashContinuity()->whereDate('date', '<', $day->date)->latest('date')->first();
            $anchor = FinanceOpeningBalance::where('source', 'cash')->whereDate('effective_date', $day->date)->exists();
            $pool = $manager->retainedCashByCurrency($day->date->copy()->startOfDay());
            foreach (['GEL' => '', 'USD' => '_usd'] as $currency => $suffix) {
                $carry = $previous?->status === 'closed' ? (float) $previous->{'carry_forward_balance'.$suffix} : 0;
                $allocation = round((float) $day->{'opening_balance'.$suffix} - $carry, 2);
                if ($allocation < 0 || (! $anchor && $previous && $allocation > $pool[$currency] + 0.001)) {
                    $this->fail('invalid_allocation');
                }
                if ($manager->summary($day)['expectedByCurrency'][$currency] < 0) {
                    $this->fail('inconsistent_balance');
                }
            }
        }
        foreach ($manager->retainedCashByCurrency() as $balance) {
            if ($balance < 0) {
                $this->fail('invalid_allocation');
            }
        }
    }

    private function snapshot(Model $source): array
    {
        return ['attributes' => $source->getAttributes(),
            'splits' => $source instanceof Payment ? $source->splits()->orderBy('id')->get()->toArray() : null,
            'movements' => $source instanceof CashboxDay ? $source->transactions()->orderBy('id')->get()->toArray()
                : CashboxTransaction::where($source instanceof Payment ? 'payment_id' : 'finance_transaction_id', $source->id)->orderBy('id')->get()->toArray()];
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages([$key === 'manual_review_required' ? 'review_manual_closing' : 'correction_reason' => __('cashbox.'.$key)]);
    }
}
