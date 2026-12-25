<?php
$argv[1] = 'helpers';
require __DIR__.'/incremental-compensation-postgres.php';

use App\Models\{Doctor, Visit, SalarySettlement, OwnerSalaryShare, ClinicCompensationAllocation, SalarySettlementItem};
use App\Services\{CompensationAllocation, DoctorCompensationCalculator, DoctorSalaryHistory};
use Illuminate\Support\Facades\DB;

function ownerFixture(bool $legacy=true, bool $currentExpense=true, bool $pending=false): array {
    $doctor=fixtureDoctor(['owner_split_key'=>'nodar']); $other=fixtureDoctor(['owner_split_key'=>'levan']);
    [$visit,$implant]=fixtureVisit($doctor);
    $visit->update(['owner_split_override'=>'on']);
    $implant->update(['quantity'=>7,'unit_price'=>2000]);
    $second=$visit->treatmentCaseItems()->create(['custom_service_name'=>'Implant work two','quantity'=>13,'unit_price'=>50,'currency'=>'GEL']);
    if ($currentExpense) $implant->directExpenses()->create(['name'=>'Implant expenses','amount'=>4200,'quantity'=>1,'currency'=>'GEL']);
    receipt($visit,5000,'2026-11-27');
    if (!$legacy) return [$doctor,$other,$visit,$implant,$second,null,null];
    $header=['period_start'=>'2026-11-01','period_end'=>'2026-11-30','settled_at'=>now(),'currency'=>'GEL',
        'percentage'=>50,'patient_group_slug'=>'clinic','status'=>'confirmed','owner_split_received_total'=>0,
        'performed_total'=>0,'direct_expense_total'=>0,'base_total'=>0];
    $source=SalarySettlement::create([...$header,'doctor_id'=>$doctor->id,'base_total'=>56094,
        'normal_salary_total'=>28047.04,'salary_total'=>28047.04]);
    foreach ([[$implant,14000,4778.16,4200,764.51,382.26],[$second,650,221.84,0,35.49,17.75]] as [$item,$value,$paid,$expense,$base,$salary]) {
        $source->items()->create(['visit_id'=>$visit->id,'visit_treatment_case_id'=>$item->id,
            'quantity_snapshot'=>$item->quantity,'revenue'=>$value,'total_value_snapshot'=>$value,'paid_amount_snapshot'=>$paid,
            'expense_snapshot'=>$expense,'direct_expense'=>$expense,'base_snapshot'=>$base,'salary_base'=>$base,
            'salary_percentage_snapshot'=>50,'doctor_share'=>$salary,'doctor_share_snapshot'=>$salary,
            'outstanding_amount_snapshot'=>$value-$paid,'is_full_discount_snapshot'=>false]);
    }
    // Other historical work makes the source/recipient headers match the supplied
    // evidence without assuming all salary belongs to the target visit.
    $source->items()->create(['doctor_share'=>27647.03,'base_snapshot'=>55294,'revenue'=>0,'direct_expense'=>0,'salary_base'=>55294]);
    $recipient=SalarySettlement::create([...$header,'doctor_id'=>$other->id,'normal_salary_total'=>5402.51,
        'owner_split_received_total'=>$pending ? 22377.03 : 22777.04,'salary_total'=>$pending ? 27779.54 : 28179.55]);
    $recipient->items()->create(['doctor_share'=>5402.51,'revenue'=>0,'direct_expense'=>0,'salary_base'=>0]);
    $otherSource=SalarySettlement::create([...$header,'doctor_id'=>$doctor->id,'normal_salary_total'=>22377.03,'salary_total'=>22377.03]);
    $otherSource->items()->create(['doctor_share'=>22377.03,'revenue'=>0,'direct_expense'=>0,'salary_base'=>0]);
    $otherVisit=Visit::forceCreate(['id'=>1243,'patient_id'=>$visit->patient_id,'doctor_id'=>$doctor->id,
        'visit_date'=>'2026-11-01','visit_type'=>'treatment','total_price'=>0,'currency'=>'GEL']);
    OwnerSalaryShare::create(['source_salary_settlement_id'=>$otherSource->id,'recipient_salary_settlement_id'=>$recipient->id,
        'source_doctor_id'=>$doctor->id,'recipient_doctor_id'=>$other->id,'currency'=>'GEL','patient_group_slug'=>'clinic',
        'amount'=>22377.03,'status'=>'settled','visit_id'=>$otherVisit->id]);
    $share=OwnerSalaryShare::create(['source_salary_settlement_id'=>$source->id,
        'recipient_salary_settlement_id'=>$pending ? null : $recipient->id,'visit_id'=>$visit->id,
        'source_doctor_id'=>$doctor->id,'recipient_doctor_id'=>$other->id,'amount'=>400.01,'status'=>$pending ? 'pending' : 'settled',
        'currency'=>'GEL','patient_group_slug'=>'clinic']);
    return [$doctor,$other,$visit,$implant,$second,$source,$share];
}
function ownerRow(Doctor $doctor): array {return reportFor($doctor)['details'][0];}
if (defined('CLINIC_EXPENSE_HELPERS_ONLY')) return;
$results=[];
$test=function($name,$body)use(&$results){DB::beginTransaction();try{syntheticOwner();$body();$results[]=$name;echo "PASS ".$name."\n";}finally{DB::rollBack();}};

$test('verified legacy evidence preserves 400.01 per party and pays exactly 3359.99 residual',function(){
    [$doctor,$other,$visit,$implant,$second,$source,$share]=ownerFixture();
    $snap=$source->fresh()->getRawOriginal(); $oldItems=$source->items()->orderBy('id')->get()->toJson(); $oldShare=$share->fresh()->getRawOriginal();
    receipt($visit,6720,'2026-12-21'); $before=movementSnapshot();
    $row=ownerRow($doctor);
    checkComp($row['owner_review_reasons']===[],'reliable legacy evidence rejected: '.json_encode($row['owner_review_reasons']));
    checkComp($row['cumulative_doctor_entitlement']===3760.0 && $row['cumulative_counterpart_entitlement']===3760.0,'cumulative expense deduction');
    checkComp($row['doctor_share']===3359.99 && $row['counterpart_share']===3359.99,'historical overrounding was erased');
    checkComp($row['period_mathematical_doctor_entitlement']===3360.0 && $row['period_mathematical_counterpart_entitlement']===3360.0,'receipt-period mathematics confused with strict accounting residual');
    checkComp($row['legacy_owner_evidence']['rounding_difference_minor']===2,'historical rounding discrepancy hidden');
    $calculator=app(DoctorCompensationCalculator::class);
    checkComp($calculator->payableSummaries(collect([$doctor]))[$doctor->id]['clinic']['GEL']===3359.99,'overview disagreement');
    $settlement=settleFor($doctor)[0];
    checkComp((float)$settlement->salary_total===3359.99,'settlement disagreement');
    checkComp($settlement->items->sum(fn($i)=>CompensationAllocation::minor($i->doctor_share))===335999,'item/total mismatch');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('allocated_minor')==335999,'ledger source mismatch');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('counterpart_minor')==335999,'ledger counterpart mismatch');
    checkComp(dueFor($doctor)===0.0,'duplicate entitlement');
    $history=app(DoctorSalaryHistory::class)->forDoctor($doctor->id)->firstWhere('id',$settlement->id);
    checkComp((float)$history->salary_total===3359.99,'salary history disagreement');
    checkComp($source->fresh()->getRawOriginal()===$snap && $source->items()->orderBy('id')->get()->toJson()===$oldItems && $share->fresh()->getRawOriginal()===$oldShare,'historical evidence changed');
    checkComp(movementSnapshot()===$before,'patient/cash records changed');
});
$test('new first receipt totals exactly 400 per party and second receipt adds 3360',function(){
    [$doctor,$other,$visit]=ownerFixture(false);
    $row=ownerRow($doctor);
    checkComp($row['doctor_share']===400.0 && $row['counterpart_share']===400.0,'independent rounding returned');
    checkComp(array_sum(array_map(fn($i)=>CompensationAllocation::minor($i['doctor_share']),$row['items']))===40000,'procedure sum');
    settleFor($doctor);receipt($visit,6720,'2026-12-21');
    checkComp(ownerRow($doctor)['doctor_share']===3360.0,'expense repeated');
    settleFor($doctor);
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('allocated_minor')==376000,'cumulative drift');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('counterpart_minor')==376000,'counterpart drift');
});
$test('missing historical expense retains a blocked historical preview without rewriting current expenses',function(){
    [$doctor,$other,$visit,$implant]=ownerFixture(true,false);
    receipt($visit,6720,'2026-12-21');$row=ownerRow($doctor);
    checkComp(in_array('historical_expense_basis_conflict',$row['owner_review_reasons'],true),'missing expense silently lost');
    checkComp($row['cumulative_doctor_entitlement']===3760.0 && $row['strict_doctor_residual']===3359.99,'missing historical basis not retained');
    checkComp($row['doctor_share']===0.0 && $implant->directExpenses()->count()===0,'missing expense auto repaired/paid');
    try{settleFor($doctor);throw new RuntimeException('conflicting expense paid');}catch(\Illuminate\Validation\ValidationException $e){}
    // Existing authorized Owner expense entry, not automatic backfill.
    app(\App\Services\DirectExpenseService::class)->save($implant,null,'Verified implant expense',4200);
    checkComp(ownerRow($doctor)['doctor_share']===3359.99,'Owner-corrected expense remained blocked');
});
$test('explicit changed expense is not overwritten and requires review of legacy conflict',function(){
    [$doctor,$other,$visit,$implant]=ownerFixture();receipt($visit,6720,'2026-12-21');
    $implant->directExpenses()->first()->update(['amount'=>4000]);$row=ownerRow($doctor);
    checkComp($row['cumulative_expense_total']===4000.0 && $row['doctor_share']===0.0,'current correction overwritten or silently paid');
    checkComp(in_array('historical_expense_basis_conflict',$row['owner_review_reasons'],true),'legacy conflict not flagged');
});
$test('pending counterpart obligation offsets new compensation independently',function(){
    [$doctor,$other,$visit]=ownerFixture(true,true,true);receipt($visit,6720,'2026-12-21');
    $row=ownerRow($doctor);
    checkComp($row['counterpart_share']===3359.99 && $row['legacy_owner_evidence']['sources'][0]['counterpart_status']==='pending','pending allocation duplicated');
    $recipient=reportFor($other);
    checkComp((float)$recipient['totals']['GEL']['doctor_share']===400.01,'pending old obligation lost');
    settleFor($doctor);
    checkComp((float)reportFor($other)['totals']['GEL']['doctor_share']===3760.0,'old/new counterpart obligation disagreement');
});
$test('conflicting source totals and recipient identity remain blocked',function(){
    [$doctor,$other,$visit,$implant,$second,$source,$share]=ownerFixture();receipt($visit,6720,'2026-12-21');
    DB::table('salary_settlements')->where('id',$source->id)->update(['normal_salary_total'=>28047.03]);
    checkComp(in_array('legacy_owner_evidence_conflict',ownerRow($doctor)['owner_review_reasons'],true),'unbalanced source accepted');
    DB::table('salary_settlements')->where('id',$source->id)->update(['normal_salary_total'=>28047.04]);
    DB::table('owner_salary_shares')->where('id',$share->id)->update(['recipient_doctor_id'=>$doctor->id]);
    checkComp(in_array('legacy_owner_evidence_conflict',ownerRow($doctor)['owner_review_reasons'],true),'wrong counterpart accepted');
});
$test('incomplete legacy snapshot is not guessed',function(){
    [$doctor,$other,$visit,$implant,$second,$source]=ownerFixture();receipt($visit,6720,'2026-12-21');
    DB::table('salary_settlement_items')->where('salary_settlement_id',$source->id)->where('visit_id',$visit->id)->update(['expense_snapshot'=>null]);
    checkComp(in_array('incomplete_legacy_snapshot',ownerRow($doctor)['owner_review_reasons'],true),'missing snapshot guessed');
});
$test('uncovered expenses span receipts and rates do not depend on receipt month',function(){
    [$doctor,$other,$visit]=ownerFixture(false);
    // Existing first receipt is 5000. Use a separate synthetic unpaid visit.
    $visit->payments()->each(fn($p)=>DB::table('payments')->where('id',$p->id)->update(['deleted_at'=>now()]));
    receipt($visit,2000,'2026-10-31');
    checkComp(dueFor($doctor)===0.0,'expenses not covered first');
    receipt($visit,2500,'2026-11-27');checkComp(dueFor($doctor)===150.0,'remaining expenses deducted incorrectly');settleFor($doctor);
    receipt($visit,7220,'2026-12-21');checkComp(dueFor($doctor)===3610.0,'subsequent receipt policy changed');
    checkComp(dueFor($doctor,'2026-11-30','2026-11-01')===0.0,'future receipt included');
});
$test('tiny repeated settlements reconcile aggregate totals despite moving procedure remainders',function(){
    $doctor=fixtureDoctor(['owner_split_key'=>'nodar']); fixtureDoctor(['owner_split_key'=>'levan']);
    [$visit,$first]=fixtureVisit($doctor);
    $visit->update(['total_price'=>51,'discount_type'=>'amount','discount_value'=>0,'owner_split_override'=>'on']);
    $first->update(['unit_price'=>15]);
    foreach([15,9,5,5,2] as $index=>$value)$visit->treatmentCaseItems()->create(['custom_service_name'=>'Fractional work '.$index,'quantity'=>1,'unit_price'=>$value,'currency'=>'GEL']);
    receipt($visit,0.50,'2026-11-27');settleFor($doctor);
    for($i=1;$i<=20;$i++){
        receipt($visit,0.02,'2026-12-21');
        $a=ownerRow($doctor);$b=ownerRow($doctor);
        checkComp($a['owner_review_reasons']===[] && $a['doctor_share']===0.01 && $a['counterpart_share']===0.01,'remainder reallocation became debt or duplicate earnings');
        checkComp($a['items']===$b['items'],'repeated calculation changed allocations');
        settleFor($doctor);
    }
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('allocated_minor')==45,'source drift');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('counterpart_minor')==45,'counterpart drift');
    checkComp(dueFor($doctor)===0.0,'rounding-only residual');
});
$test('recipient currency and status conflicts never unblock legacy payouts',function(){
    [$doctor,$other,$visit,$implant,$second,$source,$share]=ownerFixture();receipt($visit,6720,'2026-12-21');
    DB::table('salary_settlements')->where('id',$share->recipient_salary_settlement_id)->update(['currency'=>'USD']);
    checkComp(in_array('legacy_owner_evidence_conflict',ownerRow($doctor)['owner_review_reasons'],true),'wrong recipient currency');
    DB::table('salary_settlements')->where('id',$share->recipient_salary_settlement_id)->update(['currency'=>'GEL','status'=>'cancelled']);
    checkComp(in_array('legacy_owner_evidence_conflict',ownerRow($doctor)['owner_review_reasons'],true),'unconfirmed recipient');
});
$test('covered expenses cannot disappear after a new incremental settlement',function(){
    [$doctor,$other,$visit,$implant]=ownerFixture(false);settleFor($doctor);
    $implant->directExpenses()->delete();receipt($visit,6720,'2026-12-21');
    $row=ownerRow($doctor);
    checkComp(in_array('historical_expense_basis_conflict',$row['owner_review_reasons'],true),'covered expense disappeared after incremental settlement');
    checkComp($row['cumulative_doctor_entitlement']===3760.0 && $row['doctor_share']===0.0,'missing covered expense inflated entitlement');
});
$test('deterministic exact fractional allocation preserves legitimate cents',function(){
    for($total=1;$total<1000;$total++){
        $parts=CompensationAllocation::proportional($total,[12=>7,11=>13,10=>3]);
        checkComp(array_sum($parts)===$total && $parts===CompensationAllocation::proportional($total,[12=>7,11=>13,10=>3]),'allocation drift/instability');
        checkComp(CompensationAllocation::ownerTarget($total,'levan')+CompensationAllocation::ownerTarget($total,'nodar')===$total,'split drift');
    }
});
echo json_encode(['passed'=>count($results),'scenarios'=>$results],JSON_PRETTY_PRINT)."\n";
