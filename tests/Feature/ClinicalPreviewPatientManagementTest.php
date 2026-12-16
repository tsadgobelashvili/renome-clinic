<?php
use App\Models\{Patient,PatientGroup,User,ClinicalRecord};
use App\Filament\Resources\Patients\Pages\{ListPatients,CreatePatient,EditPatient,ViewPatient};
use App\Filament\Resources\PartnerPatients\Pages\{ListPartnerPatients,CreatePartnerPatient,EditPartnerPatient};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Gate,Http};
use Livewire\Livewire;
uses(RefreshDatabase::class);
beforeEach(function(){Http::preventStrayRequests();});

test('preview owner keeps original patient management for both groups',function(bool $partner){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $list=Livewire::test($partner?ListPartnerPatients::class:ListPatients::class)->assertSuccessful();
    if($partner)$list->assertActionExists('create');
    else $list->assertTableActionExists('create')->assertTableActionExists('quickDebtFilter');
    $data=['first_name'=>'Synthetic','last_name'=>$partner?'Israeli Owner Workflow':'Clinic Owner Workflow','phone'=>'555000987',
        'patient_group_id'=>$partner?PatientGroup::israelPartnerId():PatientGroup::clinicId()];
    Livewire::test($partner?CreatePartnerPatient::class:CreatePatient::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
    $patient=Patient::where('last_name',$data['last_name'])->sole();
    expect($patient->patient_group_id)->toBe($data['patient_group_id']);
    $profile=Livewire::test(ViewPatient::class,['record'=>$patient->getRouteKey()])->assertSuccessful()->assertActionExists('edit')->assertActionExists('createVisit');
    if(!$partner)$profile->assertActionExists('makePayment');
    Livewire::test($partner?EditPartnerPatient::class:EditPatient::class,['record'=>$patient->getRouteKey()])
        ->fillForm(['last_name'=>$data['last_name'].' Corrected'])->call('save')->assertHasNoFormErrors();
    expect($patient->fresh()->last_name)->toBe($data['last_name'].' Corrected');
    expect(Gate::allows('create',ClinicalRecord::class))->toBeTrue();
})->with([false,true]);

test('table only assistant view does not imply loss of owner permissions',function(){
    $this->actingAs(User::factory()->create(['role'=>'assistant']));
    Livewire::test(ListPatients::class)->assertSuccessful()->assertTableActionDoesNotExist('create')->assertTableActionDoesNotExist('quickDebtFilter')
        ->assertTableColumnDoesNotExist('outstanding_balance');
    expect(Gate::allows('create',Patient::class))->toBeFalse()->and(Gate::allows('create',ClinicalRecord::class))->toBeFalse();
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Protected']);
    expect(Gate::allows('update',$patient))->toBeFalse();
    $this->get('/patients/create')->assertForbidden();
    $this->get('/partner-patients/create')->assertForbidden();
    $this->get('/clinical-history')->assertForbidden();
});
