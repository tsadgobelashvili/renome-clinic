<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\SalaryPayout;
use App\Models\SalaryRoundingClosure;
use App\Models\SalarySettlement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalaryRoundingClosureService
{
    public function approve(SalarySettlement $settlement, array $approval, User $actor, float $difference, float $original, ?SalaryPayout $payout = null): SalaryRoundingClosure
    {
        abort_unless($actor->is_active && $actor->isOwner(), 403);
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Closure requires the shared balance/doctor/settlement transaction.');
        }
        $storedDifference = round((float) $settlement->amount_payable - (float) $settlement->payouts()->sum('total_gel'), 2);
        if ($payout) {
            $storedDifference -= max(0, round((float) $payout->actual_paid_gel - ((float) $payout->total_gel - (float) $payout->advance_applied_gel - (float) $payout->external_deduction_gel), 2));
        }
        if (Money::minorUnits($difference) !== Money::minorUnits($storedDifference)) {
            throw ValidationException::withMessages(['closure' => 'სხვაობა არ ემთხვევა შენახულ გაცემებს.']);
        }
        validator($approval, ['confirmed' => 'required|accepted', 'expected_adjustment' => 'required|numeric|decimal:0,2', 'reason' => 'required|string|min:3|max:2000',
            'large_confirmed' => abs($difference) > 10 ? 'required|accepted' : 'nullable|boolean'])->validate();
        if (! $settlement->uses_allocations || $settlement->patient_group_slug !== 'israel-partner' || $settlement->currency !== 'GEL' || $settlement->status !== 'confirmed'
            || Money::minorUnits($difference) === 0 || Money::minorUnits($approval['expected_adjustment']) !== Money::minorUnits($difference)
            || $settlement->roundingClosure()->exists()) {
            throw ValidationException::withMessages(['closure' => 'ნაშთი შეიცვალა ან უკვე დახურულია. განაახლეთ და ხელახლა დაადასტურეთ ზუსტი სხვაობა.']);
        }

        return SalaryRoundingClosure::create(['salary_settlement_id' => $settlement->id, 'salary_payout_id' => $payout?->id,
            'original_outstanding_gel' => Money::decimal($original), 'adjustment_gel' => Money::decimal($difference), 'reason' => trim($approval['reason']),
            'approved_by' => $actor->id, 'approved_at' => now()]);
    }

    public function closeOutstanding(int $id, array $approval, User $actor): SalaryRoundingClosure
    {
        abort_unless($actor->is_active && $actor->isOwner(), 403);

        return IsraeliFinanceBalanceLock::transaction(function () use ($id, $approval, $actor) {
            $doctorId = SalarySettlement::whereKey($id)->value('doctor_id');
            Doctor::whereKey($doctorId)->lockForUpdate()->firstOrFail();
            $settlement = SalarySettlement::lockForUpdate()->findOrFail($id);
            $remaining = app(IsraeliSalaryPayoutService::class)->remaining($settlement);

            return $this->approve($settlement, $approval, $actor, $remaining, $remaining);
        });
    }
}
