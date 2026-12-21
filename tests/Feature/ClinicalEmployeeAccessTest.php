<?php
use App\Models\{User,Doctor,Employee,EmployeePosition,Patient,PatientGroup,ClinicalRecord};
use App\Services\{ClinicalAccountManager,ClinicalRecordWriter,ClinicalHistoryReader};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Gate,Hash};
use Illuminate\Support\Str;
uses(RefreshDatabase::class);
beforeEach(function(){ $this->owner=User::factory()->create(['role'=>'owner']);$this->actingAs($this->owner);$this->doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','is_active'=>true]);$this->israel=Patient::create(['first_name'=>'Allowed','last_name'=>'Patient','patient_group_id'=>PatientGroup::israelPartnerId()]);$this->clinic=Patient::create(['first_name'=>'Forbidden','last_name'=>'Patient','patient_group_id'=>PatientGroup::clinicId()]); });
test('owner manages linked doctor and assistant accounts without role replacement or password loss',function($assistant){
 $person=$assistant?Employee::create(['first_name'=>'Synthetic','last_name'=>'Assistant','is_active'=>true,'position_id'=>EmployeePosition::firstOrCreate(['name'=>'assistant'],['is_active'=>true,'is_technician'=>false])->id]):$this->doctor;
 $s=app(ClinicalAccountManager::class);$u=$s->save($person,['email'=>'clinical@example.test','password'=>'SyntheticPassword42','enabled'=>true]);
 expect($u->hasClinicalAccess())->toBeTrue()->and(Hash::check('SyntheticPassword42',$u->password))->toBeTrue();$hash=$u->password;$version=$u->clinicalAccess->session_version;
 auth()->logout();expect(auth()->attempt(['email'=>'clinical@example.test','password'=>'SyntheticPassword42']))->toBeTrue();
 $response=app(\App\Http\Responses\LoginResponse::class)->toResponse(request());expect($response->getTargetUrl())->toContain('partner-patients')->and(session('clinical_session_version'))->toBe($version);
 $this->actingAs($this->owner);
 $s->save($person,['email'=>'changed@example.test','password'=>'','enabled'=>true]);expect($u->fresh()->password)->toBe($hash);
 $s->save($person,['email'=>'changed@example.test','password'=>'NewSyntheticPassword43','enabled'=>false]);expect($u->fresh()->hasClinicalAccess())->toBeFalse()->and($u->fresh()->clinicalAccess->session_version)->toBeGreaterThan($version);
 expect(fn()=>$s->save(Doctor::create(['first_name'=>'Other','last_name'=>'Doctor']),['email'=>'changed@example.test','password'=>'SyntheticPassword42','enabled'=>true]))->toThrow(\Illuminate\Validation\ValidationException::class);
})->with([false,true]);
test('restricted clinical user sees Israeli data and edits only own records with no financial gates',function($assistant){
 $other=app(ClinicalRecordWriter::class)->save(['patient_id'=>$this->israel->id,'doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>'therapy','type'=>'check']]]);
 $person=$assistant?Employee::create(['first_name'=>'Synthetic','last_name'=>'Assistant','is_active'=>true,'position_id'=>EmployeePosition::firstOrCreate(['name'=>'assistant'],['is_active'=>true,'is_technician'=>false])->id]):$this->doctor;
 $u=app(ClinicalAccountManager::class)->save($person,['email'=>'doctor@example.test','password'=>'SyntheticPassword42','enabled'=>true]);$this->actingAs($u)->withSession(['clinical_session_version'=>$u->clinicalAccess->session_version]);
 expect(Patient::pluck('id')->all())->toBe([$this->israel->id]);
 $record=app(ClinicalRecordWriter::class)->save(['patient_id'=>$this->israel->id,'doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'notes'=>'Own record','procedures'=>[['direction'=>'surgery','type'=>'check']]]);
 expect($record->created_by)->toBe($u->id)->and(Gate::allows('update',$record))->toBeTrue()->and(Gate::allows('update',$other))->toBeFalse()->and(Gate::allows('audit',$record))->toBeFalse()->and(Gate::allows('delete',$record))->toBeFalse();
 $form=app(ClinicalRecordWriter::class)->formData($record);$form['notes']='Own correction';app(ClinicalRecordWriter::class)->save($form,$record->id);
 $this->get('/partner-patients')->assertOk();$this->get('/clinical-history')->assertOk();$this->get('/patients/'.$this->clinic->id)->assertNotFound();
 foreach(['/finance','/cashbox','/doctors','/employees','/users','/patients','/visits','/patients/'.$this->israel->id.'/edit'] as $url)$this->get($url)->assertForbidden();
 $profile=$this->get(\App\Filament\Resources\Patients\PatientResource::getUrl('view',['record'=>$this->israel]))->assertOk();foreach(['ფინანსური შეჯამება','+ გადახდა','Merge patient','remaining_amount','salary','paid_amount'] as $s)$profile->assertDontSee($s,false);
 $this->get('/patients/'.$this->israel->id.'/clinical-history/pdf?language=ka')->assertHeader('Content-Type','application/pdf');
 $entry=app(ClinicalHistoryReader::class)->query($this->israel->id)->where('source_id',$record->id)->where('source','clinical')->first();
 \Livewire\Livewire::test(\App\Filament\Pages\ClinicalHistory::class)->callTableAction('editClinical',$entry,data:[...app(ClinicalRecordWriter::class)->formData($record->fresh()),'notes'=>'UI own correction'])->assertHasNoTableActionErrors();
 $this->actingAs($this->owner);app(ClinicalAccountManager::class)->save($person,['enabled'=>false,'email'=>'doctor@example.test','password'=>'']);
 $this->actingAs($u->fresh())->get('/clinical-history')->assertForbidden();
})->with([false,true]);
test('full patient modal history enforces patient groups and disabled clinical access', function () {
    $user = app(ClinicalAccountManager::class)->save($this->doctor,['enabled'=>true,'email'=>'full-history@example.test','password'=>'SyntheticPassword42']);
    $this->actingAs($user);
    $service = app(\App\Services\ClinicalFullHistory::class);
    expect($service->visits($this->israel))->toBe([]);
    expect(fn () => $service->visits($this->clinic))->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
    $this->actingAs($this->owner);
    app(ClinicalAccountManager::class)->save($this->doctor,['enabled'=>false,'email'=>'full-history@example.test','password'=>'']);
    $this->actingAs($user->fresh());
    expect(fn () => $service->visits($this->israel))->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
});

test('existing ERP employee role is never silently converted',function(){
 $existing=User::factory()->create(['role'=>'administrator']);$e=Employee::create(['first_name'=>'Existing','last_name'=>'Assistant','user_id'=>$existing->id,'position_id'=>EmployeePosition::firstOrCreate(['name'=>'assistant'],['is_active'=>true,'is_technician'=>false])->id]);
 expect(fn()=>app(ClinicalAccountManager::class)->save($e,['enabled'=>true,'email'=>'new@example.test','password'=>'SyntheticPassword42']))->toThrow(\Illuminate\Validation\ValidationException::class);expect($existing->fresh()->role)->toBe('administrator');
});
test('clinical laboratory discovery and forged linking never expose Clinic jobs',function(){
 $works=[];foreach([$this->clinic,$this->israel] as $p){$case=\App\Models\LabCase::create(['patient_id'=>$p->id,'doctor_id'=>$this->doctor->id,'status'=>'completed','source'=>$p->isIsraelPartner()?'israeli':'clinic','case_date'=>today()]);$works[]=$case->mainWorks()->create(['material'=>'zircon','quantity'=>2]);}
 $u=app(ClinicalAccountManager::class)->save($this->doctor,['enabled'=>true,'email'=>'lab-clinical@example.test','password'=>'SyntheticPassword42']);$this->actingAs($u);
 $jobs=app(\App\Services\ClinicalLaboratory::class)->discover($this->doctor->id,$this->israel->id,null,true);expect(array_keys($jobs))->toBe([$works[1]->id]);
 expect(fn()=>app(ClinicalRecordWriter::class)->save(['patient_id'=>$this->israel->id,'doctor_id'=>$this->doctor->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[['direction'=>'orthopedics','type'=>'zirconia','quantity'=>2,'lab_links'=>[['lab_main_work_id'=>$works[0]->id,'quantity'=>2,'material'=>'Zirconia','identity_confirmed'=>true,'confirmed'=>true]]]]]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});
test('disabled-by-default accounts and stale sessions cannot regain access after reenabling',function(){
 $s=app(ClinicalAccountManager::class);$u=$s->save($this->doctor,['enabled'=>false,'email'=>'disabled@example.test','password'=>'SyntheticPassword42']);expect($u->hasClinicalAccess())->toBeFalse()->and($u->canAccessPanel(\Filament\Facades\Filament::getCurrentOrDefaultPanel()))->toBeFalse();
 $u=$s->save($this->doctor,['enabled'=>true,'email'=>'disabled@example.test','password'=>'']);$old=$u->clinicalAccess->session_version;
 $s->save($this->doctor,['enabled'=>false,'email'=>'disabled@example.test','password'=>'']);$s->save($this->doctor,['enabled'=>true,'email'=>'disabled@example.test','password'=>'']);
 $this->actingAs($u->fresh())->withSession(['clinical_session_version'=>$old])->get('/clinical-history')->assertForbidden();
});
test('clinical self profile cannot change employee author identity or Owner-managed email',function(){
 $u=app(ClinicalAccountManager::class)->save($this->doctor,['enabled'=>true,'email'=>'identity@example.test','password'=>'SyntheticPassword42']);$this->actingAs($u);
 \Livewire\Livewire::test(\Filament\Auth\Pages\EditProfile::class)->fillForm(['name'=>'Spoofed Owner','email'=>'changed@example.test'])->call('save');
 expect($u->fresh()->name)->toBe($this->doctor->full_name)->and($u->fresh()->email)->toBe('identity@example.test');
});
