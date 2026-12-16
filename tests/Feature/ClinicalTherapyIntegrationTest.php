<?php
use App\Models\{User,Patient,PatientGroup,Doctor,Visit,ClinicalRecord};
use App\Services\{ClinicalHistoryReader,ClinicalTherapyProjection,ClinicalRecordWriter,ClinicalRecordExport};
use App\Filament\Pages\ClinicalHistory;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
uses(RefreshDatabase::class);
beforeEach(function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));app()->setLocale('ka');
    $this->patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Therapy']);
    $this->doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Therapist','specialties'=>['therapy']]);
    $this->visit=Visit::create(['patient_id'=>$this->patient->id,'doctor_id'=>$this->doctor->id,'visit_date'=>today(),'visit_type'=>'treatment','total_price'=>999,'currency'=>'GEL']);
    $this->item=$this->visit->treatmentCaseItems()->create(['custom_service_name'=>'14, 15','quantity'=>2,'unit_price'=>499.5]);
});
test('therapy projection parses only explicit clinical teeth and preserves procedure names',function(){
    $p=app(ClinicalTherapyProjection::class);
    foreach(['14, 15','24, 25, 26','36'] as $name){$row=$p->describe((object)['custom_service_name'=>$name]);expect($row['inferred'])->toBeTrue()->and($row['label'])->toBe('ენდოდონტია');}
    $row=$p->describe((object)['custom_service_name'=>'რესტავრაცია 14, 15']);expect($row['inferred'])->toBeFalse()->and($row['label'])->toBe('რესტავრაცია 14, 15')->and($row['teeth'])->toBe(['14','15']);
    foreach(['Price 36 GEL','Visit #14 on 15.12.2026','quantity 24','14.50','2026-12-15'] as $name) expect($p->describe((object)['custom_service_name'=>$name])['teeth'])->toBe([]);
    expect($p->describe((object)['teeth'=>'["14","15"]'])['teeth'])->toBe(['14','15']);
});
test('clinical visit narrative without items is projected and confirmed once without source mutation',function(){
    DB::table('visit_treatment_cases')->where('id',$this->item->id)->delete();
    $this->visit->update(['treatment_notes'=>'24, 25, 26']);
    $before=$this->visit->fresh()->getRawOriginal();
    $reader=app(ClinicalHistoryReader::class);$entry=$reader->query($this->patient->id)->sole();
    expect($reader->details($entry)['procedures'][0]['details']['teeth'])->toBe(['24','25','26']);
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('editClinical',$entry);
    $rows=$page->get('mountedActions.0.data.procedures');$rows[0]['source_confirmed']=true;
    $page->set('mountedActions.0.data.procedures',$rows)->callMountedAction()->assertHasNoTableActionErrors();
    expect($reader->query($this->patient->id)->count())->toBe(1)->and($this->visit->fresh()->getRawOriginal())->toBe($before);
    $confirmed=$reader->query($this->patient->id)->sole();
    expect(app(ClinicalRecordExport::class)->document($this->patient,$confirmed->entry_key,'ka')['visits'][0]['procedures'][0]['procedure'])->toBe('ენდოდონტია');
    $this->visit->update(['cancelled_at'=>now()]);
    expect($reader->details($reader->query($this->patient->id)->sole())['procedures'][0]['source_changed'])->toBeTrue();
});
test('both patient groups auto project infer confirm and correct without financial mutation',function(bool $partner){
    if($partner)$this->patient->update(['patient_group_id'=>PatientGroup::israelPartnerId()]);
    $reader=app(ClinicalHistoryReader::class);$entry=$reader->query($this->patient->id)->sole();
    expect($entry->entry_key)->toBe('visit-'.$this->visit->id)->and($reader->details($entry)['procedures'][0]['inferred'])->toBeTrue();
    expect(fn()=>app(ClinicalRecordExport::class)->document($this->patient,$entry->entry_key,'ka'))->toThrow(\Illuminate\Validation\ValidationException::class);
    $tables=['visits','visit_treatment_cases','patients','payments','salary_settlements','payroll_entries','finance_transactions','cashbox_transactions','lab_cases','lab_main_works'];
    $snapshot=fn()=>collect($tables)->mapWithKeys(fn($t)=>[$t=>DB::table($t)->orderBy('id')->get()->toJson()])->all();$before=$snapshot();
    $profile=Livewire::test(ClinicalHistoryRelationManager::class,['ownerRecord'=>$this->patient,'pageClass'=>ViewPatient::class])->assertCountTableRecords(1)->assertDontSeeHtml('class="clinical-odontogram"');
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('editClinical',$entry);
    $page->callMountedAction()->assertHasTableActionErrors();
    $rows=$page->get('mountedActions.0.data.procedures');$rows[0]['source_confirmed']=true;$rows[0]['type']='restoration';
    $page->set('mountedActions.0.data.procedures',$rows)->callMountedAction()->assertHasNoTableActionErrors();
    expect($reader->query($this->patient->id)->count())->toBe(1)->and(ClinicalRecord::count())->toBe(1)->and($snapshot())->toBe($before);
    $record=ClinicalRecord::sole();expect($record->audits()->count())->toBe(1)->and($record->procedures()->sole()->details['source_snapshot']['classification_inferred'])->toBeTrue();
    $entry=$reader->query($this->patient->id)->sole();
    expect(app(ClinicalRecordExport::class)->document($this->patient,$entry->entry_key,'ka')['visits'][0]['procedures'][0]['procedure'])->toBe(__('clinical.procedures.restoration'));
    $export=app(ClinicalRecordExport::class);$context=$export->context($this->patient,$entry->entry_key);
    foreach(['ka','en'] as $language){
        $input=['fingerprint'=>$context['fingerprint'],'confirmed'=>true,'patient_name'=>'Synthetic Therapy','doctor_name'=>'Synthetic Therapist','translations'=>[]];
        $pdf=app(\App\Services\ClinicalHistoryExportService::class)->render($export->document($this->patient,$entry->entry_key,$language,$input));
        file_put_contents(storage_path('framework/testing/clinical-history/therapy-confirmed-'.$language.'.pdf'),$pdf->getContent());
    }
    $this->item->update(['custom_service_name'=>'36']);
    expect($reader->details($entry)['procedures'][0]['source_changed'])->toBeTrue();
    expect(fn()=>app(ClinicalRecordExport::class)->document($this->patient,$entry->entry_key,'ka'))->toThrow(\Illuminate\Validation\ValidationException::class);
    DB::table('visit_treatment_cases')->where('id',$this->item->id)->delete();
    expect($record->fresh()->audits()->count())->toBe(1)->and($reader->details($entry)['procedures'][0]['source_changed'])->toBeTrue();
})->with([false,true]);

test('empty patient history adds a locked patient record and immediately refreshes for both groups',function(bool $partner){
    if($partner)$this->patient->update(['patient_group_id'=>PatientGroup::israelPartnerId()]);
    $this->visit->update(['cancelled_at'=>now()]);
    $page=Livewire::test(ClinicalHistoryRelationManager::class,['ownerRecord'=>$this->patient,'pageClass'=>ViewPatient::class])
        ->assertCountTableRecords(0)->mountTableAction('addClinical');
    $instance=$page->instance();$field=$instance->getSchema($instance->getMountedActionSchemaName())->getFlatFields()['patient_id'];
    expect($field->isDisabled())->toBeTrue()->and((int)$page->get('mountedActions.0.data.patient_id'))->toBe($this->patient->id);
    $page->fillForm(['doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),'procedures'=>[['direction'=>'therapy','type'=>'check']]])
        ->callMountedAction()->assertHasNoTableActionErrors()->assertCountTableRecords(1);
    expect(ClinicalRecord::sole()->patient_id)->toBe($this->patient->id);
})->with([false,true]);
