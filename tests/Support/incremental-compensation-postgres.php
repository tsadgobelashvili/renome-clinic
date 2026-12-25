<?php
require __DIR__.'/IncrementalCompensationPostgresBootstrap.php';
set_exception_handler(function (Throwable $error) { fwrite(STDERR,json_encode(['error'=>get_class($error),'message'=>$error->getMessage(),'file'=>$error->getFile(),'line'=>$error->getLine()])."\n"); exit(1); });

use App\Models\{User,Patient,PatientGroup,Doctor,Visit,Payment,SalarySettlement,SalarySettlementItem,ClinicCompensationAllocation,TreatmentCase};
use App\Services\{DoctorCompensationCalculator,SalarySettlementService,ClinicReceiptCompensation};
use Illuminate\Support\Facades\{DB,Schema,Auth,Artisan};
use Symfony\Component\Process\Process;

$mode = $argv[1] ?? 'run';
if ($mode === 'setup') {
    if (Schema::hasTable('migrations')) throw new RuntimeException('Refusing to reset or migrate an existing fixture DB.');
    Artisan::call('migrate',['--force'=>true]);
    echo Artisan::output();
    exit;
}
function checkComp(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); }
function fixtureDoctor(array $extra=[]): Doctor {
    return Doctor::create(['first_name'=>'Synthetic','last_name'=>'Compensation','is_active'=>true,
        'compensation_percentage'=>40,'clinic_salary_payment_method'=>'bank_transfer',...$extra]);
}
function fixtureVisit(Doctor $doctor,string $currency='GEL',bool $israel=false, int $id=1111): array {
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Receipt','patient_group_id'=>$israel ? PatientGroup::israelPartnerId() : PatientGroup::clinicId()]);
    $visit=Visit::forceCreate(['id'=>$id,'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>'2026-11-27',
        'visit_type'=>'treatment','total_price'=>14650,'discount_type'=>'percent','discount_value'=>20,'currency'=>$currency]);
    $item=$visit->treatmentCaseItems()->create(['custom_service_name'=>'Synthetic work','quantity'=>1,'unit_price'=>14650,'currency'=>$currency]);
    return [$visit,$item,$patient];
}
function receipt(Visit $visit,float $amount,string $date): Payment {
    // Real payment model and financial movement hooks, confined to the disposable database.
    return $visit->payments()->create(['amount'=>$amount,'currency'=>$visit->currency,'payment_date'=>$date,'payment_method'=>'bank_transfer']);
}
function reportFor(Doctor $doctor,string $until='2026-12-24',string $from='2026-12-01'): array {
    return app(DoctorCompensationCalculator::class)->calculate($doctor->id,$from,$until,patientGroup:PatientGroup::CLINIC_SLUG);
}
function dueFor(Doctor $doctor,string $until='2026-12-24',string $from='2026-12-01'): float {
    return (float)(reportFor($doctor,$until,$from)['totals']['GEL']['doctor_share'] ?? reportFor($doctor,$until,$from)['totals']['USD']['doctor_share'] ?? 0);
}
function settleFor(Doctor $doctor,string $until='2026-12-24',string $from='2026-12-01'): array {
    return app(SalarySettlementService::class)->settle($doctor->id,$from,$until,40,auth()->id(),patientGroup:PatientGroup::CLINIC_SLUG);
}
function movementSnapshot(): array {
    return collect(['payments','payment_splits','visit_payment_allocations','finance_transactions','cashbox_transactions','partner_finance_transactions'])
        ->mapWithKeys(fn ($table)=>[$table=>DB::table($table)->orderBy('id')->get()->toJson()])->all();
}
function syntheticOwner(): User {
    $owner=User::forceCreate(['name'=>'Synthetic Owner','email'=>bin2hex(random_bytes(6)).'@comp.test','password'=>bcrypt('SyntheticPassword42'),'role'=>'owner','is_active'=>true]);
    Auth::setUser($owner); return $owner;
}
if ($mode === 'worker') {
    $doctor=Doctor::findOrFail((int)$argv[2]);
    Auth::setUser(User::findOrFail((int)$argv[3]));
    $barrier=$argv[4]; $actor=$argv[5];
    file_put_contents($barrier.'.'.$actor.'.ready','ready');
    $deadline=microtime(true)+15;
    while (!is_file($barrier.'.go')) { if(microtime(true)>$deadline)throw new RuntimeException('Barrier timeout'); usleep(20000); }
    try { settleFor($doctor); echo 'allocated'; }
    catch (\Illuminate\Validation\ValidationException $e) { echo 'rejected'; }
    exit;
}
if ($mode === 'helpers') return;
$results=[];
$test=function(string $name,callable $body) use (&$results,$mode) {
    if ($mode === 'affected' && in_array($name,[
        'forged visit selections remain rejected and do not create allocations',
        'incremental payroll cycle preview and finalized amounts agree and retain Owner authorization',
        'insufficient cash payout fails atomically without changing cash or allocation history',
        'explicit cash payout uses existing held-cash rules and preserves the closed cashier day',
    ],true)) return;
    DB::beginTransaction();
    try { syntheticOwner(); $body(); $results[]=$name; echo "PASS ".$name."\n"; }
    finally { DB::rollBack(); }
};
$test('reported case, receipt cutoffs, backlog, compact agreement and immutable patient movements',function() {
    $doctor=fixtureDoctor(); [$visit,$item,$patient]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27');
    checkComp(dueFor($doctor,'2026-11-30','2026-11-01')===2000.0,'first entitlement');
    $first=settleFor($doctor,'2026-11-30','2026-11-01')[0];
    checkComp((float)$first->performed_total===14650.0,'original work value');
    $evidence=$first->fresh()->getRawOriginal();
    receipt($visit,6720,'2026-12-21');
    $second=Visit::forceCreate(['id'=>1243,'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>'2026-12-07','visit_type'=>'treatment','total_price'=>440,'currency'=>'GEL']);
    $second->treatmentCaseItems()->create(['custom_service_name'=>'Second work','quantity'=>1,'unit_price'=>440,'currency'=>'GEL']);
    receipt($second,440,'2026-12-21');
    checkComp(dueFor($doctor,'2026-12-20')===0.0,'future receipt leaked');
    checkComp(dueFor($doctor,'2026-12-21')===2864.0,'6720 residual plus second visit');
    checkComp(isset(app(DoctorCompensationCalculator::class)->cutoffVisitOptions($doctor->id,'2026-12-01','2026-12-21')[$visit->id]),'historical receipt missing from discovery');
    $calculator=app(DoctorCompensationCalculator::class);
    checkComp($calculator->payableSummaries(collect([$doctor]))[$doctor->id]['clinic']['GEL']===2864.0,'overview disagreement');
    $before=movementSnapshot(); $settled=settleFor($doctor,'2026-12-21')[0];
    checkComp((float)$settled->salary_total===2864.0,'actual settlement disagreement');
    checkComp((float)$settled->performed_total===440.0,'historical work value counted again');
    checkComp((float)$settled->paid_amount===7160.0,'receipt increments duplicated');
    checkComp(dueFor($doctor)===0.0,'duplicate entitlement');
    checkComp(app(DoctorCompensationCalculator::class)->cutoffVisitOptions($doctor->id,'2026-12-01','2026-12-24')===[],'fully allocated work remains in discovery');
    checkComp($first->fresh()->getRawOriginal()===$evidence,'historical snapshot changed');
    checkComp(movementSnapshot()===$before,'bank-transfer fix changed patient/cash movements');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->count()===3,'ledger count');
    config(['clinic_compensation.incremental_receipts'=>false]);
    checkComp(dueFor($doctor)===0.0,'disabling feature re-exposed paid work');
    config(['clinic_compensation.incremental_receipts'=>true]);
});
$test('multiple receipts, past-period carry and USD',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor,'USD');
    receipt($visit,5000,'2026-11-27'); settleFor($doctor,'2026-11-30','2026-11-01');
    receipt($visit,1600,'2026-12-05'); receipt($visit,5120,'2026-12-21');
    checkComp(dueFor($doctor,'2026-12-10')===640.0,'second receipt incremental');
    $carry=reportFor($doctor,'2026-12-21','2026-12-20')['details'][0];
    checkComp($carry['carry_forward_compensation']===640.0 && $carry['period_compensation']===2048.0,'carry and current receipts not distinguished');
    settleFor($doctor,'2026-12-10');
    checkComp(dueFor($doctor,'2026-12-21','2026-12-20')===2048.0,'third receipt');
    checkComp(dueFor($doctor,'2026-11-30','2026-11-01')===0.0,'old period double counted');
    settleFor($doctor); checkComp(dueFor($doctor)===0.0,'USD duplicate');
});
$test('procedure category rates and cumulative expenses are not replaced by a visit rate',function() {
    $doctor=fixtureDoctor(['compensation_category_percentages'=>['therapy'=>20,'orthopedics'=>50]]);
    [$visit,$first]=fixtureVisit($doctor);
    $therapy=TreatmentCase::create(['name'=>'Synthetic therapy','category'=>'therapy','is_active'=>true]);
    $ortho=TreatmentCase::create(['name'=>'Synthetic ortho','category'=>'orthopedics','is_active'=>true]);
    $visit->update(['total_price'=>2000]);
    $first->update(['custom_service_name'=>null,'treatment_case_id'=>$therapy->id,'unit_price'=>1000]);
    $second=$visit->treatmentCaseItems()->create(['treatment_case_id'=>$ortho->id,'quantity'=>1,'unit_price'=>1000,'currency'=>'GEL']);
    $first->directExpenses()->create(['name'=>'Expense one','amount'=>200,'quantity'=>1,'currency'=>'GEL']);
    $second->directExpenses()->create(['name'=>'Expense two','amount'=>100,'quantity'=>1,'currency'=>'GEL']);
    receipt($visit,800,'2026-11-27');
    checkComp(dueFor($doctor)===175.0,'existing weighted expense allocation');
    settleFor($doctor);
    receipt($visit,800,'2026-12-21');
    checkComp(dueFor($doctor)===280.0,'category residual');
    $policies=ClinicCompensationAllocation::where('doctor_id',$doctor->id)->get()->pluck('policy_snapshot')->pluck('percentage')->sort()->values()->all();
    checkComp($policies===['20','50'],'procedure-specific policy snapshots');
});
$test('expense corrections and discounts preserve snapshots and flag overallocated entitlement',function() {
    $doctor=fixtureDoctor(); [$visit,$item]=fixtureVisit($doctor);
    $expense=$item->directExpenses()->create(['name'=>'Expense','amount'=>1000,'quantity'=>1,'currency'=>'GEL']);
    receipt($visit,5000,'2026-11-27'); $first=settleFor($doctor)[0]; $snapshot=$first->fresh()->getRawOriginal();
    receipt($visit,6720,'2026-12-21');
    $expense->update(['amount'=>1500]);
    checkComp(dueFor($doctor)===2488.0,'expense deducted twice');
    $expense->update(['amount'=>9000]);
    checkComp(!empty(reportFor($doctor)['details'][0]['owner_review_reasons']),'downward correction not flagged');
    try { settleFor($doctor); throw new RuntimeException('review did not block'); } catch(\Illuminate\Validation\ValidationException $e) {}
    checkComp($first->fresh()->getRawOriginal()===$snapshot,'historical evidence changed');
});
$test('deleted and corrected payments agree between detailed and compact calculations',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor);
    $payment=receipt($visit,5000,'2026-11-27'); receipt($visit,6720,'2026-12-21');
    // Simulate the eligibility state produced by an authorized cancellation;
    // payment/cash reversal mechanics are not replaced by this calculation test.
    DB::table('payments')->where('id',$payment->id)->update(['deleted_at'=>now()]);
    checkComp(dueFor($doctor)===2688.0,'detail deletion eligibility');
    $calculator=app(DoctorCompensationCalculator::class);
    checkComp($calculator->payableSummaries(collect([$doctor]))[$doctor->id]['clinic']['GEL']===2688.0,'compact deletion mismatch');
    settleFor($doctor);
    DB::table('payments')->where('visit_id',$visit->id)->update(['deleted_at'=>now()]);
    checkComp(!empty(reportFor($doctor)['details'][0]['owner_review_reasons']),'cancellation over-allocation not flagged');
});
$test('historical discount changes recalculate residuals without changing rates or prior compensation',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27'); $first=settleFor($doctor)[0];
    $before=$first->fresh()->getRawOriginal();
    $visit->update(['discount_value'=>40]);
    receipt($visit,3790,'2026-12-21');
    checkComp(dueFor($doctor)===1516.0,'discount change compounded or ignored');
    checkComp($first->fresh()->getRawOriginal()===$before,'discount changed prior payout');
    $payments=DB::table('payments')->orderBy('id')->get()->toJson();
    try { $visit->update(['discount_value'=>90]); throw new RuntimeException('discount below receipts was allowed'); }
    catch(\Illuminate\Validation\ValidationException $error) {}
    checkComp((float)$visit->fresh()->discount_value===40.0,'unsafe discount was persisted');
    // Separate synthetic historical inconsistency; the authorized edit guard above
    // remains intact. Its calculation must also withhold overallocated compensation.
    DB::table('visits')->where('id',$visit->id)->update(['discount_value'=>90,'discount_amount'=>13185]);
    checkComp(in_array('entitlement_below_confirmed_allocations',reportFor($doctor)['details'][0]['owner_review_reasons'],true),'discount over-allocation not reviewed');
    checkComp(DB::table('payments')->orderBy('id')->get()->toJson()===$payments,'discount calculation changed receipts');
});
$test('legacy complete evidence offsets allocation, incomplete evidence and rate conflicts require Owner review',function() {
    $doctor=fixtureDoctor(); [$visit,$item]=fixtureVisit($doctor); receipt($visit,5000,'2026-11-27');
    $s=SalarySettlement::create(['doctor_id'=>$doctor->id,'period_start'=>'2026-11-01','period_end'=>'2026-11-30','settled_at'=>now(),'currency'=>'GEL',
        'performed_total'=>14650,'direct_expense_total'=>0,'base_total'=>5000,'percentage'=>40,'salary_total'=>2000,'patient_group_slug'=>PatientGroup::CLINIC_SLUG,'status'=>'confirmed']);
    $s->items()->create(['visit_id'=>$visit->id,'visit_treatment_case_id'=>$item->id,'revenue'=>14650,'direct_expense'=>0,'salary_base'=>5000,'doctor_share'=>2000,
        'salary_percentage_snapshot'=>40,'total_value_snapshot'=>14650,'paid_amount_snapshot'=>5000,'outstanding_amount_snapshot'=>6720,
        'expense_snapshot'=>0,'base_snapshot'=>5000,'doctor_share_snapshot'=>2000,'is_full_discount_snapshot'=>false]);
    receipt($visit,6720,'2026-12-21');
    checkComp(dueFor($doctor)===2688.0,'legacy paid amount duplicated');
    $before=$s->items()->sole()->getRawOriginal(); settleFor($doctor);
    checkComp($s->items()->sole()->getRawOriginal()===$before,'legacy backfill');
    $doctor->update(['compensation_percentage'=>50]);
    checkComp(!empty(reportFor($doctor)['details'][0]['owner_review_reasons']),'work rate conflict silently reinterpreted');
});
$test('new Owner Split incremental allocations preserve canonical counterpart totals',function() {
    $doctor=fixtureDoctor(['owner_split_key'=>'levan']); $other=fixtureDoctor(['owner_split_key'=>'nodar']);
    [$visit]=fixtureVisit($doctor); $visit->update(['owner_split_override'=>'on']);
    receipt($visit,5000,'2026-11-27'); $first=settleFor($doctor)[0];
    checkComp((float)$first->salary_total===2500.0,'owner first half');
    receipt($visit,6720,'2026-12-21');
    $row=reportFor($doctor)['details'][0];
    checkComp($row['doctor_share']===3360.0 && $row['counterpart_share']===3360.0,'owner residual split');
    settleFor($doctor);
    checkComp((float)\App\Models\OwnerSalaryShare::where('source_doctor_id',$doctor->id)->sum('amount')===5860.0,'counterpart duplicate/loss');
});
$test('Israeli work-based percentage and fixed fee are not converted to receipt policies',function() {
    $doctor=fixtureDoctor(['israeli_visit_salary_type'=>'percent','israeli_visit_salary_rate'=>40]);
    [$visit]=fixtureVisit($doctor,'GEL',true); receipt($visit,5000,'2026-11-27');
    $calc=app(DoctorCompensationCalculator::class);
    $first=$calc->calculate($doctor->id,'2026-11-01','2026-12-24',patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG);
    checkComp($first['details'][0]['doctor_share']===5860.0,'Israeli work entitlement');
    $settlement=app(SalarySettlementService::class)->settle($doctor->id,'2026-11-01','2026-12-24',40,auth()->id(),
        patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG,israeliLabOnly:true,deferIsraeliPayment:true,selectedVisitIds:[$visit->id])[0];
    checkComp((float)$settlement->salary_total===5860.0,'Israeli settlement');
    receipt($visit,6720,'2026-12-21');
    checkComp($calc->calculate($doctor->id,'2026-11-01','2026-12-24',patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG)['details']===[],'Israeli receipt duplicated work');
    $doctor->update(['israeli_visit_salary_type'=>'fixed','israeli_visit_salary_rate'=>200]);
    $fixed=Visit::forceCreate(['id'=>1243,'patient_id'=>$visit->patient_id,'doctor_id'=>$doctor->id,'visit_date'=>'2026-12-07','visit_type'=>'treatment','total_price'=>1000,'currency'=>'GEL']);
    $fixed->treatmentCaseItems()->create(['custom_service_name'=>'Fixed fee work','quantity'=>1,'unit_price'=>1000,'currency'=>'GEL']);
    receipt($fixed,440,'2026-12-07');
    checkComp($calc->calculate($doctor->id,'2026-11-01','2026-12-24',patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG)['details'][0]['doctor_share']===200.0,'fixed fee duplicated');
    app(SalarySettlementService::class)->settle($doctor->id,'2026-11-01','2026-12-24',40,auth()->id(),
        patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG,israeliLabOnly:true,deferIsraeliPayment:true,selectedVisitIds:[$fixed->id]);
    receipt($fixed,560,'2026-12-21');
    checkComp($calc->calculate($doctor->id,'2026-11-01','2026-12-24',patientGroup:PatientGroup::ISRAEL_PARTNER_SLUG)['details']===[],'fixed per-visit compensation duplicated by later receipt');
});
$test('incomplete legacy evidence is blocked without a backfill',function() {
    $doctor=fixtureDoctor(); [$visit,$item]=fixtureVisit($doctor); receipt($visit,5000,'2026-11-27');
    $s=SalarySettlement::create(['doctor_id'=>$doctor->id,'period_start'=>'2026-11-01','period_end'=>'2026-11-30','settled_at'=>now(),'currency'=>'GEL',
        'performed_total'=>14650,'direct_expense_total'=>0,'base_total'=>5000,'percentage'=>40,'salary_total'=>2000,'patient_group_slug'=>PatientGroup::CLINIC_SLUG,'status'=>'confirmed']);
    $detail=$s->items()->create(['visit_id'=>$visit->id,'visit_treatment_case_id'=>$item->id,'revenue'=>14650,'direct_expense'=>0,'salary_base'=>5000,'doctor_share'=>2000]);
    $before=$detail->fresh()->getRawOriginal(); receipt($visit,6720,'2026-12-21');
    checkComp(in_array('incomplete_legacy_snapshot',reportFor($doctor)['details'][0]['owner_review_reasons'],true),'incomplete evidence was assumed');
    checkComp($detail->fresh()->getRawOriginal()===$before,'legacy row changed');
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->count()===0,'automatic backfill');
});
$test('payment corrections and visit cancellations flag prior allocations without changing payouts',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor); $payment=receipt($visit,5000,'2026-11-27');
    $s=settleFor($doctor)[0]; $before=$s->fresh()->getRawOriginal();
    app(\App\Services\Finance\OriginalRecordEditor::class)->update('payment:'.$payment->id,[
        'amount'=>4000,'currency'=>'GEL','payment_date'=>'2026-11-27','comment'=>'Synthetic authorized correction','correction_reason'=>'Synthetic authorized receipt correction',
        'splits'=>[['amount'=>4000,'currency'=>'GEL','payment_method'=>'bank_transfer']],
    ]);
    checkComp(!empty(reportFor($doctor)['details'][0]['owner_review_reasons']),'corrected receipt not reviewed');
    $paymentsBefore=DB::table('payments')->orderBy('id')->get()->toJson();
    try { app(\App\Services\VisitCancellationService::class)->cancel($visit,auth()->user(),'Synthetic cancellation'); throw new RuntimeException('settled visit cancellation was allowed'); }
    catch (\Illuminate\Validation\ValidationException $error) {}
    checkComp(DB::table('payments')->orderBy('id')->get()->toJson()===$paymentsBefore,'cancellation bypassed settlement protection');
    // Separate legacy state fixture: cancellation itself remains prohibited by the service.
    DB::table('visits')->where('id',$visit->id)->update(['cancelled_at'=>now(),'cancelled_by'=>auth()->id(),'cancellation_reason'=>'Synthetic historical cancelled state']);
    checkComp(!empty(reportFor($doctor)['details'][0]['owner_review_reasons']),'cancelled visit not reviewed');
    checkComp($s->fresh()->getRawOriginal()===$before,'payout changed after correction');
});
$test('existing Israeli rounding closure remains immutable and does not post money',function() {
    $doctor=fixtureDoctor();
    $s=SalarySettlement::create(['doctor_id'=>$doctor->id,'period_start'=>'2026-11-01','period_end'=>'2026-11-30','settled_at'=>now(),'currency'=>'GEL',
        'performed_total'=>1.01,'direct_expense_total'=>0,'base_total'=>1.01,'percentage'=>40,'salary_total'=>1.01,
        'uses_allocations'=>true,'patient_group_slug'=>PatientGroup::ISRAEL_PARTNER_SLUG,'status'=>'confirmed']);
    \App\Models\SalaryPayout::create(['salary_settlement_id'=>$s->id,'request_key'=>(string)\Illuminate\Support\Str::uuid(),'request_hash'=>str_repeat('a',64),'total_gel'=>1,'created_by'=>auth()->id()]);
    $before=movementSnapshot();
    app(\App\Services\SalaryRoundingClosureService::class)->closeOutstanding($s->id,[
        'confirmed'=>true,'expected_adjustment'=>0.01,'reason'=>'Synthetic Owner-approved rounding',
    ],auth()->user());
    checkComp(app(\App\Services\IsraeliSalaryPayoutService::class)->remaining($s)===0.0,'rounding closure not respected');
    checkComp(movementSnapshot()===$before,'rounding closure moved cash');
    try {$s->roundingClosure()->first()->update(['reason'=>'Changed']);throw new RuntimeException('closure changed');}catch(\Illuminate\Validation\ValidationException $e){}
});

$test('FX receipt splits keep the settled debt currency and existing financial rows',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor);
    app(\App\Services\PaymentProcessor::class)->process(['visit_id'=>$visit->id,'amount'=>5000,'currency'=>'GEL','payment_date'=>'2026-11-27'],
        [['amount'=>2000,'currency'=>'USD','exchange_rate'=>2.5,'payment_method'=>'bank_transfer']]);
    $before=movementSnapshot();
    checkComp(dueFor($doctor)===2000.0,'FX converted eligible amount');
    settleFor($doctor);
    checkComp(movementSnapshot()===$before,'FX allocations changed receipt/split/movement records');
});
$test('canonical minor-unit Owner Split remainders survive incremental allocations',function() {
    $doctor=fixtureDoctor(['owner_split_key'=>'levan']); fixtureDoctor(['owner_split_key'=>'nodar']);
    [$visit,$item]=fixtureVisit($doctor);
    $visit->update(['total_price'=>0.10,'owner_split_override'=>'on']);
    $item->update(['unit_price'=>0.10]);
    receipt($visit,0.03,'2026-11-27'); settleFor($doctor);
    receipt($visit,0.05,'2026-12-21'); settleFor($doctor);
    checkComp((int)ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('allocated_minor')===4,'source-owner rounding');
    checkComp((int)ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('counterpart_minor')===4,'counterpart rounding');
    checkComp(dueFor($doctor)===0.0,'rounding reappeared as unpaid work');
});

$test('changed procedure or patient policy is withheld consistently for Owner review',function() {
    $doctor=fixtureDoctor(); [$visit,$item,$patient]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27'); settleFor($doctor);
    receipt($visit,6720,'2026-12-21');
    $patient->update(['patient_group_id'=>PatientGroup::israelPartnerId()]);
    $report=reportFor($doctor);
    checkComp(in_array('changed_compensation_policy',$report['details'][0]['owner_review_reasons'],true),'changed patient policy lost historical evidence');
    $calculator=app(DoctorCompensationCalculator::class);
    checkComp(($calculator->payableSummaries(collect([$doctor]))[$doctor->id]['clinic']['GEL'] ?? 0)==0,'changed policy leaked into compact Clinic totals');
    checkComp(isset($calculator->clinicOwnerReviews[$doctor->id][$visit->id]),'review missing from overview');
    $patient->update(['patient_group_id'=>PatientGroup::clinicId()]);
    $excluded=TreatmentCase::create(['name'=>'Synthetic consultation','category'=>'consultation','is_active'=>true]);
    $item->update(['treatment_case_id'=>$excluded->id,'custom_service_name'=>null]);
    checkComp(in_array('procedure_eligibility_changed',reportFor($doctor)['details'][0]['owner_review_reasons'],true),'excluded historical procedure disappeared');
    try { settleFor($doctor); throw new RuntimeException('changed eligibility paid'); } catch(\Illuminate\Validation\ValidationException $error) {}
});
$test('forged visit selections remain rejected and do not create allocations',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor); receipt($visit,5000,'2026-11-27');
    try {
        app(SalarySettlementService::class)->settle($doctor->id,'2026-12-01','2026-12-24',40,auth()->id(),
            patientGroup:PatientGroup::CLINIC_SLUG,selectedVisitIds:[$visit->id,999999999]);
        throw new RuntimeException('forged selection accepted');
    } catch(\Illuminate\Validation\ValidationException $error) {}
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->count()===0,'forged selection wrote financial evidence');
});
$test('incremental payroll cycle preview and finalized amounts agree and retain Owner authorization',function() {
    $doctor=fixtureDoctor(); [$visit]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27'); settleFor($doctor);
    receipt($visit,6720,'2026-12-21');
    $service=app(\App\Services\ClinicPayrollCycleService::class);
    $preview=$service->preview();
    $row=collect($preview['doctors'])->firstWhere('id',$doctor->id);
    checkComp((float)$row['amounts']['GEL']===2688.0,'cycle preview missed residual');
    $restricted=User::forceCreate(['name'=>'Synthetic restricted','email'=>bin2hex(random_bytes(6)).'@comp.test',
        'password'=>bcrypt('SyntheticPassword42'),'role'=>User::ROLE_CLINICAL,'is_active'=>true]);
    try {
        $service->finalize($preview['payroll_date'],$preview['fingerprint'],$restricted);
        throw new RuntimeException('restricted user finalized payroll');
    } catch(\Symfony\Component\HttpKernel\Exception\HttpException $error) { checkComp($error->getStatusCode()===403,'wrong authorization failure'); }
    $cycle=$service->finalize($preview['payroll_date'],$preview['fingerprint'],auth()->user(),
        [\App\Services\ClinicPayrollCycleService::rowKey('doctors',$row)]);
    checkComp((float)$cycle->doctorSettlements()->where('doctor_id',$doctor->id)->sum('salary_total')===2688.0,'cycle settlement disagreement');
    checkComp(dueFor($doctor)===0.0,'cycle duplicated entitlement');
});
$test('insufficient cash payout fails atomically without changing cash or allocation history',function() {
    $doctor=fixtureDoctor(['clinic_salary_payment_method'=>'cash']); [$visit]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27');
    $day=app(\App\Support\CashboxManager::class)->today();
    $before=$day->fresh()->getRawOriginal(); $movements=movementSnapshot();
    try { settleFor($doctor); throw new RuntimeException('unfunded cash salary posted'); }
    catch(\Illuminate\Validation\ValidationException $error) { checkComp(isset($error->errors()['payroll']),'wrong funding validation'); }
    checkComp(ClinicCompensationAllocation::where('doctor_id',$doctor->id)->count()===0,'failed cash posting left allocations');
    checkComp(SalarySettlement::where('doctor_id',$doctor->id)->count()===0,'failed cash posting left settlement');
    checkComp($day->fresh()->getRawOriginal()===$before && movementSnapshot()===$movements,'failed payout changed cash history');
});
$test('explicit cash payout uses existing held-cash rules and preserves the closed cashier day',function() {
    $doctor=fixtureDoctor(['clinic_salary_payment_method'=>'cash']); [$visit]=fixtureVisit($doctor);
    receipt($visit,5000,'2026-11-27');
    app(\App\Services\FinanceManager::class)->create(['type'=>'income','transaction_date'=>now(),'category'=>'other_income',
        'amount'=>5000,'currency'=>'GEL','payment_method'=>'cash','cash_source'=>'current_cashier']);
    $day=app(\App\Support\CashboxManager::class)->today();
    $day->update(['status'=>'closed']);
    $before=$day->fresh()->getRawOriginal();
    $patientPayments=DB::table('payments')->orderBy('id')->get()->toJson();
    $settlement=settleFor($doctor)[0];
    $expense=\App\Models\FinanceTransaction::where('salary_settlement_id',$settlement->id)->sole();
    checkComp((float)$expense->amount===2000.0 && $expense->cash_source==='withdrawn_cash','existing cash posting rules changed');
    checkComp($expense->cashboxTransaction()->count()===0,'closed drawer got a new cash movement');
    checkComp($day->fresh()->getRawOriginal()===$before,'closed day changed');
    checkComp(DB::table('payments')->orderBy('id')->get()->toJson()===$patientPayments,'salary changed patient receipts');
});

// A real two-process PostgreSQL race, outside per-scenario rollback transactions.
$owner=syntheticOwner(); $doctor=fixtureDoctor();
[$visit]=fixtureVisit($doctor,id:random_int(900000,1900000));
receipt($visit,5000,'2026-11-27'); settleFor($doctor);
receipt($visit,6720,'2026-12-21');
$before=movementSnapshot();
$barrier=$testRoot.'/race-'.bin2hex(random_bytes(6));
$workers=[];
foreach (['a','b'] as $actor) {
    $worker=new Process([PHP_BINARY,__FILE__,'worker',(string)$doctor->id,(string)$owner->id,$barrier,$actor],$root);
    $worker->setTimeout(40); $worker->start(); $workers[]=$worker;
}
$deadline=microtime(true)+25;
while (!is_file($barrier.'.a.ready') || !is_file($barrier.'.b.ready')) {
    if (microtime(true)>$deadline) throw new RuntimeException('Workers did not reach barrier'); usleep(20000);
}
file_put_contents($barrier.'.go','go');
$out=[];
foreach ($workers as $worker) { $worker->wait(); checkComp($worker->isSuccessful(),$worker->getErrorOutput()); $out[]=trim($worker->getOutput()); }
sort($out);
checkComp($out===['allocated','rejected'],'concurrent allocation duplicated or disappeared');
checkComp((int)ClinicCompensationAllocation::where('doctor_id',$doctor->id)->sum('allocated_minor')===468800,'concurrent overpayment');
checkComp(movementSnapshot()===$before,'concurrent attempts changed patient movements');
$results[]='concurrent PostgreSQL attempts allocate the residual once';
echo json_encode(['passed'=>count($results),'scenarios'=>$results],JSON_PRETTY_PRINT)."\n";
