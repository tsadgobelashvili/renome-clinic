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
            ->with(['settlement.items','settlement.incomingOwnerShares',
                'settlement.outgoingOwnerShares.recipientDoctor',
                'settlement.outgoingOwnerShares.recipientSettlement.items',
                'settlement.outgoingOwnerShares.recipientSettlement.incomingOwnerShares',
                'receiptAllocation'])->orderBy('id')->get()
            ->groupBy(fn ($item)=>$item->source_procedure_id);
        $approvals = ClinicExpenseBasisApprovalService::available()
            ? \App\Models\ClinicExpenseBasisApproval::whereIn('procedure_id',$ids)->whereNull('invalidated_at')->get()->groupBy('procedure_id')
            : collect();
        foreach ($visits as $visit) {
            $expenseEvidence = [];
            $acceptedEvidence = [];
            foreach ($visit->treatmentCaseItems as $procedure) {
                $history = $this->history->get($procedure->id,collect());
                $legacy = $history->first(fn ($old)=>!$old->incremental_procedure_id && $old->expense_snapshot !== null);
                $latestLedger = $history->last(fn ($old)=>$old->incremental_procedure_id && $old->receiptAllocation);
                if (!$legacy && !$latestLedger) continue;
                $current = $procedure->directExpenses->where('currency',$visit->currency)
                    ->sum(fn ($expense)=>CompensationAllocation::minor($expense->amount));
                $recorded = $latestLedger ? $latestLedger->receiptAllocation->basis_snapshot['expense']
                    : CompensationAllocation::minor($legacy->expense_snapshot);
                if ($current !== $recorded && (!$latestLedger || $current === 0)) {
                    $accepted = $legacy && $procedure->directExpenses->isEmpty()
                        ? $approvals->get($procedure->id,collect())->first(fn ($a)=>$a->source_item_id===$legacy->id
                            && $a->amount_minor===$recorded
                            && $a->evidence_hash===ClinicExpenseBasisApprovalService::fingerprint(ClinicExpenseBasisApprovalService::evidence($visit,$legacy)))
                        : null;
                    if ($accepted) $acceptedEvidence[]=['procedure_id'=>$procedure->id,'approval_id'=>$accepted->id,'amount_minor'=>$recorded];
                    else $expenseEvidence[] = ['procedure_id'=>$procedure->id,'current_minor'=>$current,'historical_minor'=>$recorded];
                    // Retain the historical basis for a clearly marked, blocked preview.
                    // Never write it back or replace an explicit positive current correction.
                    if ($current === 0) $procedure->setAttribute('clinic_expense_basis_minor',$recorded);
                }
            }
            $visit->setAttribute('clinic_expense_evidence',$expenseEvidence);
            $visit->setAttribute('clinic_accepted_expense_evidence',$acceptedEvidence);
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
        $priorPeriodRow = $calculate($this->asOf($visit,Carbon::parse($from)->subDay()->toDateString()));
        $priorPeriodItems = collect($priorPeriodRow['items'])->keyBy('id');
        $reviews = $visit->visit_type !== 'treatment' || $visit->patient?->patientGroup?->slug !== PatientGroup::CLINIC_SLUG
            || ($visit->discount_type === 'percent' && (float)$visit->discount_value === 100.0) ? ['changed_compensation_policy'] : [];
        if ($visit->getAttribute('clinic_expense_evidence')) $reviews[] = 'historical_expense_basis_conflict';
        $ownerEvidence = app(LegacyClinicOwnerEvidence::class)->inspect($visit,
            $visit->treatmentCaseItems->flatMap(fn ($procedure)=>$this->history->get($procedure->id,collect()))
                ->filter(fn ($old)=>$visit->usesOwnerSplit() || $old->settlement->outgoingOwnerShares->where('visit_id',$visit->id)->isNotEmpty()));
        $reviews = [...$reviews,...$ownerEvidence['reviews']];
        foreach ($visit->treatmentCaseItems as $procedure) {
            if (!$procedure->isSalaryEligible() && $this->history->get($procedure->id,collect())->isNotEmpty()) $reviews[] = 'procedure_eligibility_changed';
        }
        $counterpartPreviously = $ownerEvidence['counterpart_minor'];
        $dueItems = [];
        $previousTotal = 0;
        $healthTotal = collect($health['items'])->sum(fn ($i)=>Money::minorUnits($i['doctor_share']));
        $latest = $visit->treatmentCaseItems->flatMap(fn ($p)=>$this->history->get($p->id,collect()))
            ->filter(fn ($old)=>$old->receiptAllocation)->sortByDesc('id')->first();
        $priorVisitBasis = $latest?->receiptAllocation?->basis_snapshot;
        $stableGrowingBasis = $priorVisitBasis && isset($priorVisitBasis['visit_base'])
            && Money::minorUnits($health['base_total']) >= $priorVisitBasis['visit_base']
            && Money::minorUnits($health['expense_total']) === $priorVisitBasis['visit_expense']
            && Money::minorUnits($health['work_total']) === $priorVisitBasis['visit_revenue'];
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
                    if ($old->is_full_discount_snapshot) $reviews[] = 'legacy_policy_review';
                    if (Money::minorUnits($old->doctor_share_snapshot ?? 0) !== Money::minorUnits($old->doctor_share)) $reviews[] = 'legacy_amount_conflict';
                    // The original exact allocation can differ from a rounded item base by one tetri.
                    $expectedLegacy = \Brick\Math\BigRational::of(Money::minorUnits($old->base_snapshot ?? 0))
                        ->multipliedBy((string)($old->salary_percentage_snapshot ?? 0))->dividedBy(100)
                        ->toScale(0,\Brick\Math\RoundingMode::HalfUp)->toInt();
                    if (abs($expectedLegacy - Money::minorUnits($old->doctor_share)) > 1) $reviews[] = 'legacy_amount_conflict';
                    $previousBasis = ['paid'=>Money::minorUnits($old->paid_amount_snapshot ?? 0),
                        'expense'=>Money::minorUnits($old->expense_snapshot ?? 0),'base'=>Money::minorUnits($old->base_snapshot ?? 0),
                        'revenue'=>Money::minorUnits($old->total_value_snapshot ?? 0)];
                }
            }
            $previousTotal += $allocated;
            $over = $allocated-Money::minorUnits($healthItems[$item['id']]['doctor_share'] ?? 0);
            if ($over > 0 && !($over === 1 && $stableGrowingBasis)) $reviews[] = 'entitlement_below_confirmed_allocations';
            $target = Money::minorUnits($item['doctor_share']);
            $due = max(0,$target-$allocated);
            $basis = ['paid'=>Money::minorUnits($item['paid_amount']),'expense'=>Money::minorUnits($item['direct_expense']),'base'=>Money::minorUnits($item['salary_base']),
                'revenue'=>Money::minorUnits($item['revenue']),
                'visit_base'=>Money::minorUnits($row['base_total']),
                'visit_expense'=>Money::minorUnits($row['expense_total']),
                'visit_revenue'=>Money::minorUnits($row['work_total'])];
            $item['incremental_performed_total'] = ($basis['revenue']-($previousBasis['revenue'] ?? 0))/100.0;
            $item['doctor_share'] = $due/100.0;
            $item['previous_compensation'] = $allocated/100.0;
            $item['cumulative_entitlement'] = $target/100.0;
            $item['carry_forward_compensation'] = min($due,max(0,Money::minorUnits($priorPeriodItems[$item['id']]['doctor_share'] ?? 0)-$allocated))/100.0;
            $item['paid_amount'] = ($basis['paid']-$previousBasis['paid'])/100.0;
            $item['outstanding_amount'] = max(0,CompensationAllocation::scaled(Money::minorUnits($row['final_payable']),
                $basis['revenue'],Money::minorUnits($row['work_total']))-$basis['paid'])/100.0;
            $item['direct_expense'] = ($basis['expense']-$previousBasis['expense'])/100.0;
            $item['salary_base'] = ($basis['base']-$previousBasis['base'])/100.0;
            $item['receipt_allocation'] = ['policy_snapshot'=>$policy,'basis_snapshot'=>$basis,
                'cumulative_entitlement_minor'=>$target,'allocated_minor'=>$due,'counterpart_minor'=>0,
                'receipt_cutoff'=>$until,'prior_allocated_minor'=>$allocated];
            $item['compensation_allocated'] = $due > 0;
            $dueItems[] = $item;
        }
        if ($previousTotal > $healthTotal) $reviews[] = 'entitlement_below_confirmed_allocations';
        $totalDue = collect($dueItems)->sum(fn ($i)=>Money::minorUnits($i['doctor_share']));
        $strictDue = max(0,collect($row['items'])->sum(fn ($i)=>Money::minorUnits($i['doctor_share']))-$previousTotal);
        if ($totalDue > $strictDue) {
            // Keep immutable earlier item allocations; distribute only the genuine
            // aggregate residual. A cent moving between Hamilton remainders is not debt.
            $parts = CompensationAllocation::proportional($strictDue,collect($dueItems)
                ->mapWithKeys(fn ($i)=>[$i['id']=>Money::minorUnits($i['doctor_share'])])->all());
            foreach ($dueItems as &$item) {
                $item['doctor_share'] = $parts[$item['id']]/100.0;
                $item['receipt_allocation']['allocated_minor'] = $parts[$item['id']];
                $item['carry_forward_compensation'] = min($item['carry_forward_compensation'],$item['doctor_share']);
                $item['compensation_allocated'] = $parts[$item['id']] > 0;
            }
            unset($item);
        }
        $counterpart = max(0,Money::minorUnits($row['counterpart_share'])-$counterpartPreviously);
        if ($counterpartPreviously > Money::minorUnits($health['counterpart_share'])) $reviews[] = 'counterpart_entitlement_below_allocations';
        if ($counterpart && $dueItems) {
            $dueItems[0]['receipt_allocation']['counterpart_minor'] = $counterpart;
            $dueItems[0]['compensation_allocated'] = true;
        }
        $row['receipt_based'] = true;
        $row['legacy_owner_evidence'] = $ownerEvidence;
        $row['expense_evidence'] = $visit->getAttribute('clinic_expense_evidence') ?? [];
        $row['accepted_expense_evidence'] = $visit->getAttribute('clinic_accepted_expense_evidence') ?? [];
        $row['cumulative_expense_total'] = $row['expense_total'];
        $row['cumulative_distributable'] = $row['base_total'];
        $sumItems = fn ($field)=>collect($dueItems)->sum(fn ($item)=>Money::minorUnits($item[$field]))/100.0;
        $row['cumulative_doctor_entitlement'] = $sumItems('cumulative_entitlement');
        $row['cumulative_counterpart_entitlement'] = $row['counterpart_share'];
        $row['previous_counterpart_compensation'] = $counterpartPreviously/100.0;
        $row['strict_doctor_residual'] = $sumItems('doctor_share');
        $row['strict_counterpart_residual'] = $counterpart/100.0;
        $rounding = app(HistoricalCompensationRounding::class)->prove($visit,$row,$health,
            $visit->treatmentCaseItems->flatMap(fn($p)=>$this->history->get($p->id,collect())),$reviews);
        $row['historical_rounding_information'] = $rounding;
        if ($rounding) $reviews = [];
        $row['period_mathematical_doctor_entitlement'] = (Money::minorUnits($row['doctor_share'])-Money::minorUnits($priorPeriodRow['doctor_share']))/100.0;
        $row['period_mathematical_counterpart_entitlement'] = (Money::minorUnits($row['counterpart_share'])-Money::minorUnits($priorPeriodRow['counterpart_share']))/100.0;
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
        $row['doctor_share'] = $reviews ? 0.0 : collect($dueItems)->sum(fn ($item)=>Money::minorUnits($item['doctor_share']))/100.0;
        $row['carry_forward_compensation'] = $reviews ? 0.0 : collect($dueItems)->sum(fn ($item)=>Money::minorUnits($item['carry_forward_compensation']))/100.0;
        $row['period_compensation'] = (Money::minorUnits($row['doctor_share'])-Money::minorUnits($row['carry_forward_compensation']))/100.0;
        $row['counterpart_share'] = $reviews ? 0.0 : $counterpart/100.0;
        if ($reviews) foreach ($row['items'] as &$blocked) { $blocked['doctor_share']=0.0; $blocked['compensation_allocated']=false; } unset($blocked);
        $row['paid_total'] = $sumItems('paid_amount');
        $row['incremental_performed_total'] = $sumItems('incremental_performed_total');
        $row['expense_total'] = $sumItems('direct_expense');
        $row['base_total'] = $sumItems('salary_base');
        return $row;
    }
    public function record(SalarySettlementItem $item, array $snapshot): void
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel()<1) throw new \LogicException('Allocation requires the settlement transaction.');
        $snapshot['claim_key'] = hash('sha256',json_encode([$item->source_procedure_id,$snapshot['policy_snapshot'],
            $snapshot['prior_allocated_minor'],$snapshot['cumulative_entitlement_minor'],$snapshot['counterpart_minor'],
            $snapshot['basis_snapshot']],JSON_THROW_ON_ERROR));
        unset($snapshot['prior_allocated_minor']);
        ClinicCompensationAllocation::create([...$snapshot,'salary_settlement_item_id'=>$item->id,
            'procedure_id'=>$item->source_procedure_id,'doctor_id'=>$item->settlement->doctor_id,'currency'=>$item->settlement->currency]);
    }
}
