<?php

namespace App\Services;

use App\Models\FinanceTransaction;
use App\Models\PartnerFinanceTransaction;
use App\Models\Purchase;
use App\Support\CashboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceManager
{
    public function __construct(private readonly CashboxManager $cashboxManager) {}

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): FinanceTransaction|PartnerFinanceTransaction
    {
        $attributes = app(ManualMaterialPurchase::class)->prepare($attributes);
        if (($attributes['type'] ?? null) === 'expense'
            && ($attributes['cash_source'] ?? null) === PartnerFinanceTransaction::SOURCE_ISRAELI) {
            return app(FinanceUsdUsageService::class)->recordIsraeliCashExpense($attributes);
        }

        return DB::transaction(function () use ($attributes): FinanceTransaction {
            if (in_array($attributes['cash_source'] ?? null, ['current_cashier', 'withdrawn_cash'], true)) {
                CashboxWorkflow::lock();
            }
            if (($attributes['type'] ?? null) === 'expense' && filled($attributes['purchase_id'] ?? null)) {
                app(PurchaseReconciliation::class)->assertValid(Purchase::lockForUpdate()->findOrFail($attributes['purchase_id']));
            }
            $transaction = FinanceTransaction::create($attributes);
            $this->cashboxManager->syncFinanceTransaction($transaction);

            return $transaction->load('cashboxTransaction');
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(FinanceTransaction $transaction, array $attributes): FinanceTransaction
    {
        if (! CashboxCorrection::active() && ($transaction->cash_source === 'current_cashier'
            || in_array($attributes['cash_source'] ?? null, ['current_cashier', 'withdrawn_cash'], true) || $transaction->cash_source === 'withdrawn_cash')) {
            return app(CashboxCorrection::class)->run($transaction, $attributes,
                fn () => $this->update($transaction, $attributes));
        }

        return DB::transaction(function () use ($transaction, $attributes): FinanceTransaction {
            $transaction->refresh();
            unset($attributes['correction_reason'], $attributes['review_manual_closing']);
            $attributes = app(ManualMaterialPurchase::class)->prepare($attributes, $transaction);
            $transaction->update($attributes);
            $this->cashboxManager->syncFinanceTransaction($transaction);

            return $transaction->refresh()->load('cashboxTransaction');
        });
    }

    public function delete(FinanceTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            if ($transaction->clinic_cash_gel !== null) {
                throw ValidationException::withMessages(['amount' => __('employees.salary.reverse_only')]);
            }
            $this->cashboxManager->removeFinanceTransaction($transaction);
            $transaction->delete();
        });
    }
}
