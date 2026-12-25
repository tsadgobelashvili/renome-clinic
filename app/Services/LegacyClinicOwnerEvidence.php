<?php
namespace App\Services;

use App\Models\{SalarySettlement, Visit};
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/** Read-only proof of the recorded obligation, never proof of a bank transfer. */
class LegacyClinicOwnerEvidence
{
    public function inspect(Visit $visit, Collection $history): array
    {
        $result = ['counterpart_minor'=>0, 'reviews'=>[], 'rounding_difference_minor'=>0, 'sources'=>[]];
        $legacy = $history->filter(fn ($item)=>!$item->incremental_procedure_id);
        foreach ($legacy->groupBy('salary_settlement_id') as $items) {
            $source = $items->first()->settlement;
            $all = $source->items->where('visit_id',$visit->id);
            $shares = $source->outgoingOwnerShares->where('visit_id',$visit->id);
            $key = $visit->doctor->owner_split_key;
            if (!$visit->usesOwnerSplit() || !in_array($key,['levan','nodar'],true)
                || $source->doctor_id != $visit->doctor_id || !$this->balanced($source)
                || $source->status !== 'confirmed' || $source->currency !== $visit->currency
                || $source->patient_group_slug !== 'clinic' || $shares->count() !== 1
                || $all->count() !== $items->count()) {
                $result['reviews'][] = 'legacy_owner_evidence_conflict';
                continue;
            }
            $valid = true;
            foreach ($all as $old) {
                foreach (['base_snapshot','paid_amount_snapshot','expense_snapshot','total_value_snapshot','doctor_share_snapshot','salary_percentage_snapshot','quantity_snapshot'] as $field) {
                    if ($old->$field === null) $valid = false;
                }
                if (!$old->visit_treatment_case_id || !$visit->treatmentCaseItems->contains('id',$old->visit_treatment_case_id)
                    || $old->incremental_procedure_id
                    || (float)$old->salary_percentage_snapshot !== 50.0 || $old->is_full_discount_snapshot
                    || CompensationAllocation::minor($old->doctor_share) !== CompensationAllocation::minor($old->doctor_share_snapshot)) $valid = false;
                if ((int)$old->quantity_snapshot < 1 || CompensationAllocation::minor($old->base_snapshot) < 0
                    || CompensationAllocation::minor($old->paid_amount_snapshot) < 0
                    || CompensationAllocation::minor($old->expense_snapshot) < 0
                    || CompensationAllocation::minor($old->total_value_snapshot) <= 0) $valid = false;
            }
            if (!$valid) {
                $result['reviews'][] = 'legacy_owner_evidence_conflict';
                continue;
            }
            $sum = fn ($field)=>$all->sum(fn ($old)=>CompensationAllocation::minor($old->$field));
            $base = $sum('base_snapshot');
            $doctor = $sum('doctor_share');
            $exact = [];
            $work = $sum('total_value_snapshot');
            if ($base < 0 || $work <= 0) {
                $result['reviews'][] = 'legacy_owner_evidence_conflict';
                continue;
            }
            foreach ($all as $old) $exact[$old->id] = $work > 0
                ? BigRational::of($base)->multipliedBy(CompensationAllocation::minor($old->total_value_snapshot))->dividedBy($work)->dividedBy(2)
                : BigRational::of(0);
            $canonical = CompensationAllocation::allocate($exact,CompensationAllocation::ownerTarget($base,$key));
            $independent = $all->every(fn ($old)=>CompensationAllocation::minor($old->doctor_share) ===
                BigRational::of(CompensationAllocation::minor($old->base_snapshot))->dividedBy(2)->toScale(0,RoundingMode::HalfUp)->toInt());
            $canonicalItems = $all->every(fn ($old)=>CompensationAllocation::minor($old->doctor_share) === $canonical[$old->id]);
            if ($base !== max(0,$sum('paid_amount_snapshot')-$sum('expense_snapshot')) || (!$independent && !$canonicalItems)) $valid = false;
            $share = $shares->first();
            $otherKey = $key === 'nodar' ? 'levan' : 'nodar';
            $counterpart = CompensationAllocation::minor($share->amount);
            if ($share->source_doctor_id != $visit->doctor_id || $share->recipient_doctor_id == $visit->doctor_id
                || $share->recipientDoctor?->owner_split_key !== $otherKey || $share->currency !== $visit->currency
                || $share->patient_group_slug !== 'clinic'
                || !in_array($counterpart,[$doctor,CompensationAllocation::ownerTarget($base,$otherKey)],true)) $valid = false;
            if ($share->status === 'settled') {
                $recipient = $share->recipientSettlement;
                if (!$recipient || $recipient->status !== 'confirmed' || $recipient->doctor_id != $share->recipient_doctor_id
                    || $recipient->currency !== $share->currency || $recipient->patient_group_slug !== 'clinic'
                    || !$this->balanced($recipient)) $valid = false;
            } elseif ($share->status !== 'pending' || $share->recipient_salary_settlement_id !== null) $valid = false;
            if (!$valid) {
                $result['reviews'][] = 'legacy_owner_evidence_conflict';
                continue;
            }
            $result['counterpart_minor'] += $counterpart;
            $result['rounding_difference_minor'] += $doctor + $counterpart - $base;
            $result['sources'][] = ['settlement_id'=>$source->id, 'owner_share_id'=>$share->id,
                'counterpart_status'=>$share->status, 'doctor_minor'=>$doctor, 'counterpart_minor'=>$counterpart, 'base_minor'=>$base];
        }
        return $result;
    }

    private function balanced(SalarySettlement $settlement): bool
    {
        if ($settlement->normal_salary_total === null || $settlement->owner_split_received_total === null) return false;
        if (!$settlement->incomingOwnerShares->every(fn ($share)=>$share->status === 'settled'
            && $share->recipient_doctor_id == $settlement->doctor_id && $share->currency === $settlement->currency
            && $share->patient_group_slug === $settlement->patient_group_slug
            && CompensationAllocation::minor($share->amount) >= 0)) return false;
        $normal = CompensationAllocation::minor($settlement->normal_salary_total);
        $incoming = $settlement->incomingOwnerShares->where('status','settled')
            ->sum(fn ($share)=>CompensationAllocation::minor($share->amount));
        return $normal === $settlement->items->sum(fn ($item)=>CompensationAllocation::minor($item->doctor_share))
            && $incoming === CompensationAllocation::minor($settlement->owner_split_received_total)
            && $normal + $incoming === CompensationAllocation::minor($settlement->salary_total);
    }
}
