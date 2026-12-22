<?php

use App\Filament\Pages\ClinicalHistory;
use App\Models\{ClinicalRecord, Doctor, Patient, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

test('implant placement 11 followed by implant removal 21 resets the rendered draft and saves both procedures', function () {
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Draft']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm([
        'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),
    ]);
    $instance=$page->instance();
    $field=$instance->getSchema($instance->getMountedActionSchemaName())->getFlatFields()['procedures'];
    $dir=storage_path('framework/testing/clinical-draft-reset');File::ensureDirectoryExists($dir);
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    File::put($dir.'/fixture.json',json_encode(['html'=>$field->toHtml()],JSON_THROW_ON_ERROR));
    $process=new Process(['node',base_path('tests/Support/clinical-draft-reset.cjs')],base_path(),timeout:45);
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    $state=json_decode(File::get($dir.'/result.json'),true,flags:JSON_THROW_ON_ERROR);
    $page->set('mountedActions.0.data.procedures',$state['rows'])
        ->set('mountedActions.0.data.clinical_procedure_draft',['direction'=>'surgery','type'=>'implant_removal','teeth'=>['22'],'quantity'=>1])
        ->set('mountedActions.0.data.clinical_draft_pending',true)
        ->callMountedAction()->assertHasActionErrors();
    expect(ClinicalRecord::count())->toBe(0);
    $page->set('mountedActions.0.data.procedures',$state['rows'])
        ->set('mountedActions.0.data.clinical_procedure_draft',$state['backup'])
        ->set('mountedActions.0.data.clinical_draft_pending',$state['pending'])
        ->callMountedAction()->assertHasNoActionErrors();
    $record=ClinicalRecord::sole();
    expect($record->procedures->pluck('type')->all())->toBe(['implantation','implant_removal'])
        ->and($record->procedures[0]->details['teeth'])->toBe(['11'])
        ->and($record->procedures[1]->details['teeth'])->toBe(['21'])
        ->and($record->audits()->count())->toBe(1);
});
