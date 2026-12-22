<?php

namespace App\Support;

use App\Models\EmployeeSalaryRate;
use App\Models\EmployeeSalarySettlement;

/** Included-work snapshots only, never an allocation of cash payments to units. */
final class TechnicianSalaryHistoryQuantities
{
    public static function present(EmployeeSalarySettlement $settlement): array
    {
        if ($settlement->salary_type === 'fixed') {
            return ['fixed' => true, 'groups' => [], 'qualified' => false];
        }
        // The history query eager-loads items. Never fetch live laboratory quantities.
        $items = $settlement->getRelation('items');
        $types = EmployeeSalaryRate::workTypes();
        $groups = $items->groupBy('work_type')->map(function ($items, $type) use ($types): array {
            $known = filled($type) && $items->every(fn ($item) => $item->quantity !== null
                && is_numeric($item->quantity) && (float) $item->quantity >= 0
                && (float) $item->quantity === (float) (int) $item->quantity);

            return ['label' => $types[$type] ?? (filled($type) ? $type : __('employees.salary.quantities_unavailable')),
                'quantity' => $known ? $items->sum('quantity') : null];
        })->values()->all();
        $credits = collect($settlement->settings_snapshot['modeling_credits'] ?? []);
        $qualified = (float) $settlement->closing_carry_gel > 0 || (float) $settlement->opening_carry_gel > 0
            || $settlement->actual_paid_gel === null || (float) $settlement->actual_paid_gel < (float) $settlement->total_gel
            || $items->contains(fn ($item) => (float) $item->amount_gel <= 0)
            || $credits->sum('material_credit_gel') > 0
            || array_sum($settlement->settings_snapshot['modeling_carry_reductions'] ?? []) > 0;

        return ['fixed' => false, 'groups' => $groups, 'qualified' => $qualified];
    }
}
