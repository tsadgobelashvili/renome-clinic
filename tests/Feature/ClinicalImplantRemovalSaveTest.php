<?php

use App\Filament\Pages\ClinicalHistory;
use App\Models\{User,Patient,PatientGroup,Doctor,ClinicalRecord};
use App\Services\ClinicalAccountManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('both roles save implantation and implant removal and see contextual validation failures',function(bool $restricted){
    Http::preventStrayRequests();app()->setLocale('en');
    $owner=User::factory()->create(['role'=>'owner']);$this->actingAs($owner);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Patient','patient_group_id'=>PatientGroup::israelPartnerId()]);
    if($restricted)$this->actingAs(app(ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'synthetic-save@example.test','password'=>'SyntheticPassword42']));
    $rows=[['direction'=>'surgery','type'=>'implantation','teeth'=>['11'],'quantity'=>1],['direction'=>'surgery','type'=>'implant_removal','teeth'=>['21']]];
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),'procedures'=>$rows]);
    $page->callMountedAction()->assertHasActionErrors(['procedures']);
    expect($page->instance()->getErrorBag()->first('mountedActions.0.data.procedures'))->toContain('Procedure 2 (Implant removal)', 'Quantity');
    expect(ClinicalRecord::count())->toBe(0);
    $rows[1]['quantity']=1;
    $page->set('mountedActions.0.data.procedures',$rows)->set('mountedActions.0.data.clinical_draft_pending',true)->callMountedAction()->assertHasActionErrors();
    expect(ClinicalRecord::count())->toBe(0);
    $page->set('mountedActions.0.data.clinical_draft_pending',false)->callMountedAction()->assertHasNoActionErrors();
    $record=ClinicalRecord::sole();expect($record->created_by)->toBe(auth()->id())->and($record->procedures)->toHaveCount(2)
        ->and($record->procedures[1]->details['quantity'])->toBe(1)->and($record->audits()->count())->toBe(1);
})->with([false,true]);
