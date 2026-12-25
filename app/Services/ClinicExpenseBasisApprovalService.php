<?php
namespace App\Services;
use App\Models\{ClinicExpenseBasisApproval, Doctor, DirectExpense, SalarySettlementItem, User, Visit, VisitTreatmentCase};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

class ClinicExpenseBasisApprovalService {
    public static function available(): bool {
        if (app()->bound('clinic-expense-approval.ready')) return true;
        if (!Schema::hasTable('clinic_expense_basis_approvals')) return false;
        app()->instance('clinic-expense-approval.ready',true);
        return true;
    }
    public static function evidence(Visit $visit, SalarySettlementItem $source): array {
        return ['visit_id'=>$visit->id,'doctor_id'=>$visit->doctor_id,'currency'=>$visit->currency,
            'source'=>$source->getRawOriginal()];
    }
    public static function fingerprint(array $evidence): string {return hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR));}
    public function approve(int $visitId, User $actor, int $expectedMinor, string $reason): array {
        abort_unless($actor->is_active && $actor->isOwner(),403);
        validator(['reason'=>$reason,'amount'=>$expectedMinor],['reason'=>'required|string|min:10|max:2000','amount'=>'integer|min:1'])->validate();
        if (!self::available()) throw new \LogicException('Expense approval migration is required.');
        return DB::transaction(function()use($visitId,$actor,$expectedMinor,$reason){
            $owner=User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($owner->is_active && $owner->isOwner(),403);
            Doctor::orderBy('id')->lockForUpdate()->get();
            $visit=Visit::withCancelled()->lockForUpdate()->findOrFail($visitId);
            $items=VisitTreatmentCase::where('visit_id',$visitId)->orderBy('id')->lockForUpdate()->get();
            $expenses=DirectExpense::whereIn('visit_treatment_case_id',$items->modelKeys())->lockForUpdate()->get();
            $previous=config('clinic_compensation.incremental_receipts');
            try {
                config(['clinic_compensation.incremental_receipts'=>true]);
                $report=app(DoctorCompensationCalculator::class)->calculate($visit->doctor_id,'1900-01-01',today()->toDateString(),
                    patientGroup:'clinic',selectedVisitIds:[$visitId]);
            } finally {config(['clinic_compensation.incremental_receipts'=>$previous]);}
            $row=collect($report['details'])->firstWhere('visit_id',$visitId);
            if (!$row || array_diff($row['owner_review_reasons'],['historical_expense_basis_conflict'])) {
                throw ValidationException::withMessages(['evidence'=>'Resolve other clinical compensation review flags first.']);
            }
            $sources=SalarySettlementItem::whereIn('visit_treatment_case_id',$items->modelKeys())
                ->whereHas('settlement',fn($q)=>$q->where('status','confirmed')->where('patient_group_slug','clinic'))
                ->where('expense_snapshot','>',0)->orderBy('id')->lockForUpdate()->get();
            $sum=$sources->sum(fn($s)=>CompensationAllocation::minor($s->expense_snapshot));
            if ($sum!==$expectedMinor || $sources->isEmpty()) throw ValidationException::withMessages(['evidence'=>'Historical expense amount changed or is unavailable.']);
            $ids=[];
            foreach($sources as $source){
                if ($expenses->contains('visit_treatment_case_id',$source->visit_treatment_case_id)) {
                    throw ValidationException::withMessages(['evidence'=>'Current expense rows exist. This approval only accepts missing rows.']);
                }
                $evidence=self::evidence($visit,$source);$hash=self::fingerprint($evidence);
                $approval=ClinicExpenseBasisApproval::where('evidence_hash',$hash)->whereNull('invalidated_at')->first()
                    ?? ClinicExpenseBasisApproval::create(['procedure_id'=>$source->visit_treatment_case_id,'source_item_id'=>$source->id,
                        'approved_by'=>$owner->id,'amount_minor'=>CompensationAllocation::minor($source->expense_snapshot),
                        'evidence_hash'=>$hash,'evidence'=>$evidence,'reason'=>$reason]);
                $ids[]=$approval->id;
            }
            return $ids;
        });
    }
    public static function invalidate(DirectExpense $expense, string $operation): void {
        if (!self::available()) return;
        ClinicExpenseBasisApproval::whereIn('procedure_id',array_filter([$expense->visit_treatment_case_id,$expense->getRawOriginal('visit_treatment_case_id')]))
            ->whereNull('invalidated_at')->update(['invalidated_at'=>now(),'invalidation'=>json_encode([
                'actor_id'=>auth()->id(),'expense_id'=>$expense->id,'original'=>$expense->getRawOriginal(),
                'current'=>$expense->getAttributes(),'operation'=>$operation],JSON_THROW_ON_ERROR)]);
    }
}
