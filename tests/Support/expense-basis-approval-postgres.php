<?php
define('CLINIC_EXPENSE_HELPERS_ONLY',true);
require __DIR__.'/legacy-owner-compensation-postgres.php';
use App\Services\ClinicExpenseBasisApprovalService as Approvals;
use App\Models\{ClinicExpenseBasisApproval,User};
use Illuminate\Support\Facades\DB;
$passed=0;
$test=function($name,$body)use(&$passed){DB::beginTransaction();try{syntheticOwner();$body();$passed++;echo "PASS $name\n";}finally{DB::rollBack();}};
$approve=fn($visit,$amount=420000)=>app(Approvals::class)->approve($visit->id,auth()->user(),$amount,'Owner confirms the recorded historical implant expense.');
$test('specific Owner approval unlocks reliable missing expense without financial reconstruction',function()use($approve){
    [$doctor,$other,$visit,$item,$second,$source,$share]=ownerFixture(true,false);receipt($visit,6720,'2026-12-21');
    $old=$source->fresh()->getRawOriginal();$oldShare=$share->fresh()->getRawOriginal();$moves=movementSnapshot();
    checkComp(ownerRow($doctor)['doctor_share']===0.0,'missing expense auto approved');
    $ids=$approve($visit);checkComp($ids===$approve($visit),'duplicate approval');
    $row=ownerRow($doctor);
    checkComp($row['owner_review_reasons']===[] && $row['doctor_share']===3359.99 && $row['counterpart_share']===3359.99,'approved basis not used');
    checkComp($item->directExpenses()->count()===0 && movementSnapshot()===$moves,'expense or money created');
    checkComp($source->fresh()->getRawOriginal()===$old && $share->fresh()->getRawOriginal()===$oldShare,'historical allocation changed');
    $audit=ClinicExpenseBasisApproval::findOrFail($ids[0]);
    checkComp($audit->approved_by===auth()->id() && $audit->amount_minor===420000 && $audit->reason!=='','missing audit');
});
$test('explicit current corrections invalidate approval and missing rows later require renewed review',function()use($approve){
    [$doctor,$other,$visit,$item]=ownerFixture(true,false);receipt($visit,6720,'2026-12-21');
    $ids=$approve($visit);
    $expense=app(\App\Services\DirectExpenseService::class)->save($item,null,'Authorized corrected expense',4000);
    checkComp(ClinicExpenseBasisApproval::find($ids[0])->invalidated_at!==null,'correction did not invalidate approval');
    checkComp(ownerRow($doctor)['doctor_share']===0.0,'approval overrode explicit correction');
    try{$approve($visit);throw new RuntimeException('current correction was overridden by approval');}catch(\Illuminate\Validation\ValidationException $e){}
    app(\App\Services\DirectExpenseService::class)->delete($item,$expense->id);
    checkComp(ownerRow($doctor)['doctor_share']===0.0,'old approval revived after deletion');
    $renewed=$approve($visit);checkComp($renewed!==$ids && ownerRow($doctor)['doctor_share']===3359.99,'renewed explicit approval failed');
});
$test('Owner approval cannot authorize a wrong amount, unrelated row or restricted user',function()use($approve){
    [$doctor,$other,$visit]=ownerFixture(true,false);receipt($visit,6720,'2026-12-21');
    try{$approve($visit,400000);throw new RuntimeException('wrong amount approved');}catch(\Illuminate\Validation\ValidationException $e){}
    $restricted=User::forceCreate(['name'=>'Synthetic restricted','email'=>bin2hex(random_bytes(6)).'@comp.test','password'=>bcrypt('SyntheticPassword42'),'role'=>'clinical','is_active'=>true]);
    try{app(Approvals::class)->approve($visit->id,$restricted,420000,'Not authorized to approve evidence');throw new RuntimeException('unauthorized approval');}
    catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){checkComp($e->getStatusCode()===403,'wrong access denial');}
    checkComp(ClinicExpenseBasisApproval::count()===0,'invalid approval persisted');
});
$test('accepted expense basis remains cumulative across subsequent receipts and settlements',function()use($approve){
    [$doctor,$other,$visit]=ownerFixture(true,false);receipt($visit,1000,'2026-12-05');
    $approve($visit);checkComp(ownerRow($doctor)['doctor_share']===499.99,'partial residual wrong');
    settleFor($doctor);receipt($visit,5720,'2026-12-21');
    $row=ownerRow($doctor);checkComp($row['owner_review_reasons']===[] && $row['doctor_share']===2860.0 && $row['counterpart_share']===2860.0,'basis lost or expense deducted twice');
    settleFor($doctor);checkComp(dueFor($doctor)===0.0,'duplicate residual');
});
echo "Passed $passed focused PostgreSQL scenarios.\n";
