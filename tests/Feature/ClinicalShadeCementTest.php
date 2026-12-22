<?php

use App\Filament\Pages\ClinicalHistory;
use App\Models\{User,Patient,Doctor};
use App\Services\{ClinicalRecordWriter,ClinicalRecordExport,ClinicalPatientExport,ClinicalHistoryReader,ClinicalHistoryExportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{File,Http};
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

test('orthopedic shade and cement persist independently edit and render bilingual individual and full PDFs', function (string $language) {
    Http::preventStrayRequests();app()->setLocale($language);
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Patient']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $writer=app(ClinicalRecordWriter::class);
    $record=$writer->save(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),
        'procedures'=>[['direction'=>'orthopedics','type'=>'zirconia','quantity'=>2,'teeth'=>['11','21'],'shade'=>'A2','cement'=>'Fuji','notes'=>'Clinical note'],
            ['direction'=>'orthopedics','type'=>'temporary_crown','quantity'=>1,'shade'=>'B1','cement'=>'TempBond'],
            ['direction'=>'surgery','type'=>'check','shade'=>'Ignored','cement'=>'Ignored']]]);
    expect($record->procedures[0]->details['shade'])->toBe('A2')->and($record->procedures[1]->details['cement'])->toBe('TempBond')
        ->and($record->procedures[2]->details)->not->toHaveKey('shade');
    $data=$writer->formData($record);$data['procedures'][0]['cement']='Fuji Plus';
    $writer->save($data,$record->id);
    $record->refresh();expect($record->procedures[0]->details['cement'])->toBe('Fuji Plus')
        ->and($record->procedures[1]->details['shade'])->toBe('B1')->and($record->procedures[0]->details['notes'])->toBe('Clinical note')
        ->and($record->audits()->count())->toBe(2);
    $key=app(ClinicalHistoryReader::class)->query($patient->id)->sole()->entry_key;
    $export=app(ClinicalRecordExport::class);$context=$export->context($patient,$key);
    $input=['confirmed'=>true,'fingerprint'=>$context['fingerprint'],'patient_name'=>'Synthetic Patient','doctor_name'=>'Synthetic Doctor'];
    $single=$export->document($patient,$key,$language,$input);
    $full=app(ClinicalHistoryExportService::class)->document($patient,['language'=>$language]);
    if($language==='en'){
        $service=app(ClinicalPatientExport::class);$c=$service->context($patient);
        $full=$service->document($patient,['confirmed'=>true,'fingerprint'=>$c['fingerprint'],'patient_name'=>'Synthetic Patient','doctor_names'=>[$doctor->id=>'Synthetic Doctor']]);
    }
    foreach([$single,$full] as $document){
        $details=$document['visits'][0]['procedures'][0]['display_details'];
        expect($details)->toContain(__('clinical.shade',[],$language).': A2',__('clinical.cement',[],$language).': Fuji Plus');
        expect($document['visits'][0]['procedures'][2]['display_details'])->not->toContain(__('clinical.shade',[],$language).': Ignored');
        $pdf=app(ClinicalHistoryExportService::class)->render($document);expect($pdf->getContent())->toStartWith('%PDF');
    }
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id]);
    $instance=$page->instance();$field=$instance->getSchema($instance->getMountedActionSchemaName())->getFlatFields()['procedures'];
    view()->share('errors',new \Illuminate\Support\ViewErrorBag);
    $dir=storage_path('framework/testing/clinical-shade-cement');File::ensureDirectoryExists($dir);
    File::put($dir.'/fixture.json',json_encode(['html'=>$field->toHtml()],JSON_THROW_ON_ERROR));
    $process=new Process(['node',base_path('tests/Support/clinical-shade-cement.cjs')],base_path(),timeout:45);$process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
})->with(['ka','en']);

test('orthopedic historical notes are not inferred and cement product names stay literal in English', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Synthetic','last_name'=>'Patient']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $writer=app(ClinicalRecordWriter::class);
    $record=$writer->save(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),
        'procedures'=>[['direction'=>'orthopedics','type'=>'zirconia','quantity'=>1,'notes'=>'Shade A2, Cement Fuji'],
            ['direction'=>'orthopedics','type'=>'temporary_crown','quantity'=>1,'cement'=>'Fuji პროდუქტი']]]);
    expect($record->procedures[0]->details)->not->toHaveKey('shade')->not->toHaveKey('cement');
    $key=app(ClinicalHistoryReader::class)->query($patient->id)->sole()->entry_key;
    $export=app(ClinicalRecordExport::class);$c=$export->context($patient,$key);
    $doc=$export->document($patient,$key,'en',['confirmed'=>true,'fingerprint'=>$c['fingerprint'],'patient_name'=>'Synthetic Patient','doctor_name'=>'Synthetic Doctor']);
    expect($doc['visits'][0]['procedures'][1]['display_details'])->toContain('Cement: Fuji პროდუქტი');
});
