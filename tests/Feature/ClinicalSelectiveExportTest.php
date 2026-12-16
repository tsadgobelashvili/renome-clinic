<?php
use App\Models\{User,Doctor,Employee,EmployeePosition,Patient,PatientGroup,Visit};
use App\Services\{ClinicalAccountManager,ClinicalRecordWriter,ClinicalExportSelection,ClinicalPatientExport,ClinicalHistoryExportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
uses(RefreshDatabase::class);
test('selected clinical history export validates patient ownership and supports every authorized role',function($role){
 $owner=User::factory()->create(['role'=>'owner']);$this->actingAs($owner);
 $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Selection','patient_group_id'=>PatientGroup::israelPartnerId()]);$other=Patient::create(['first_name'=>'Other','last_name'=>'Patient']);
 $d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','is_active'=>true,'specialties'=>['therapy']]);
 $writer=app(ClinicalRecordWriter::class);
 foreach(['surgery','orthopedics','therapy'] as $i=>$direction)$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->subDays($i+1)->toDateString(),'request_key'=>(string)Str::uuid(),'notes'=>'Selected note '.$i,'procedures'=>[['direction'=>$direction,'type'=>$direction==='orthopedics'?'zirconia':'check',...($direction==='orthopedics'?['quantity'=>4]:[])]]]);
 $v=Visit::create(['patient_id'=>$p->id,'doctor_id'=>$d->id,'visit_date'=>today(),'visit_type'=>'treatment','total_price'=>9999,'currency'=>'GEL']);$v->treatmentCaseItems()->create(['custom_service_name'=>'Root canal treatment','teeth'=>'14','quantity'=>1,'unit_price'=>9999]);
 $foreign=$writer->save(['patient_id'=>$other->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>'surgery','type'=>'check']]]);
 if($role!=='owner'){$person=$role==='doctor'?$d:Employee::create(['first_name'=>'Synthetic','last_name'=>'Assistant','is_active'=>true,'position_id'=>EmployeePosition::firstOrCreate(['name'=>'assistant'],['is_technician'=>false,'is_active'=>true])->id]);$u=app(ClinicalAccountManager::class)->save($person,['enabled'=>true,'email'=>$role.'@select.test','password'=>'SyntheticPassword42']);$this->actingAs($u)->withSession(['clinical_session_version'=>$u->clinicalAccess->session_version]);}
 $selector=app(ClinicalExportSelection::class);$all=$selector->entries($p)->pluck('entry_key')->all();expect($all)->toHaveCount(4);$choices=[[$all[0]],[$all[0],$all[2]],$all];
 foreach($choices as $keys){$ka=app(ClinicalHistoryExportService::class)->document($p,['record_keys'=>$keys]);expect($ka['visits'])->toHaveCount(count($keys));$service=app(ClinicalPatientExport::class);$c=$service->context($p,$keys);$input=['record_keys'=>$keys,'fingerprint'=>$c['fingerprint'],'confirmed'=>true,'patient_name'=>$c['patientName'],'doctor_names'=>array_map(fn($d)=>$d['name'],$c['doctors'])];$en=$service->document($p,$input);expect($en['visits'])->toHaveCount(count($keys));expect(json_encode($en))->not->toContain('9999','unit_price','payments','salary','audits');foreach(['ka','en'] as $lang)$this->get(route('patients.clinical-history.pdf',['patient'=>$p,'language'=>$lang,'record_keys'=>$keys]))->assertOk()->assertHeader('Content-Type','application/pdf');}
 expect(fn()=>$selector->entries($p,[]))->toThrow(\Illuminate\Validation\ValidationException::class);
 expect(fn()=>$selector->entries($p,['clinical-'.$foreign->id]))->toThrow(\Illuminate\Validation\ValidationException::class);
 expect(fn()=>$selector->entries($p,[$all[0],$all[0]]))->toThrow(\Illuminate\Validation\ValidationException::class);
 foreach(['ka','en'] as $language){
  $url=route('patients.clinical-history.pdf',['patient'=>$p,'language'=>$language]);
  $this->postJson($url,['record_keys'=>[]])->assertUnprocessable()->assertJsonValidationErrors('record_keys');
  $this->postJson($url,['record_keys'=>['clinical-'.$foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('record_keys');
  $ticket=(string)Str::uuid();$this->withSession(['clinical_export_selection.'.$ticket=>['patient_id'=>$other->id,'keys'=>[$all[0]]]])->get($url.'&selection='.$ticket)->assertUnprocessable();
 }
})->with(['owner','doctor','assistant']);
test('unselected inferred procedures and Georgian notes never block selected English exports',function(){
 $this->actingAs(User::factory()->create(['role'=>'owner']));$p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Scope']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','specialties'=>['therapy']]);
 $record=app(ClinicalRecordWriter::class)->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'notes'=>'Only selected English text','procedures'=>[['direction'=>'surgery','type'=>'check']]]);
 app(ClinicalRecordWriter::class)->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->subDay()->toDateString(),'request_key'=>(string)Str::uuid(),'notes'=>'გამოურჩეველი კლინიკური ჩანაწერი','procedures'=>[['direction'=>'therapy','type'=>'check']]]);
 $v=Visit::create(['patient_id'=>$p->id,'doctor_id'=>$d->id,'visit_date'=>today(),'visit_type'=>'treatment','total_price'=>9999,'currency'=>'GEL']);$v->treatmentCaseItems()->create(['custom_service_name'=>'14, 15','teeth'=>'14,15','quantity'=>2,'unit_price'=>9999]);
 $service=app(ClinicalPatientExport::class);expect(fn()=>$service->context($p))->toThrow(\Illuminate\Validation\ValidationException::class);
 $keys=['clinical-'.$record->id];$c=$service->context($p,$keys);expect($c['ready'])->toBeTrue()->and($c['texts'])->toBe([]);$this->get(route('patients.clinical-history.pdf',['patient'=>$p,'language'=>'en','record_keys'=>$keys]))->assertHeader('Content-Type','application/pdf');
});

test('selected translation preview retains selection and rejects changing its confirmed record scope',function(){
 $this->actingAs(User::factory()->create(['role'=>'owner']));$p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Translation']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
 $writer=app(ClinicalRecordWriter::class);$records=[];
 foreach(['არჩეული კლინიკური შენიშვნა','გამოურჩეველი კლინიკური შენიშვნა'] as $note)$records[]=$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'notes'=>$note,'procedures'=>[['direction'=>'surgery','type'=>'check']]]);
 $keys=['clinical-'.$records[0]->id];$service=app(ClinicalPatientExport::class);$context=$service->context($p,$keys);
 expect($context['ready'])->toBeFalse()->and($context['texts'])->toHaveCount(1);
 $url=route('patients.clinical-history.pdf',['patient'=>$p,'language'=>'en']);
 $this->get($url.'&'.http_build_query(['record_keys'=>$keys]))->assertOk()->assertSee('name="record_keys[]"',false)->assertSee($records[0]->notes)->assertDontSee($records[1]->notes);
 $input=['record_keys'=>$keys,'fingerprint'=>$context['fingerprint'],'confirmed'=>true,'patient_name'=>$context['patientName'],'doctor_names'=>array_map(fn($doctor)=>$doctor['name'],$context['doctors']),'translations'=>array_fill_keys(array_keys($context['texts']),'Selected clinical note')];
 $this->post($url,$input)->assertOk()->assertHeader('Content-Type','application/pdf');
 $this->postJson($url,[...$input,'confirmed'=>false])->assertUnprocessable();
 $this->postJson($url,[...$input,'record_keys'=>['clinical-'.$records[1]->id]])->assertUnprocessable();
});
