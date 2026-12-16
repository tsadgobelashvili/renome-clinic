<?php

use App\Models\{User,Patient,Doctor,ClinicalRecord};
use App\Services\{ClinicalRecordWriter,ClinicalExportSelection,ClinicalHistoryExportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('measure large synthetic history without touching application databases', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Audit']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    for($i=0;$i<100;$i++) app(ClinicalRecordWriter::class)->save([
        'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->subDays($i)->toDateString(),
        'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>'surgery','type'=>'check']],
    ]);
    $metrics=[];
    foreach(['list'=>fn()=>app(\App\Services\ClinicalHistoryReader::class)->query($patient->id)->limit(10)->get(),
        'selection'=>fn()=>app(ClinicalExportSelection::class)->rows($patient),
        'full_document'=>fn()=>app(ClinicalHistoryExportService::class)->document($patient)] as $name=>$operation){
        DB::flushQueryLog();DB::enableQueryLog();$start=microtime(true);$result=$operation();
        $metrics[$name]=['ms'=>round((microtime(true)-$start)*1000,2),'queries'=>count(DB::getQueryLog()),'frequent_queries'=>collect(DB::getQueryLog())->countBy('query')->sortDesc()->take(4)->all()];DB::disableQueryLog();
        expect($result)->not->toBeEmpty();
        if($name!=='list') expect($metrics[$name]['queries'])->toBeLessThan(30);
    }
    expect(ClinicalRecord::count())->toBe(100);
    file_put_contents(storage_path('framework/testing/clinical-history/final-audit-2026-12-16/performance.json'),json_encode($metrics,JSON_PRETTY_PRINT));
});

test('application rollback retains clinical account links and revocation versions',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Rollback','is_active'=>true]);
    $user=app(\App\Services\ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'rollback@audit.invalid','password'=>'SyntheticPassword42']);
    $before=$user->clinicalAccess->getRawOriginal();
    (require database_path('migrations/2026_12_15_230000_create_clinical_user_access.php'))->down();
    expect($user->clinicalAccess->fresh()->getRawOriginal())->toBe($before);
});

test('measure Israeli patient laboratory and therapy lookups on synthetic data',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Lookups','patient_group_id'=>\App\Models\PatientGroup::israelPartnerId()]);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','specialties'=>['therapy']]);
    for($i=0;$i<10;$i++){
        $case=\App\Models\LabCase::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'case_date'=>today(),'status'=>'completed','source'=>'israeli']);
        $case->mainWorks()->create(['quantity'=>5,'material'=>'zircon']);
        $visit=\App\Models\Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>today()->subDays($i),'visit_type'=>'treatment','total_price'=>9999,'currency'=>'GEL']);
        $visit->treatmentCaseItems()->create(['custom_service_name'=>'Root canal treatment','quantity'=>1,'teeth'=>'14','unit_price'=>9999]);
    }
    $metrics=[];
    foreach(['Israeli_patient_search'=>fn()=>Patient::where('patient_group_id',$patient->patient_group_id)->searchForClinic('Synthetic')->limit(25)->get(),
        'laboratory_search'=>fn()=>app(\App\Services\ClinicalLaboratory::class)->discover($doctor->id,$patient->id,search:'Synthetic'),
        'therapy_lookup'=>fn()=>app(\App\Services\ClinicalTherapySources::class)->options($patient->id)] as $name=>$operation){
        DB::flushQueryLog();DB::enableQueryLog();$start=microtime(true);$rows=$operation();
        $metrics[$name]=['ms'=>round((microtime(true)-$start)*1000,2),'queries'=>count(DB::getQueryLog()),'results'=>count($rows)];DB::disableQueryLog();
        expect($rows)->not->toBeEmpty();
        if($name!=='Israeli_patient_search') expect(json_encode($rows))->not->toContain('unit_price','9999','salary');
    }
    file_put_contents(storage_path('framework/testing/clinical-history/final-audit-2026-12-16/lookup-performance.json'),json_encode($metrics,JSON_PRETTY_PRINT));
});
