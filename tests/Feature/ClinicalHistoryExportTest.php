<?php

use App\Models\{ClinicalRecord, ClinicalOption, Doctor, Patient, User, Visit, TreatmentCase, LabCase};
use App\Services\{ClinicalRecordWriter, ClinicalHistoryExportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);
beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');app()->setLocale('ka');
    $this->actingAs(User::factory()->create(['role'=>User::ROLE_OWNER,'name'=>'PRIVATE_ASSISTANT_ACCOUNT']));
    $this->patient=Patient::create(['first_name'=>'სინთეტიკური','last_name'=>'პაციენტი','first_name_latin'=>'Synthetic','last_name_latin'=>'Patient','birth_date'=>'1990-02-03']);
    $this->doctor=Doctor::create(['first_name'=>'სინთეტიკური','last_name'=>'ექიმი','first_name_en'=>'Synthetic','last_name_en'=>'Doctor','specialties'=>['therapy','surgery','orthopedics']]);
});

function clinicalExportFixture(Patient $patient, Doctor $doctor): array
{
    $case=LabCase::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'status'=>'completed','source'=>'clinic','case_date'=>'2026-12-01']);
    $work=$case->mainWorks()->create(['material'=>'zircon','quantity'=>28]);
    $manufacturer=ClinicalOption::create(['category'=>'manufacturer','name'=>'Example Implant System']);
    $write=fn ($date,$procedures,$notes=null) => app(ClinicalRecordWriter::class)->save(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'treatment_date'=>$date,'request_key'=>(string) Str::uuid(),'procedures'=>$procedures,'notes'=>$notes]);
    $record=$write('2026-12-11',[
        ['direction'=>'surgery','type'=>'extraction','teeth'=>['14','15']],
        ['direction'=>'surgery','type'=>'implantation','teeth'=>['14'],'manufacturer_id'=>$manufacturer->id,'diameter'=>4,'length'=>10,'implant_overrides'=>[['tooth'=>'14','length'=>12]]],
        ['direction'=>'orthopedics','type'=>'permanent_fixation','lab_links'=>[['lab_main_work_id'=>$work->id,'quantity'=>26,'material'=>'ცირკონი','jaw'=>'upper','confirmed'=>true]]],
    ],'კლინიკური კონტროლი ორ კვირაში.');
    $catalog=TreatmentCase::create(['name'=>'დაბჟენა','category'=>'therapy','is_active'=>true]);
    $visit=Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_type'=>'treatment','visit_date'=>'2026-12-10','total_price'=>9876.54,'currency'=>'GEL']);
    $item=$visit->treatmentCaseItems()->create(['treatment_case_id'=>$catalog->id,'quantity'=>2,'teeth'=>'24,25','unit_price'=>4938.27]);
    $write('2026-12-10',[['direction'=>'therapy','type'=>'filling','teeth'=>['24','25'],'source_visit_item_id'=>$item->id]]);
    $write('2026-11-10',[['direction'=>'surgery','type'=>'check']]);
    return [$record,$work,$visit,$write];
}

test('clinical export is bilingual chronological deduplicated and contains only clinical values', function () {
    [$record,$work,$visit]=clinicalExportFixture($this->patient,$this->doctor);
    $service=app(ClinicalHistoryExportService::class);$before=$work->fresh()->getRawOriginal();
    $ka=$service->document($this->patient);$en=$service->document($this->patient,['language'=>'en']);
    expect(array_column($ka['visits'],'date'))->toBe(['10.11.2026','10.12.2026','11.12.2026'])->and(count($en['visits']))->toBe(3)
        ->and($en['labels']['title'])->toBe('Clinical Treatment History')->and($en['patient']['name'])->toBe('Synthetic Patient')
        ->and($en['visits'][2]['doctor'])->toBe('Synthetic Doctor')->and($en['visits'][2]['procedures'][0]['procedure'])->toBe('Tooth extraction')
        ->and($en['visits'][2]['procedures'][2]['quantity'])->toBe(26)->and(implode(' ',$en['visits'][2]['procedures'][2]['details']))->toContain('Zirconia')
        ->and($en['visits'][2]['notes'])->toBe('კლინიკური კონტროლი ორ კვირაში.');
    $json=json_encode($en,JSON_UNESCAPED_UNICODE);
    foreach(['PRIVATE_ASSISTANT_ACCOUNT','9876.54','4938.27','source_quantity','lab_main_work_id','created_by','audits','payments','salary','patient_balance'] as $private) expect($json)->not->toContain($private);
    expect($work->fresh()->getRawOriginal())->toBe($before)->and($record->audits()->count())->toBe(1);
    $range=$service->document($this->patient,['language'=>'en','period'=>'range','from'=>'2026-12-11','until'=>'2026-12-11']);
    expect(count($range['visits']))->toBe(1)->and(app()->getLocale())->toBe('ka');
    $other=Patient::create(['first_name'=>'Other','last_name'=>'Patient']);
    expect($service->document($other)['visits'])->toBe([]);
    expect(fn () => $service->document($this->patient,['period'=>'range','from'=>'2026-12-12','until'=>'2026-12-01']))->toThrow(ValidationException::class);
});

test('clinical export authorization is temporarily owner only without expanding general export', function (string $role,bool $active,bool $allowed) {
    $this->actingAs(User::factory()->createQuietly(['role'=>$role,'is_active'=>$active]));
    expect(Gate::allows('exportClinicalHistory',$this->patient))->toBe($allowed);
    if (!$allowed) $this->get(route('patients.clinical-history.pdf',$this->patient))->assertForbidden();
    if ($role===User::ROLE_ASSISTANT) $this->get(route('patients.history.pdf',$this->patient))->assertForbidden();
})->with([['owner',true,true],['assistant',true,false],['administrator',true,false],['lab_technician',true,false],['owner',false,false],['assistant',false,false],['legacy',true,false]]);

test('clinical PDF route produces a private A4 attachment for both patient groups', function (bool $israeli) {
    if ($israeli) $this->patient->update(['patient_group_id'=>\App\Models\PatientGroup::israelPartnerId()]);
    clinicalExportFixture($this->patient,$this->doctor);
    $response=$this->get(route('patients.clinical-history.pdf',['patient'=>$this->patient,'language'=>'ka']));
    $response->assertOk()->assertHeader('Content-Type','application/pdf');
    expect($response->getContent())->toStartWith('%PDF-')->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $this->get(route('patients.clinical-history.pdf',['patient'=>$this->patient,'language'=>'xx']))->assertSessionHasErrors('language');
})->with([false,true]);

test('synthetic Georgian and English PDF samples include multiple pages and preserve all accounting sources', function () {
    [$record,$work,$visit,$write]=clinicalExportFixture($this->patient,$this->doctor);
    foreach(range(1,38) as $i) $write(today()->subDays(40+$i)->toDateString(),[['direction'=>$i%2 ? 'therapy':'surgery','type'=>'check','notes'=>'სინთეტიკური საკონტროლო ჩანაწერი.']], 'სინთეტიკური კლინიკური შენიშვნა.');
    $tables=['visits','visit_treatment_cases','payments','finance_transactions','cashbox_transactions','partner_patient_payments','partner_finance_transactions','lab_cases','lab_main_works','salary_settlements','payroll_entries'];
    $snapshot=fn () => collect($tables)->mapWithKeys(fn ($t)=>[$t=>DB::table($t)->orderBy('id')->get()->toJson()])->all();$before=$snapshot();
    \Illuminate\Support\Facades\File::ensureDirectoryExists(base_path('output/pdf'));
    foreach(['ka','en'] as $language) {
        $response=app(ClinicalHistoryExportService::class)->pdf($this->patient,['language'=>$language]);
        expect($response->getContent())->toStartWith('%PDF-');
        file_put_contents(base_path('output/pdf/clinical-history-synthetic-'.$language.'.pdf'),$response->getContent());
    }
    expect($snapshot())->toBe($before)->and($work->fresh()->quantity)->toBe(28)->and($record->audits()->count())->toBe(1);
});
