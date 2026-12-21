<?php

use App\Filament\Pages\ClinicalHistory;
use App\Models\PatientGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('clinical patient selector synthetic search timing and query profile', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $group = PatientGroup::clinicId();
    for ($batch=0; $batch<10; $batch++) {
        $rows=[];
        for ($i=0; $i<500; $i++) $rows[]=['patient_number'=>$batch*500+$i+1, 'first_name'=>'Synthetic'.($batch*500+$i), 'last_name'=>'SearchFixture', 'patient_group_id'=>$group, 'lab_display_name'=>'Alias'.($batch*500+$i), 'birth_date'=>'1990-01-01'];
        DB::table('patients')->insert($rows);
    }
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical');
    $component=$page->instance();
    $field=$component->getSchema($component->getMountedActionSchemaName())->getFlatFields()['patient_id'];
    $samples=[]; $planInputs=[];
    foreach (['Synthetic49','Synthetic4999 SearchFixture','Alias4999'] as $term) {
        $timings=[]; $counts=[]; $dbTimes=[];
        for ($i=0;$i<7;$i++) {
            DB::flushQueryLog(); DB::enableQueryLog(); $start=hrtime(true);
            $results=$field->getSearchResultsForJs($term);
            $timings[]=(hrtime(true)-$start)/1e6;
            $log=DB::getQueryLog(); DB::disableQueryLog();
            $counts[]=count($log); $dbTimes[]=array_sum(array_column($log,'time'));
            expect(count($results))->toBeLessThanOrEqual(30);
        }
        sort($timings); sort($dbTimes);
        $samples[]=['callback_median_ms'=>$timings[3],'db_median_ms'=>$dbTimes[3],'query_counts'=>array_values(array_unique($counts)), 'result_count'=>count($results)];
        $planInputs[]=['sql'=>$log[0]['query'], 'bindings'=>$log[0]['bindings']];
    }
    DB::flushQueryLog(); DB::enableQueryLog(); $start=hrtime(true);
    $page->call('callSchemaComponentMethod',$field->getKey(),'getSearchResultsForJs',['search'=>'Synthetic49']);
    $requestMs=(hrtime(true)-$start)/1e6;
    $log=DB::getQueryLog(); DB::disableQueryLog();
    $metrics=['synthetic_rows'=>5000,'debounce_ms'=>$field->getSearchDebounce(),'samples'=>$samples,'livewire_test_request_ms'=>$requestMs,'livewire_query_count'=>count($log),'lab_queries'=>count(array_filter($log,fn($q)=>str_contains($q['query'],'lab_main_works')))];
    expect($metrics['livewire_query_count'])->toBe(1)->and($metrics['lab_queries'])->toBe(0);
    $directory=storage_path('framework/testing');
    if (!is_dir($directory)) mkdir($directory,0777,true);
    file_put_contents($directory.'/clinical-patient-search-'.(getenv('CLINICAL_SEARCH_PHASE') ?: 'baseline').'.json',json_encode($metrics,JSON_PRETTY_PRINT));
    file_put_contents($directory.'/clinical-patient-search-plans-'.(getenv('CLINICAL_SEARCH_PHASE') ?: 'baseline').'.json',json_encode($planInputs,JSON_PRETTY_PRINT));
});

test('clinical patient selector preserves names aliases birth dates identities and restricted patient groups', function () {
    $owner=User::factory()->create(['role'=>'owner']); $this->actingAs($owner);
    $clinic=\App\Models\Patient::create(['first_name'=>'დავით','last_name'=>'ტესტი','first_name_latin'=>'Davit','last_name_latin'=>'Test','lab_display_name'=>'Laboratory Alternate Name','birth_date'=>'1990-02-03']);
    $israel=\App\Models\Patient::create(['first_name'=>'Israeli','last_name'=>'Patient','lab_display_name'=>'Laboratory Alternate Name','patient_group_id'=>PatientGroup::israelPartnerId()]);
    foreach (['დავით ტესტი','დავ','Davit Test','vit','Alternate Laboratory','Laboratory Alternate Name',(string)$clinic->patient_number] as $term) {
        expect(\App\Support\ClinicalPatientSearch::options($term))->toHaveKey($clinic->id);
    }
    expect(\App\Support\ClinicalPatientSearch::options('Davit')[$clinic->id])->toContain('03.02.1990');
    $doctor=\App\Models\Doctor::create(['first_name'=>'Search','last_name'=>'Test','is_active'=>true]);
    $user=app(\App\Services\ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'synthetic-search@example.test','password'=>'SyntheticPassword42']);
    $this->actingAs($user);
    $results=\App\Support\ClinicalPatientSearch::options('Laboratory');
    expect($results)->toHaveKey($israel->id)->not->toHaveKey($clinic->id);
});

test('patient only laboratory selection batches doctor population without duplicate discovery queries', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=\App\Models\Patient::create(['first_name'=>'Synthetic','last_name'=>'Workflow']);
    $doctor=\App\Models\Doctor::create(['first_name'=>'Synthetic','last_name'=>'Assignment']);
    $case=\App\Models\LabCase::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'case_date'=>'2020-01-01','source'=>'clinic','status'=>'open']);
    $work=$case->mainWorks()->create(['material'=>'zircon','quantity'=>4]);
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical');
    $measure=function (callable $request): array {
        DB::flushQueryLog(); DB::enableQueryLog(); $start=hrtime(true); $request();
        $ms=(hrtime(true)-$start)/1e6; $log=DB::getQueryLog(); DB::disableQueryLog();
        return ['request_ms'=>$ms,'total_queries'=>count($log),'discovery_queries'=>count(array_filter($log,fn($q)=>str_starts_with($q['query'],'select "id", "lab_case_id", "material", "quantity" from "lab_main_works"')))];
    };
    $selection=$measure(fn ()=>$page->set('mountedActions.0.data.patient_id',$patient->id));
    $component=$page->instance();
    $field=$component->getSchema($component->getMountedActionSchemaName())->getFlatFields()['patient_id'];
    $typing=$measure(fn ()=>$page->call('callSchemaComponentMethod',$field->getKey(),'getSearchResultsForJs',['search'=>'Synthetic']));
    expect($typing['discovery_queries'])->toBe(0);
    $draft=['direction'=>'orthopedics','type'=>'zirconia','lab_links'=>[['lab_main_work_id'=>$work->id,'quantity'=>4,'confirmed'=>false]]];
    $fill=$measure(fn ()=>$page->update(updates: [
        'mountedActions.0.data.clinical_procedure_draft'=>$draft,
        'mountedActions.0.data.lab_auto_work_id'=>$work->id,
        'mountedActions.0.data.doctor_id'=>$doctor->id,
    ]));
    expect($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBe($draft);
    file_put_contents(storage_path('framework/testing/clinical-patient-only-workflow.json'),json_encode(['patient_selection'=>$selection,'typing_with_patient_selected'=>$typing,'fill_doctor_population'=>$fill],JSON_PRETTY_PRINT));
    expect($selection['discovery_queries'])->toBe(1)->and($fill['discovery_queries'])->toBe(1);
});
