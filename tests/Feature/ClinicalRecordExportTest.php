<?php
use App\Models\{Patient,Doctor,User,ClinicalRecord,PatientGroup};
use App\Services\{ClinicalRecordWriter,ClinicalHistoryReader,ClinicalRecordExport};
use App\Filament\Pages\ClinicalHistory;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Livewire\Livewire;
uses(RefreshDatabase::class);
beforeEach(function () {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $this->patient=Patient::create(['first_name'=>'დემო','last_name'=>'პაციენტი']);
    $this->doctor=Doctor::create(['first_name'=>'დემო','last_name'=>'ექიმი']);
    $this->record=app(ClinicalRecordWriter::class)->save(['patient_id'=>$this->patient->id,'doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),
        'request_key'=>(string)Str::uuid(),'notes'=>'კლინიკური შენიშვნა','recommendations'=>'განმეორებითი ვიზიტი','procedures'=>[
            ['direction'=>'surgery','type'=>'extraction','teeth'=>['14','16'],'notes'=>'პროცედურის შენიშვნა'],
            ['direction'=>'orthopedics','type'=>'permanent_fixation','jaw'=>'upper','quantity'=>2,'material'=>'ცირკონი'],
        ]]);
    $this->entry=app(ClinicalHistoryReader::class)->query($this->patient->id)->firstOrFail();
    $this->url=fn($language)=>route('patients.clinical-record.pdf',[$this->patient,$this->entry->entry_key,$language]);
});
function confirmedClinicalEnglish($test): array {
    $context=app(ClinicalRecordExport::class)->context($test->patient,$test->entry->entry_key);
    $map=['კლინიკური შენიშვნა'=>'Clinical note','განმეორებითი ვიზიტი'=>'Repeat visit','პროცედურის შენიშვნა'=>'Procedure note'];
    return ['fingerprint'=>$context['fingerprint'],'patient_name'=>'Demo Patient','doctor_name'=>'Demo Doctor','confirmed'=>1,
        'translations'=>collect($context['texts'])->mapWithKeys(fn($source,$id)=>[$id=>$map[$source]])->all()];
}
test('shared modal offers both record scoped PDFs in both patient groups',function(bool $partner){
    if($partner)$this->patient->update(['patient_group_id'=>PatientGroup::israelPartnerId()]);
    foreach([Livewire::test(ClinicalHistory::class),Livewire::test(ClinicalHistoryRelationManager::class,['ownerRecord'=>$this->patient,'pageClass'=>ViewPatient::class])] as $page){
        $page->mountTableAction('viewClinical',$this->entry);
        $actions=$page->instance()->getMountedAction()->getExtraModalFooterActions();
        expect($actions['recordPdfKa']->getUrl())->toBe(($this->url)('ka'))->and($actions['recordPdfEn']->getUrl())->toBe(($this->url)('en'));
    }
    $this->get(($this->url)('ka'))->assertOk()->assertHeader('Content-Type','application/pdf');
    $this->get(($this->url)('en'))->assertOk()->assertSee('English')->assertSee('კლინიკური შენიშვნა');
    $this->post(($this->url)('en'),confirmedClinicalEnglish($this))->assertOk()->assertHeader('Content-Type','application/pdf');
})->with([false,true]);
test('record export preserves source and clinical values and excludes other records finance and audit',function(){
    app(ClinicalRecordWriter::class)->save(['patient_id'=>$this->patient->id,'doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),
        'notes'=>'OTHER RECORD PRIVATE','procedures'=>[['direction'=>'therapy','type'=>'check']]]);
    $before=$this->record->fresh()->getRawOriginal();
    $service=app(ClinicalRecordExport::class);
    $ka=$service->document($this->patient,$this->entry->entry_key,'ka');
    $en=$service->document($this->patient,$this->entry->entry_key,'en',confirmedClinicalEnglish($this));
    expect($ka['visits'])->toHaveCount(1)->and($en['visits'])->toHaveCount(1)->and($ka['visits'][0]['notes'])->toBe('კლინიკური შენიშვნა')
        ->and($en['visits'][0]['notes'])->toBe('Clinical note')->and($en['visits'][0]['procedures'][0]['location'])->toBe('14, 16')
        ->and($en['visits'][0]['procedures'][1]['location'])->toBe('Upper jaw')->and($en['visits'][0]['procedures'][1]['quantity'])->toBe(2)
        ->and($en['visits'][0]['procedures'][1]['details'])->toContain('Construction / material: Zirconia');
    expect(json_encode($en))->not->toContain('OTHER RECORD PRIVATE','audits','lab_main_work_id','payments','created_by');
    expect($this->record->fresh()->getRawOriginal())->toBe($before);
    foreach(['ka','en'] as $language){
        $data=$language==='en'?confirmedClinicalEnglish($this):[];
        $pdf=app(\App\Services\ClinicalHistoryExportService::class)->render($service->document($this->patient,$this->entry->entry_key,$language,$data));
        file_put_contents(storage_path('framework/testing/clinical-history/record-export-'.$language.'.pdf'),$pdf->getContent());
    }
});
test('English preview requires translations confirmation Latin names and unchanged source',function(){
    $input=confirmedClinicalEnglish($this);
    $this->post(($this->url)('en'),[])->assertSessionHasErrors(['confirmed','patient_name','doctor_name']);
    $bad=$input;unset($bad['translations']);$this->post(($this->url)('en'),$bad)->assertSessionHasErrors();
    $bad=$input;$bad['patient_name']='დემო';$this->post(($this->url)('en'),$bad)->assertSessionHasErrors('patient_name');
    $form=app(ClinicalRecordWriter::class)->formData($this->record);$form['notes']='შეცვლილი ჩანაწერი';app(ClinicalRecordWriter::class)->save($form,$this->record->id);
    $this->post(($this->url)('en'),$input)->assertSessionHasErrors();
});
test('record routes enforce owner access and patient scope',function(){
    $other=Patient::create(['first_name'=>'Other','last_name'=>'Patient']);
    $this->get(route('patients.clinical-record.pdf',[$other,$this->entry->entry_key,'ka']))->assertNotFound();
    foreach(['assistant','administrator','lab_technician'] as $role){
        $this->actingAs(User::factory()->create(['role'=>$role]));
        $this->get(($this->url)('ka'))->assertForbidden();$this->get(($this->url)('en'))->assertForbidden();$this->post(($this->url)('en'),[])->assertForbidden();
    }
});

test('clinical PDFs use verified clinic contacts labeled identities and a birth date or dash',function($birthDate){
    $this->patient->update(['birth_date'=>$birthDate]);
    $captured=[];\Illuminate\Support\Facades\View::composer('exports.clinical-history',function($view)use(&$captured){$captured=$view->getData();});
    foreach(['ka','en'] as $language){
        $data=app(ClinicalRecordExport::class)->document($this->patient,$this->entry->entry_key,$language,$language==='en'?confirmedClinicalEnglish($this):[]);
        $response=app(\App\Services\ClinicalHistoryExportService::class)->render($data);
        expect($response->getContent())->toStartWith('%PDF-')->and($captured['labels']['clinic_identity'])->toBe('Renome Stomatology')
            ->and($captured['clinic']['address'])->toBe(\App\Support\TreatmentPlanDocument::labels($language)['address'])
            ->and($captured['clinic']['telephone'])->toBe('+995 599 000 359');
        $html=view('exports.clinical-history',$captured)->render();
        expect($html)->toContain('Renome Stomatology',$captured['clinic']['address'],'+995 599 000 359',($birthDate?'03.02.1990':'—'))
            ->not->toContain('RenoMe Dental Clinic');
        foreach(['patient','birth_date','history_number','pdf_doctor','pdf_date','address','telephone'] as $label)expect($html)->toContain($data['labels'][$label].':</strong>');
        if($language==='en')expect($html)->toContain('Doctor:</strong> Demo Doctor<br>','Date:</strong> '.today()->format('d.m.Y'));
        file_put_contents(storage_path('framework/testing/clinical-history/refined-record-'.$language.'.pdf'),$response->getContent());
    }
})->with([null,'1990-02-03']);
