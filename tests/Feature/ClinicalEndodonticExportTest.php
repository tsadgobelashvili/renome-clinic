<?php

use App\Models\{User, Patient, PatientGroup, Doctor, Visit};
use App\Services\{ClinicalHistoryReader, ClinicalRecordExport, ClinicalTherapyProjection, ClinicalAccountManager};
use App\Support\ClinicalToothNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('unambiguous FDI notations normalize without admitting other numeric descriptions', function () {
    foreach (['21, 22, 23', '2.1 2.2 2.3', '2,1 2,2 2,3', '21 2.2 2,3'] as $text) {
        expect(ClinicalToothNumbers::parse($text))->toBe(['21','22','23']);
        $projection = app(ClinicalTherapyProjection::class)->describe((object)['name' => $text]);
        expect($projection['inferred'])->toBeTrue()->and($projection['type'])->toBe('root_canal');
    }
    foreach (['21', '2.1', '2,1'] as $text) expect(ClinicalToothNumbers::parse($text))->toBe(['21']);
    expect(ClinicalToothNumbers::parse('21 2.1 2,1'))->toBe(['21']);
    foreach (['2,1,2,2','2,10','21.00','2.10','21 GEL','price 21','99','39','2026','2','1,2,3','cleaning 21'] as $text) {
        expect(app(ClinicalTherapyProjection::class)->describe((object)['name' => $text])['inferred'])->toBeFalse();
    }
});

test('inferred export errors are visible and existing confirmation unlocks both PDF languages and full history', function (bool $partner) {
    $this->actingAs(User::factory()->create(['role' => 'owner']));
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Endodontic',
        'patient_group_id' => $partner ? PatientGroup::israelPartnerId() : PatientGroup::clinicId()]);
    $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Therapist', 'is_active' => true, 'specialties' => ['therapy']]);
    $visit = Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>today(),
        'visit_type'=>'treatment','total_price'=>100,'currency'=>'GEL','treatment_notes'=>'2,1 2,2 2,3']);
    $original = $visit->fresh()->getRawOriginal();
    $reader = app(ClinicalHistoryReader::class);
    $entry = $reader->query($patient->id)->sole();
    foreach (['ka','en'] as $language) {
        $this->get(route('patients.clinical-record.pdf', [$patient,$entry->entry_key,$language]))
            ->assertStatus(422)->assertSee(__('clinical.confirm_inferred'))->assertSee('tableAction=editClinical',false);
        $this->get(route('patients.clinical-history.pdf', [$patient,'language'=>$language]))
            ->assertStatus(422)->assertSee(__('clinical.confirm_inferred'));
    }
    $page = Livewire::test(\App\Filament\Pages\ClinicalHistory::class)->mountTableAction('editClinical',$entry);
    $rows = $page->get('mountedActions.0.data.procedures');
    $rows[0]['source_confirmed'] = true;
    $page->set('mountedActions.0.data.procedures',$rows)->callMountedAction()->assertHasNoTableActionErrors();
    $confirmed = $reader->query($patient->id)->sole();
    expect($visit->fresh()->getRawOriginal())->toBe($original);
    if ($partner) {
        $restricted = app(ClinicalAccountManager::class)->save($doctor, ['enabled'=>true,'email'=>'endo@example.test','password'=>'Pass1234']);
        $this->actingAs($restricted)->withSession(['clinical_session_version'=>$restricted->clinicalAccess->session_version,
            'password_hash_web'=>$restricted->getAuthPassword()]);
    }
    foreach (['ka','en'] as $language) {
        $response = $this->get(route('patients.clinical-record.pdf', [$patient,$confirmed->entry_key,$language]));
        expect($response->headers->get('Location'))->toBeNull();
        $response->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get(route('patients.clinical-history.pdf', [$patient,'language'=>$language]))->assertOk()->assertHeader('Content-Type','application/pdf');
    }
})->with([false,true]);
