<?php
namespace App\Services;

use App\Models\{ClinicCompensationAllocation, PatientGroup, SalarySettlementItem, Visit};
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;

/** Read-only residual calculation. Ledger writes happen only in validated settlement transactions. */
class ClinicReceiptCompensation
{
    private Collection $history;
    public static function installed(): bool
    {
        if (app()->bound('clinic-compensation.ledger-ready')) return true;
        if (\Illuminate\Support\Facades\Schema::hasColumn('salary_settlement_items','incremental_procedure_id')) {
            app()->instance('clinic-compensation.ledger-ready',true);
            return true;
        }
        return false;
    }
    public static function enabled(): bool
    {
        $enabled = (bool) config('clinic_compensation.incremental_receipts', false);
        if ($enabled && !self::installed()) {
            throw new \LogicException('The incremental compensation migration is required before activation.');
        }
        return $enabled;
    }
    public static function visitScope(Builder $query): void
    {
        $query->where(function ($candidate) {
            $candidate->where(fn ($current)=>$current
                ->whereHas('patient.patientGroup',fn ($q)=>$q->where('slug',PatientGroup::CLINIC_SLUG))->where('visit_type','treatment')
                ->where(fn ($q)=>$q->where('discount_type','!=','percent')->orWhere('discount_value','!=',100)))
                ->orWhere(fn ($historical)=>self::historicalScope($historical));
        });
    }
    public static function historicalScope(Builder $query): void
    {
        $confirmed=fn ($s)=>$s->where('status','confirmed')->where('patient_group_slug',PatientGroup::CLINIC_SLUG);
        $query->whereHas('treatmentCaseItems.incrementalSalaryItems',fn ($item)=>$item->whereHas('settlement',$confirmed))
            ->orWhereHas('treatmentCaseItems.salarySettlementItem',fn ($item)=>$item
                ->where(fn ($i)=>$i->whereNull('is_full_discount_snapshot')->orWhere('is_full_discount_snapshot',false))
                ->whereHas('settlement',$confirmed));
    }
    public static function applies(Visit $visit): bool
    {
        return self::enabled() && ($visit->getAttribute('has_receipt_history') || ($visit->patient?->patientGroup?->slug === PatientGroup::CLINIC_SLUG
            && $visit->visit_type === 'treatment' && !($visit->discount_type === 'percent' && (float)$visit->discount_value === 100.0)));
    }
    public function prepare(Collection $visits): void
    {
        $ids = $visits->flatMap(fn ($visit)=>$visit->treatmentCaseItems->pluck('id'))->all();
        $this->history = SalarySettlementItem::query()->where(function ($query) use ($ids) {
            $query->whereIn('visit_treatment_case_id',$ids)->orWhereIn('incremental_procedure_id',$ids);
        })->whereHas('settlement',fn ($q)=>$q->where('status','confirmed'))
            ->with(['settlement.outgoingOwnerShares','receiptAllocation'])->orderBy('id')->get()
            ->groupBy(fn ($item)=>$item->source_procedure_id);
        foreach ($visits as $visit) {
            $visit->setAttribute('has_receipt_history',$visit->treatmentCaseItems->contains(fn ($item)=>
                $this->history->get($item->id,collect())->contains(fn ($old)=>$old->settlement->patient_group_slug === PatientGroup::CLINIC_SLUG
                    && ($old->incremental_procedure_id || $old->is_full_discount_snapshot !== true))));
        }
    }
    private function policy(Visit $visit, array $item): array
    {
        return ['version'=>1,'doctor_id'=>(int)$visit->doctor_id,'currency'=>$visit->currency,
            'category'=>$item['category'],'percentage'=>$visit->usesOwnerSplit() ? '50' : (string)$item['applied_percentage'],
            'patient_group'=>$visit->patient?->patientGroup?->slug,
            'owner_key'=>$visit->usesOwnerSplit() ? $visit->doctor->owner_split_key : null];
    }
    private function asOf(Visit $visit, string $until): Visit
    {
        $copy = clone $visit;
        // Payment model eligibility (soft deletes) was applied by eager loading.
        $copy->setRelation('payments',$visit->payments->filter(fn ($p)=>$p->currency === $visit->currency
            && $p->payment_date->toDateString() <= $until));
        return $copy;
    }
    public function residual(Visit $visit, string $until, callable $calculate, string $from='1900-01-01'): array
    {
        $until = min($until,today()->toDateString());
        $row = $calculate($this->asOf($visit,$until));
        $health = $calculate($this->asOf($visit,today()->toDateString()));
        $healthItems = collect($health['items'])->keyBy('id');
        $priorPeriodItems = collect($calculate($this->asOf($visit,Carbon::parse($from)->subDay()->toDateString()))['items'])->keyBy('id');
        $reviews = $visit->visit_type !== 'treatment' || $visit->patient?->patientGroup?->slug !== PatientGroup::CLINIC_SLUG
            || ($visit->discount_type === 'percent' && (float)$visit->discount_value === 100.0) ? ['changed_compensation_policy'] : [];
        foreach ($visit->treatmentCaseItems as $procedure) {
            if (!$procedure->isSalaryEligible() && $this->history->get($procedure->id,collect())->isNotEmpty()) $reviews[] = 'procedure_eligibility_changed';
        }
        $counterpartPreviously = 0;
        $dueItems = [];
        foreach ($row['items'] as $item) {
            $history = $this->history->get($item['id'],collect());
            $allocated = 0;
            $policy = $this->policy($visit,$item);
            $previousBasis = ['paid'=>0,'expense'=>0,'base'=>0,'revenue'=>0];
            foreach ($history as $old) {
                $allocated += Money::minorUnits($old->doctor_share);
                if ((int)$old->settlement->doctor_id !== (int)$visit->doctor_id || $old->settlement->currency !== $visit->currency
                    || $old->settlement->patient_group_slug !== PatientGroup::CLINIC_SLUG) {
                    $reviews[] = 'identity_or_currency';
                }
                if ($old->incremental_procedure_id) {
                    $allocation = $old->receiptAllocation;
                    if (!$allocation || $allocation->policy_snapshot !== $policy
                        || $allocation->allocated_minor !== Money::minorUnits($old->doctor_share)) {
                        $reviews[] = 'policy_or_ledger';
                    }
                    if ($allocation) {
                        $counterpartPreviously += $allocation->counterpart_minor;
                        $previousBasis = $allocation->basis_snapshot;
                    }
                } else {
                    // Never infer historical rates, full-discount approvals or owner identities.
                    foreach (['salary_percentage_snapshot','paid_amount_snapshot','expense_snapshot','base_snapshot','doctor_share_snapshot','total_value_snapshot','outstanding_amount_snapshot'] as $field) {
                        if ($old->$field === null) $reviews[] = 'incomplete_legacy_snapshot';
                    }
                    if ($old->salary_percentage_snapshot !== null && (float)$old->salary_percentage_snapshot !== (float)$item['applied_percentage']) $reviews[] = 'procedure_rate_conflict';
                    if ($old->is_full_discount_snapshot || $policy['owner_key'] !== null
                        || $old->settlement->outgoingOwnerShares->where('visit_id',$visit->id)->isNotEmpty()) $reviews[] = 'legacy_policy_review';
                    if (Money::minorUnits($old->doctor_share_snapshot ?? 0) !== Money::minorUnits($old->doctor_share)) $reviews[] = 'legacy_amount_conflict';
                    // The original exact allocation can differ from a rounded item base by one tetri.
                    $expectedLegacy = (int) round(Money::minorUnits($old->base_snapshot ?? 0) * (float)($old->salary_percentage_snapshot ?? 0) / 100);
                    if (abs($expectedLegacy - Money::minorUnits($old->doctor_share)) > 1) $reviews[] = 'legacy_amount_conflict';
                    $previousBasis = ['paid'=>Money::minorUnits($old->paid_amount_snapshot ?? 0),
                        'expense'=>Money::minorUnits($old->expense_snapshot ?? 0),'base'=>Money::minorUnits($old->base_snapshot ?? 0),
                        'revenue'=>Money::minorUnits($old->total_value_snapshot ?? 0)];
                }
            }
            if ($allocated > Money::minorUnits($healthItems[$item['id']]['doctor_share'] ?? 0)) $reviews[] = 'entitlement_below_confirmed_allocations';
            $target = Money::minorUnits($item['doctor_share']);
            $due = max(0,$target-$allocated);
            $basis = ['paid'=>Money::minorUnits($item['paid_amount']),'expense'=>Money::minorUnits($item['direct_expense']),'base'=>Money::minorUnits($item['salary_base']),
                'revenue'=>Money::minorUnits($item['revenue'])];
            $item['incremental_performed_total'] = ($basis['revenue']-($previousBasis['revenue'] ?? 0))/100.0;
            $item['doctor_share'] = $due/100.0;
            $item['previous_compensation'] = $allocated/100.0;
            $item['cumulative_entitlement'] = $target/100.0;
            $item['carry_forward_compensation'] = min($due,max(0,Money::minorUnits($priorPeriodItems[$item['id']]['doctor_share'] ?? 0)-$allocated))/100.0;
            $item['paid_amount'] = ($basis['paid']-$previousBasis['paid'])/100.0;
            $item['outstanding_amount'] = round(max(0,($row['work_total']>0 ? $row['final_payable']*$item['revenue']/$row['work_total'] : 0)-$basis['paid']/100.0),2);
            $item['direct_expense'] = ($basis['expense']-$previousBasis['expense'])/100.0;
            $item['salary_base'] = ($basis['base']-$previousBasis['base'])/100.0;
            $item['receipt_allocation'] = ['policy_snapshot'=>$policy,'basis_snapshot'=>$basis,
                'cumulative_entitlement_minor'=>$target,'allocated_minor'=>$due,'counterpart_minor'=>0,
                'receipt_cutoff'=>$until,'prior_allocated_minor'=>$allocated];
            $item['compensation_allocated'] = $due > 0;
            $dueItems[] = $item;
        }
        $counterpart = max(0,Money::minorUnits($row['counterpart_share'])-$counterpartPreviously);
        if ($counterpartPreviously > Money::minorUnits($health['counterpart_share'])) $reviews[] = 'counterpart_entitlement_below_allocations';
        if ($counterpart && $dueItems) {
            $dueItems[0]['receipt_allocation']['counterpart_minor'] = $counterpart;
            $dueItems[0]['compensation_allocated'] = true;
        }
        $row['receipt_based'] = true;
        $row['receipt_dates'] = $visit->payments->filter(fn ($p)=>$p->currency===$visit->currency && $p->payment_date->toDateString()<=$until)
            ->pluck('payment_date')->map(fn ($d)=>$d->toDateString())->unique()->sort()->values()->all();
        $row['owner_review_reasons'] = array_values(array_unique($reviews));
        if ($reviews) {
            // A corrected source must remain discoverable under its historical Clinic policy.
            $row['patient_group_slug'] = PatientGroup::CLINIC_SLUG;
            $row['patient_group_name'] = 'Clinic';
        }
        $row['cumulative_paid_total'] = $row['paid_total'];
        $row['items'] = $dueItems;
        $row['doctor_share'] = $reviews ? 0.0 : round(array_sum(array_column($dueItems,'doctor_share')),2);
        $row['carry_forward_compensation'] = $reviews ? 0.0 : round(array_sum(array_column($dueItems,'carry_forward_compensation')),2);
        $row['period_compensation'] = round($row['doctor_share']-$row['carry_forward_compensation'],2);
        $row['counterpart_share'] = $reviews ? 0.0 : $counterpart/100.0;
        if ($reviews) foreach ($row['items'] as &$blocked) { $blocked['doctor_share']=0.0; $blocked['compensation_allocated']=false; } unset($blocked);
        $row['paid_total'] = array_sum(array_column($dueItems,'paid_amount'));
        $row['incremental_performed_total'] = array_sum(array_column($dueItems,'incremental_performed_total'));
        $row['expense_total'] = array_sum(array_column($dueItems,'direct_expense'));
        $row['base_total'] = array_sum(array_column($dueItems,'salary_base'));
        return $row;
    }
    public function record(SalarySettlementItem $item, array $snapshot): void
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel()<1) throw new \LogicException('Allocation requires the settlement transaction.');
        $snapshot['claim_key'] = hash('sha256',json_encode([$item->source_procedure_id,$snapshot['policy_snapshot'],
            $snapshot['prior_allocated_minor'],$snapshot['cumulative_entitlement_minor'],$snapshot['counterpart_minor']],JSON_THROW_ON_ERROR));
        unset($snapshot['prior_allocated_minor']);
        ClinicCompensationAllocation::create([...$snapshot,'salary_settlement_item_id'=>$item->id,
            'procedure_id'=>$item->source_procedure_id,'doctor_id'=>$item->settlement->doctor_id,'currency'=>$item->settlement->currency]);
    }
}
