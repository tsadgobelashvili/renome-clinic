<?php
use App\Models\{Patient,Doctor,User,PatientGroup};
use App\Services\{ClinicalRecordWriter,ClinicalPatientExport,ClinicalCorrectionPresentation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
uses(RefreshDatabase::class);
test('Latin names export directly and confirmed suggestions persist with one doctor input',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'john','last_name'=>'McDonald']);$d=Doctor::create(['first_name'=>'დემო','last_name'=>'ექიმი','first_name_en'=>'Saved','last_name_en'=>'Doctor']);
    $writer=app(ClinicalRecordWriter::class);$records=[];
    foreach(['surgery','therapy'] as $direction)$records[]=$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>$direction,'type'=>'check']]]);
    $entry=app(\App\Services\ClinicalHistoryReader::class)->query($p->id)->first();$recordUrl=route('patients.clinical-record.pdf',[$p,$entry->entry_key,'en']);
    expect(app(\App\Services\ClinicalRecordExport::class)->context($p,$entry->entry_key)['patientName'])->toBe('john McDonald');
    $this->get($recordUrl)->assertHeader('Content-Type','application/pdf');
    $fullUrl=route('patients.clinical-history.pdf',['patient'=>$p,'language'=>'en']);$this->get($fullUrl)->assertHeader('Content-Type','application/pdf');
    $d->update(['first_name_en'=>null,'last_name_en'=>null]);
    $preview=$this->get($fullUrl)->assertOk();expect(substr_count($preview->getContent(),'name="doctor_names['))->toBe(1);expect($preview->getContent())->not->toContain('<details','data-clinical-details-table');
    $context=app(ClinicalPatientExport::class)->context($p);expect($context['doctors'][$d->id]['name'])->not->toBe('');
    $this->post($fullUrl,['fingerprint'=>$context['fingerprint'],'confirmed'=>1,'patient_name'=>'john McDonald','doctor_names'=>[$d->id=>'Confirmed Doctor']])->assertHeader('Content-Type','application/pdf');
    expect($d->fresh()->first_name_en)->toBe('Confirmed');$this->get($fullUrl)->assertHeader('Content-Type','application/pdf');$this->get($recordUrl)->assertHeader('Content-Type','application/pdf');
});
test('full patient clinical PDFs preserve scope and require confirmed English for both groups',function($partner){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Patient','patient_group_id'=>$partner?PatientGroup::israelPartnerId():PatientGroup::clinicId()]);
    $d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','specialties'=>['therapy']]);
    foreach(['surgery','orthopedics','therapy'] as $direction)app(ClinicalRecordWriter::class)->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>$direction,'type'=>$direction==='orthopedics'?'zirconia':'check',...($direction==='orthopedics'?['quantity'=>24]:[])]],'notes'=>'Clinical '.$direction]);
    $visit=\App\Models\Visit::create(['patient_id'=>$p->id,'doctor_id'=>$d->id,'visit_type'=>'treatment','visit_date'=>today()->toDateString(),'total_price'=>9876,'currency'=>'GEL']);
    $visit->treatmentCaseItems()->create(['custom_service_name'=>'Root canal treatment','quantity'=>1,'teeth'=>'14','unit_price'=>9876]);
    $url=route('patients.clinical-history.pdf',['patient'=>$p,'language'=>'en']);
    $this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf');
    $service=app(ClinicalPatientExport::class);$c=$service->context($p);$input=['fingerprint'=>$c['fingerprint'],'confirmed'=>1,'patient_name'=>'Synthetic Patient','doctor_names'=>array_fill_keys(array_keys($c['contexts']),'Synthetic Doctor')];
    $doc=$service->document($p,$input);expect($doc['visits'])->toHaveCount(4);
    expect(json_encode($doc))->not->toContain('payments','salary','audits','lab_main_work_id','unit_price');
    $this->post($url,$input)->assertOk()->assertHeader('Content-Type','application/pdf');
    $this->get(route('patients.clinical-history.pdf',['patient'=>$p,'language'=>'ka']))->assertOk()->assertHeader('Content-Type','application/pdf');
    $input['fingerprint']=$service->context($p)['fingerprint'];unset($input['confirmed']);$this->post($url,$input)->assertSessionHasErrors('confirmed');
    $this->actingAs(User::factory()->create(['role'=>'assistant']));$this->get($url)->assertForbidden();
})->with([false,true]);
test('correction display excludes creation and technical changes and shows only readable clinical differences',function(){
    $service=app(ClinicalCorrectionPresentation::class);$base=['notes'=>'ძველი შენიშვნა','version'=>1,'request_key'=>'SECRET-ID'];
    $created=['action'=>'created','before'=>null,'after'=>$base,'actor'=>'Owner','date'=>'15.12.2026 12:00'];
    expect($service->present([$created]))->toBe([]);
    $updated=['action'=>'updated','before'=>$base,'after'=>[...$base,'notes'=>'ახალი შენიშვნა','version'=>2],'actor'=>'Owner','date'=>'15.12.2026 13:00'];
    $rows=$service->present([$created,$updated]);expect($rows)->toHaveCount(1)->and($rows[0]['changes'])->toBe([['field'=>'კლინიკური შენიშვნები','before'=>'ძველი შენიშვნა','after'=>'ახალი შენიშვნა']]);
    $html=view('filament.clinical.audit',['audits'=>[$created,$updated]])->render();expect($html)->toContain('ძველი შენიშვნა','ახალი შენიშვნა')->not->toContain('SECRET-ID','request_key','version','<pre');
});
