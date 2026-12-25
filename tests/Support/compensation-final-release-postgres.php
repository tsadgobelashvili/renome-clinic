<?php
define('CLINIC_EXPENSE_HELPERS_ONLY',true);
require __DIR__.'/legacy-owner-compensation-postgres.php';
use App\Models\{Visit,SalarySettlement,TreatmentCase};
use App\Services\DoctorCompensationCalculator;
use Illuminate\Support\Facades\DB;
$count=0;
$test=function($name,$body)use(&$count){DB::beginTransaction();try{syntheticOwner();$body();$count++;echo "PASS $name\n";}finally{DB::rollBack();}};
$test('proven historical rounding is informational without rewriting allocations',function(){
    [$doctor,$other,$visit,$implant,$second,$source,$share]=ownerFixture();
    $before=$source->items()->orderBy('id')->get()->toJson();$header=$source->fresh()->getRawOriginal();$owner=$share->fresh()->getRawOriginal();$money=movementSnapshot();
    $row=ownerRow($doctor);
    checkComp($row['owner_review_reasons']===[] && $row['historical_rounding_information']['doctor_difference_minor']===1
        && $row['historical_rounding_information']['counterpart_difference_minor']===1,'rounding not proven');
    checkComp($row['doctor_share']===0.0 && $row['counterpart_share']===0.0,'rounding created balance');
    checkComp(DoctorCompensationCalculator::selectableVisitRows(reportFor($doctor))->isEmpty(),'informational row selected');
    checkComp($source->items()->orderBy('id')->get()->toJson()===$before && $source->fresh()->getRawOriginal()===$header
        && $share->fresh()->getRawOriginal()===$owner && movementSnapshot()===$money,'historical records changed');
    receipt($visit,6720,'2026-12-21');$row=ownerRow($doctor);
    checkComp(empty($row['historical_rounding_information']) && $row['doctor_share']===3359.99,'future receipts or actual allocations ignored');
});
$test('small genuine expense changes remain blocked without a monetary tolerance',function(){
    [$doctor,$other,$visit,$implant]=ownerFixture();
    $implant->directExpenses()->first()->update(['amount'=>4200.02]);$row=ownerRow($doctor);
    checkComp(!empty($row['owner_review_reasons']) && empty($row['historical_rounding_information']),'small genuine correction hidden');
});
$test('eligibility holds are not selected and do not block valid salary finalization',function(){
    [$doctor,$other,$visit]=ownerFixture();
    $excluded=TreatmentCase::create(['name'=>'Excluded consultation','category'=>'consultation','is_active'=>true]);
    foreach([635,34] as $id){
        $v=Visit::forceCreate(['id'=>$id,'patient_id'=>$visit->patient_id,'doctor_id'=>$doctor->id,'visit_date'=>'2026-11-27','visit_type'=>'treatment','total_price'=>100,'currency'=>'GEL']);
        $i=$v->treatmentCaseItems()->create(['treatment_case_id'=>$excluded->id,'quantity'=>1,'unit_price'=>100,'currency'=>'GEL']);
        $s=SalarySettlement::create(['doctor_id'=>$doctor->id,'period_start'=>'2026-11-01','period_end'=>'2026-11-30','settled_at'=>now(),
            'currency'=>'GEL','patient_group_slug'=>'clinic','status'=>'confirmed','performed_total'=>100,'direct_expense_total'=>0,'base_total'=>100,
            'normal_salary_total'=>50,'owner_split_received_total'=>0,'salary_total'=>50,'percentage'=>50]);
        $s->items()->create(['visit_id'=>$id,'visit_treatment_case_id'=>$i->id,'doctor_share'=>50,'revenue'=>100,'direct_expense'=>0,'salary_base'=>100,'is_full_discount_snapshot'=>false]);
    }
    $valid=Visit::forceCreate(['id'=>1244,'patient_id'=>$visit->patient_id,'doctor_id'=>$doctor->id,'visit_date'=>'2026-12-21','visit_type'=>'treatment','total_price'=>100,'currency'=>'GEL','owner_split_override'=>'on']);
    $valid->treatmentCaseItems()->create(['custom_service_name'=>'Valid current work','quantity'=>1,'unit_price'=>100,'currency'=>'GEL']);receipt($valid,100,'2026-12-21');
    $report=reportFor($doctor);
    foreach([635,34] as $id)checkComp(in_array('procedure_eligibility_changed',collect($report['details'])->firstWhere('visit_id',$id)['owner_review_reasons'],true),'eligibility hold cleared');
    $method=new ReflectionMethod(\App\Filament\Actions\DoctorSalaryAction::class,'initialData');
    $defaults=$method->invoke(null,$doctor,['from'=>'2026-11-01','until'=>'2026-12-24']);
    checkComp($defaults['selected_visit_ids']===[(string)$valid->id],'blocked or informational row in defaults');
    $service=app(\App\Services\SalarySettlementService::class);
    try{$service->settle($doctor->id,'2026-11-01','2026-12-24',40,auth()->id(),patientGroup:'clinic',selectedVisitIds:[635,$valid->id]);throw new RuntimeException('forged blocked selection accepted');}
    catch(\Illuminate\Validation\ValidationException $e){}
    DB::beginTransaction();
    try {
        $auto=$service->settle($doctor->id,'2026-11-01','2026-12-24',40,auth()->id(),patientGroup:'clinic');
        checkComp((float)$auto[0]->salary_total===50.0,'implicit default finalization blocked valid work');
    } finally {DB::rollBack();}
    $settlements=$service->settle($doctor->id,'2026-11-01','2026-12-24',40,auth()->id(),patientGroup:'clinic',selectedVisitIds:array_map('intval',$defaults['selected_visit_ids']));
    checkComp((float)$settlements[0]->salary_total===50.0,'unrelated valid compensation blocked or changed');
});
echo "Passed $count focused final-release scenarios.\n";
