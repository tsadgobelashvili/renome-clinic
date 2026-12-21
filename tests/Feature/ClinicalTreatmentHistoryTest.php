<?php

use App\Filament\Pages\ClinicalHistory;
use App\Filament\Resources\Patients\Pages\ListPatients;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager;
use App\Filament\Resources\Patients\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\VisitsRelationManager;
use App\Models\ClinicalLabLink;
use App\Models\ClinicalOption;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\LabCase;
use App\Models\LabMainWork;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\User;
use App\Models\Visit;
use App\Services\ClinicalHistoryReader;
use App\Services\ClinicalLaboratory;
use App\Services\ClinicalRecordWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()->setLocale('ka');
    $this->travelTo('2026-12-09 12:00:00');
    Http::preventStrayRequests();
    $this->owner = User::factory()->create(['role' => User::ROLE_OWNER, 'locale' => 'ka']);
    $this->actingAs($this->owner);
    $this->patient = Patient::create(['first_name' => 'Clinical', 'last_name' => 'Patient']);
    $this->doctor = Doctor::create(['first_name' => 'Any', 'last_name' => 'Doctor', 'specialties' => ['therapy', 'surgery', 'orthopedics'], 'is_active' => true]);
    $this->manufacturer = ClinicalOption::create(['category' => 'manufacturer', 'name' => 'Test system', 'is_active' => true]);
    $this->graft = ClinicalOption::create(['category' => 'graft', 'name' => 'Test graft', 'is_active' => true]);
});

function clinicalInput(Patient $patient, Doctor $doctor, array $extra = []): array
{
    return [...['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'direction' => 'surgery', 'treatment_date' => '2026-12-09',
        'notes' => 'Clinical note', 'recommendations' => 'Follow-up', 'request_key' => (string) Str::uuid(),
        'procedures' => [['type' => 'extraction', 'teeth' => ['14', '16']]]], ...$extra];
}

function clinicalJob(Patient $patient, Doctor $doctor, string $status = 'completed'): LabMainWork
{
    $case = LabCase::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'case_date' => '2026-12-01', 'status' => $status,
        'source' => $patient->isIsraelPartner() ? 'israeli' : 'clinic']);
    return $case->mainWorks()->create(['material' => 'zircon', 'quantity' => 14]);
}

function clinicalFixation(Patient $patient, Doctor $doctor, LabMainWork $work, int $quantity = 12, string $type = 'permanent_fixation'): array
{
    return clinicalInput($patient, $doctor, ['direction' => 'orthopedics', 'procedures' => [['type' => $type, 'lab_links' => [[
        'lab_main_work_id' => $work->id, 'material' => 'ცირკონი', 'jaw' => 'upper', 'quantity' => $quantity, 'confirmed' => true, 'notes' => 'Adjusted clinically',
    ]]]]]);
}

test('individual procedure dates default preserve and determine history chronology and exports', function () {
    $writer = app(ClinicalRecordWriter::class);
    $record = $writer->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[
        ['type'=>'extraction','teeth'=>['14'],'treatment_date'=>'2026-12-02'],
        ['type'=>'extraction','teeth'=>['16']],
    ]]));
    expect($record->procedures()->orderBy('sort_order')->get()->pluck('details.treatment_date')->all())->toBe(['2026-12-02','2026-12-09']);
    $form = $writer->formData($record); $form['notes']='Corrected note'; $form['treatment_date']='2026-12-08';
    $record = $writer->save($form,$record->id);
    expect($writer->formData($record)['procedures'][0]['treatment_date'])->toBe('2026-12-02');
    $reader = app(ClinicalHistoryReader::class);
    expect($reader->query($this->patient->id)->orderBy('treatment_date')->get()->map(fn ($e)=>$e->treatment_date->toDateString())->all())->toBe(['2026-12-02','2026-12-09']);
    foreach (['ka','en'] as $language) {
        $document = app(\App\Services\ClinicalHistoryExportService::class)->document($this->patient,['language'=>$language,'period'=>'range','from'=>'2026-12-01','until'=>'2026-12-03']);
        expect($document['visits'])->toHaveCount(1)->and($document['visits'][0]['procedures'])->toHaveCount(1)
            ->and($document['visits'][0]['procedures'][0]['date'])->toBe('02.12.2026');
    }
});

test('legacy procedures fall back to parent date and future dates are rejected', function () {
    $writer=app(ClinicalRecordWriter::class); $record=$writer->save(clinicalInput($this->patient,$this->doctor));
    $p=$record->procedures()->first();$details=$p->details;unset($details['treatment_date']);$p->update(['details'=>$details]);
    expect($writer->formData($record)['procedures'][0]['treatment_date'])->toBe('2026-12-09');
    expect(fn ()=>$writer->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[['type'=>'extraction','teeth'=>['14'],'treatment_date'=>'2027-01-01']]])))->toThrow(ValidationException::class);
});

test('direction filter matches the procedures on each actual treatment date', function () {
    app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['direction' => 'surgery', 'type' => 'extraction', 'teeth' => ['14'], 'treatment_date' => '2026-12-02'],
        ['direction' => 'therapy', 'type' => 'check', 'treatment_date' => '2026-12-09'],
    ]]));
    $entries = app(ClinicalHistoryReader::class)->query()->orderBy('treatment_date')->get();
    Livewire::test(ClinicalHistory::class)->filterTable('direction', 'surgery')
        ->assertCanSeeTableRecords([$entries[0]])->assertCanNotSeeTableRecords([$entries[1]]);
    Livewire::test(ClinicalHistory::class)->filterTable('direction', 'therapy')
        ->assertCanSeeTableRecords([$entries[1]])->assertCanNotSeeTableRecords([$entries[0]]);
});

test('doctor laboratory discovery keeps newest order and the selected doctor during name search', function (string $status) {
    $other=Patient::create(['first_name'=>'Alternative','last_name'=>'Spelling']);
    $direct=clinicalJob($this->patient,$this->doctor,$status);$alternative=clinicalJob($other,$this->doctor,$status);
    $direct->labCase->update(['case_date'=>'2020-01-01']);
    $doctor=Doctor::create(['first_name'=>'Other','last_name'=>'Practitioner']);$elsewhere=clinicalJob($other,$doctor);
    $lab=app(ClinicalLaboratory::class);
    expect(array_keys($lab->discover($this->doctor->id,$this->patient->id)))->toBe([$direct->id]);
    expect(array_keys($lab->discover($doctor->id,$this->patient->id)))->toBe([]);
    expect(array_keys($lab->discover(0,$this->patient->id)))->toBe([$direct->id]);
    $jobs=$lab->discover($this->doctor->id,$this->patient->id,null,true,'Alternative');
    expect($jobs)->toHaveCount(1)->and($lab->discover(0,0,null,true,'#'.$elsewhere->id))->toBe([]);
    expect(json_encode($jobs))->not->toContain('payable_quantity','technician_id','compensation','external_lab_zircon_rate');
})->with(['open', 'completed']);

test('laboratory alias and material searches never compare text against an integer job id', function () {
    $alias = Patient::create(['first_name' => 'Alternative', 'last_name' => 'Spelling']);
    $job = clinicalJob($alias, $this->doctor);
    $lab = app(ClinicalLaboratory::class);
    foreach (['Alternative', 'zircon', '999999999999999999999999999999'] as $search) {
        $queries = DB::pretend(fn () => $lab->discover($this->doctor->id, $this->patient->id, null, true, $search));
        expect($queries[0]['query'])->not->toContain('"id" = ?');
    }
    expect(array_keys($lab->discover($this->doctor->id, $this->patient->id, null, true, '#'.$job->id)))->toBe([$job->id]);
    expect(array_keys($lab->discover($this->doctor->id, $this->patient->id, null, true, 'Alternative')))->toBe([$job->id]);
});

test('automatic laboratory discovery uses patient identity aliases and confirmed associations without unrelated patients', function () {
    $this->patient->update(['lab_display_name' => 'Known Laboratory Alias']);
    $direct = clinicalJob($this->patient, $this->doctor, 'open');
    $other = Patient::create(['first_name' => 'Unrelated', 'last_name' => 'Patient']);
    $unrelated = clinicalJob($other, $this->doctor);
    $external = LabCase::create(['source'=>'external','doctor_id'=>$this->doctor->id,'external_patient_name'=>'Known Laboratory Alias','case_date'=>'2020-01-01','status'=>'open']);
    $alias = $external->mainWorks()->create(['material'=>'zircon','quantity'=>3]);
    $lab = app(ClinicalLaboratory::class);
    expect(array_keys($lab->discover($this->doctor->id, $this->patient->id)))->toContain($direct->id, $alias->id)->not->toContain($unrelated->id);
    expect($lab->discover($this->doctor->id, 0))->toBe([]);
    expect(array_keys($lab->discover($this->doctor->id,$this->patient->id,null,true,'Unrelated')))->toBe([$unrelated->id]);
});

test('doctor changes clear stale linked drafts and refresh automatic laboratory results', function () {
    $work = clinicalJob($this->patient, $this->doctor, 'open');
    $other = Doctor::create(['first_name'=>'Another','last_name'=>'Doctor']);
    $linked = ['direction'=>'orthopedics','type'=>'zirconia','lab_links'=>[['lab_main_work_id'=>$work->id]]];
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm([
        'patient_id'=>$this->patient->id,'doctor_id'=>$this->doctor->id,'procedures'=>[$linked],
        'clinical_procedure_draft'=>$linked,'clinical_draft_pending'=>true,'lab_page'=>4,'lab_manual'=>true,'lab_search'=>'Old search',
    ]);
    $page->set('mountedActions.0.data.doctor_id',$other->id);
    expect($page->get('mountedActions.0.data.procedures'))->toBe([])
        ->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBeNull()
        ->and($page->get('mountedActions.0.data.lab_page'))->toBe(1)
        ->and($page->get('mountedActions.0.data.lab_search'))->toBeNull();
});

test('patient only laboratory discovery lists all doctors and auto selection preserves the linked draft', function () {
    $first = clinicalJob($this->patient, $this->doctor, 'open');
    $otherDoctor = Doctor::create(['first_name'=>'Second','last_name'=>'Doctor']);
    $second = clinicalJob($this->patient, $otherDoctor);
    $lab = app(ClinicalLaboratory::class);
    $jobs = $lab->discover(null,$this->patient->id);
    expect(array_keys($jobs))->toBe([$second->id,$first->id])
        ->and($jobs[$first->id]['doctor_key'])->toBe($this->doctor->id)
        ->and($jobs[$second->id]['doctor_name'])->toBe($otherDoctor->full_name);
    expect(array_keys($lab->discover($otherDoctor->id,$this->patient->id)))->toBe([$second->id]);
    $linked=['direction'=>'orthopedics','type'=>'zirconia','lab_links'=>[['lab_main_work_id'=>$second->id,'quantity'=>2,'confirmed'=>false]]];
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$this->patient->id]);
    $page->set('mountedActions.0.data.clinical_procedure_draft',$linked)
        ->set('mountedActions.0.data.lab_auto_work_id',$second->id)
        ->set('mountedActions.0.data.doctor_id',$otherDoctor->id);
    expect($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBe($linked)
        ->and($page->get('mountedActions.0.data.lab_auto_work_id'))->toBeNull();
    $employee=\App\Models\Employee::create(['first_name'=>'Employee','last_name'=>'Doctor','position_id'=>\App\Models\EmployeePosition::where('name','Assistant')->sole()->id,'is_active'=>true,'show_in_lab_doctor_list'=>true,'show_in_clinical_doctor_list'=>true]);
    $case=LabCase::create(['patient_id'=>$this->patient->id,'assistant_employee_id'=>$employee->id,'source'=>'clinic','case_date'=>today(),'status'=>'open']);
    $work=$case->mainWorks()->create(['material'=>'zircon','quantity'=>3]);
    $employeeJobs=$lab->discover('employee:'.$employee->id,$this->patient->id);
    expect(array_keys($employeeJobs))->toBe([$work->id])->and($employeeJobs[$work->id]['doctor_key'])->toBe('employee:'.$employee->id);
});

test('laboratory identification uses linked profile birth dates and never matches identities by name',function(){
    $this->patient->update(['birth_date'=>'1990-02-03']);
    $direct=clinicalJob($this->patient,$this->doctor);$direct->labCase->update(['case_date'=>'2026-12-02']);
    $alias=Patient::create(['first_name'=>'Alternative','last_name'=>'Spelling','birth_date'=>'1985-05-12']);
    $alternative=clinicalJob($alias,$this->doctor);$alternative->labCase->update(['case_date'=>'2026-12-03']);
    $case=LabCase::create(['source'=>'external','doctor_id'=>$this->doctor->id,'external_patient_name'=>$this->patient->full_name,'case_date'=>'2026-12-04','status'=>'completed']);
    $unlinked=$case->mainWorks()->create(['material'=>'zircon','quantity'=>2]);
    $before=DB::table('lab_cases')->orderBy('id')->get()->toJson();
    $lab=app(ClinicalLaboratory::class);$jobs=$lab->discover($this->doctor->id,$this->patient->id,null,true);
    expect(array_keys($jobs))->toBe([$unlinked->id,$alternative->id,$direct->id])
        ->and($jobs[$direct->id]['birth_date'])->toBe('03.02.1990')->and($jobs[$alternative->id]['birth_date'])->toBe('12.05.1985')
        ->and($jobs[$unlinked->id]['birth_date'])->toBeNull()->and($jobs[$unlinked->id]['patient_id'])->toBe(0)
        ->and($jobs[$direct->id]['doctor_name'])->toBe($this->doctor->full_name);
    foreach(['Alternative','Spelling','Alternative Spelling'] as $name)expect(array_keys($lab->discover($this->doctor->id,$this->patient->id,null,true,$name)))->toBe([$alternative->id]);
    $alias->update(['lab_display_name'=>'Separate Laboratory Alias']);
    expect(array_keys($lab->discover($this->doctor->id,$this->patient->id,null,true,'Laboratory Alias')))->toBe([$alternative->id]);
    expect($lab->discover($this->doctor->id,$this->patient->id,null,true,'Laboratory Alias')[$alternative->id]['patient_name'])->toBe('Separate Laboratory Alias');
    expect(DB::table('lab_cases')->orderBy('id')->get()->toJson())->toBe($before)->and(DB::table('clinical_lab_associations')->count())->toBe(0);
});

test('cross identity confirmation is atomic reusable audited and prevents conflicting patients', function () {
    $other=Patient::create(['first_name'=>'Lab','last_name'=>'Alias']);$job=clinicalJob($other,$this->doctor);
    $before=DB::table('lab_main_works')->where('id',$job->id)->first();$case=DB::table('lab_cases')->where('id',$job->lab_case_id)->first();
    $input=clinicalFixation($this->patient,$this->doctor,$job,12);$writer=app(ClinicalRecordWriter::class);
    expect(fn ()=>$writer->save($input))->toThrow(ValidationException::class);
    expect(DB::table('clinical_lab_associations')->count())->toBe(0);
    $input['procedures'][0]['lab_links'][0]['identity_confirmed']=true;$writer->save($input);
    $duplicate=$input;$duplicate['request_key']=(string)Str::uuid();$duplicate['procedures'][0]['lab_links'][0]['identity_confirmed']=false;
    expect(fn ()=>$writer->save($duplicate))->toThrow(ValidationException::class);
    expect(DB::table('clinical_lab_associations')->first()->patient_id)->toBe($this->patient->id)
        ->and(DB::table('clinical_lab_association_audits')->count())->toBe(1);
    $writer->save(clinicalFixation($this->patient,$this->doctor,$job,2));
    expect(fn ()=>$writer->save(clinicalFixation($this->patient,$this->doctor,$job,1)))->toThrow(ValidationException::class);
    $wrong=clinicalFixation($other,$this->doctor,$job,1);$wrong['procedures'][0]['lab_links'][0]['identity_confirmed']=true;
    expect(fn ()=>$writer->save($wrong))->toThrow(ValidationException::class);
    expect(DB::table('lab_main_works')->where('id',$job->id)->first())->toEqual($before)
        ->and(DB::table('lab_cases')->where('id',$job->lab_case_id)->first())->toEqual($case);
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ASSISTANT]));
    expect(fn ()=>app(\App\Services\ClinicalLabAssociation::class)->correct($job->id,$other->id,'Correction reason'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('owner association correction requires corrected history and retains immutable audit', function () {
    $job=clinicalJob($this->patient,$this->doctor);$writer=app(ClinicalRecordWriter::class);
    $record=$writer->save(clinicalFixation($this->patient,$this->doctor,$job));
    $other=Patient::create(['first_name'=>'Corrected','last_name'=>'Identity']);
    $this->actingAs(User::factory()->create(['role'=>User::ROLE_OWNER]));
    $service=app(\App\Services\ClinicalLabAssociation::class);
    expect(fn ()=>$service->correct($job->id,$other->id,'Verified correction'))->toThrow(ValidationException::class);
    $form=$writer->formData($record);$form['procedures']=[['direction'=>'surgery','type'=>'extraction','teeth'=>['14']]];$writer->save($form,$record->id);
    $service->correct($job->id,$other->id,'Verified correction');
    expect(DB::table('clinical_lab_associations')->first()->patient_id)->toBe($other->id)
        ->and(DB::table('clinical_lab_association_audits')->count())->toBe(3)
        ->and(DB::table('clinical_lab_association_audits')->orderByDesc('id')->first()->previous_patient_id)->toBe($this->patient->id);
});

test('main header only offers add and record correction releases unused links with retained audit', function () {
    $page = Livewire::test(ClinicalHistory::class);
    $visible = collect($page->instance()->getTable()->getHeaderActions())->filter(fn ($a) => $a->isVisible())->map(fn ($a) => $a->getName())->values()->all();
    expect($visible)->toBe(['addClinical']);
    $job = clinicalJob($this->patient, $this->doctor);
    $writer = app(ClinicalRecordWriter::class);
    $record = $writer->save(clinicalFixation($this->patient, $this->doctor, $job));
    $source = $job->fresh()->getRawOriginal();
    $originalAudit = DB::table('clinical_lab_association_audits')->first();
    $form = $writer->formData($record);
    $form['procedures'] = [['direction'=>'orthopedics', 'type'=>'scan', 'jaw'=>'upper']];
    $entry = app(ClinicalHistoryReader::class)->query()->firstOrFail();
    Livewire::test(ClinicalHistory::class)->mountTableAction('editClinical', $entry)
        ->set('mountedActions.0.data.procedures', $form['procedures'])->callMountedAction()->assertHasNoTableActionErrors();
    expect(DB::table('clinical_lab_associations')->count())->toBe(0)
        ->and(DB::table('clinical_lab_association_audits')->where('id',$originalAudit->id)->first())->toEqual($originalAudit)
        ->and($job->fresh()->getRawOriginal())->toBe($source);
    $entry = app(ClinicalHistoryReader::class)->query()->firstOrFail();
    $auditPage = Livewire::test(ClinicalHistory::class)->mountTableAction('clinicalAudit', $entry);
    expect($auditPage->instance()->getMountedAction()->getModalContent()->render())->toContain(__('clinical.association_released'));
    $other = Patient::create(['first_name'=>'Correct','last_name'=>'Patient']);
    $new = clinicalFixation($other, $this->doctor, $job);
    expect(fn () => $writer->save($new))->toThrow(ValidationException::class);
    $new['procedures'][0]['lab_links'][0]['identity_confirmed'] = true;
    $writer->save($new);
    expect(DB::table('clinical_lab_associations')->first()->patient_id)->toBe($other->id);
    $this->actingAs(User::factory()->create(['role'=>User::ROLE_ASSISTANT]));
    expect(fn () => app(\App\Services\ClinicalLabAssociation::class)->recordAudits($record))->toThrow(AuthorizationException::class);
});

test('compact implant presentation preserves individual sizes and hides source identity', function () {
    $raw=['patient'=>'P','doctor'=>'D','date'=>'09.12.2026','procedures'=>[['type'=>'implantation','details'=>['manufacturer_name'=>'Straumann','diameter'=>4,'length'=>10,'teeth'=>['14'],'implant_overrides'=>[['tooth'=>'14','length'=>12]]],'lab_links'=>[]]]];
    $row=app(\App\Services\ClinicalHistoryPresentation::class)->visit($raw)['procedures'][0];
    expect($row['details'][0])->toBe('Straumann · 4 × 10 მმ')->and(implode(' ',$row['details']))->toContain('14: Ø4 × 12 mm')->not->toContain('დიამეტრი');
});

test('underlying assistant policy remains available behind the owner only gate', function () {
    $record = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor));
    $assistant = User::factory()->create(['role' => User::ROLE_ASSISTANT]);
    $policy = new \App\Policies\ClinicalRecordPolicy;
    // Exercise the future policy directly without relaxing the runtime gate.
    $record->created_by = $assistant->id;
    expect($policy->view($assistant, $record))->toBeTrue()->and($policy->update($assistant, $record))->toBeFalse()
        ->and($policy->delete($assistant, $record))->toBeFalse();
    $this->actingAs($assistant);
    expect(Gate::allows('view', $this->patient))->toBeTrue()->and(Gate::allows('delete', $this->patient))->toBeFalse()
        ->and(Gate::allows('update', $this->patient))->toBeFalse()->and(Gate::allows('view', $record))->toBeFalse()
        ->and(Gate::allows('update', $record))->toBeFalse();
    $other = User::factory()->create(['role' => User::ROLE_ASSISTANT]);
    $this->actingAs($other);
    expect($policy->view($other, $record))->toBeTrue()->and($policy->update($other, $record))->toBeFalse();
    expect(fn () => app(ClinicalRecordWriter::class)->save([...clinicalInput($this->patient, $this->doctor), 'version' => 1], $record->id))->toThrow(AuthorizationException::class);
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]));
    expect(Gate::allows('view', $record))->toBeFalse()->and(Gate::allows('create', ClinicalRecord::class))->toBeFalse()
        ->and(Gate::allows('update', $record))->toBeFalse();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    expect(Gate::allows('update', $record))->toBeTrue()->and(Gate::allows('create', ClinicalOption::class))->toBeTrue();
});

test('assistant direct financial and management URLs are denied', function (string $path) {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ASSISTANT]));
    $this->get($path)->assertForbidden();
})->with(['/', '/visits', '/visits/create', '/finance', '/finance-reports', '/bank', '/cashbox', '/doctor-compensation', '/lab-cases', '/users', '/clinical-options', '/patients/create']);

test('assistant profiles contain no financial tabs summaries actions or export paths', function (bool $israeli) {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ASSISTANT]));
    $this->patient->update(['patient_group_id' => $israeli ? PatientGroup::israelPartnerId() : PatientGroup::clinicId()]);
    $visit = Visit::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'visit_date' => today(), 'total_price' => 9234.56, 'currency' => 'GEL']);
    $visit->payments()->create(['amount' => 789.12, 'currency' => 'GEL', 'payment_method' => 'cash', 'payment_date' => today()]);
    Livewire::test(ViewPatient::class, ['record' => $this->patient->id])->assertSuccessful()->assertDontSee('9,234.56')
        ->assertDontSee('789.12')->assertDontSee('ფინანსური შეჯამება')->assertActionDoesNotExist('createVisit')->assertActionDoesNotExist('makePayment');
    Livewire::test(ListPatients::class)->assertSuccessful()->assertTableColumnDoesNotExist('outstanding_balance');
    expect(PaymentsRelationManager::canViewForRecord($this->patient, ViewPatient::class))->toBeFalse()
        ->and(VisitsRelationManager::canViewForRecord($this->patient, ViewPatient::class))->toBeFalse();
    $this->get(route('patients.history.pdf', $this->patient))->assertForbidden();
    $this->get(PatientResource::getUrl('treatment-plans', ['record' => $this->patient]))->assertForbidden();
    Livewire::test(ViewPatient::class, ['record' => $this->patient->id])->call('editTreatmentPlanInModal', 1)->assertForbidden();
})->with([false, true]);

test('a multi-procedure surgical record is idempotent independent and audited on edit', function () {
    $input = clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['type' => 'extraction', 'teeth' => ['14', '16']],
        ['type' => 'implantation', 'quantity' => 6, 'manufacturer_id' => $this->manufacturer->id, 'implant_sizes' => '4 × Ø4/10; 2 × Ø4.5/12'],
        ['type' => 'sinus_lift', 'side' => 'right', 'graft_id' => $this->graft->id],
    ]]);
    $record = app(ClinicalRecordWriter::class)->save($input);
    expect(app(ClinicalRecordWriter::class)->save($input)->id)->toBe($record->id)
        ->and($record->procedures()->count())->toBe(3)->and($record->created_by)->toBe($this->owner->id);
    $edit = app(ClinicalRecordWriter::class)->formData($record);
    $edit['notes'] = 'Corrected note';
    $updated = app(ClinicalRecordWriter::class)->save($edit, $record->id);
    expect($updated->version)->toBe(2)->and($updated->created_by)->toBe($this->owner->id)
        ->and($updated->audits()->count())->toBe(2)->and($updated->audits()->reorder('id', 'desc')->first()->before['notes'])->toBe('Clinical note');
    expect(fn () => app(ClinicalRecordWriter::class)->save($edit, $record->id))->toThrow(ValidationException::class);
    foreach (['visits', 'payments', 'partner_patient_payments', 'salary_settlements', 'lab_salary_settlements', 'cashbox_transactions', 'finance_transactions', 'partner_finance_transactions', 'bank_transactions', 'purchases'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

test('surgical validation rejects invalid input', function (array $procedure) {
    expect(fn () => app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['procedures' => [$procedure]])))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0);
})->with([
    [['type' => 'extraction', 'teeth' => ['99']]], [['type' => 'extraction', 'teeth' => ['14', '14']]],
    [['type' => 'implantation', 'quantity' => 0]], [['type' => 'sinus_lift', 'side' => 'elsewhere']],
    [['type' => 'other', 'description' => '']], [['type' => 'implant_removal', 'quantity' => -1]],
]);

test('laboratory confirmation is persisted only when a validated staged procedure is saved', function () {
    $work=clinicalJob($this->patient,$this->doctor,'open');
    $source=$work->fresh()->getRawOriginal();
    $input=clinicalFixation($this->patient,$this->doctor,$work,2);
    $input['procedures'][0]['lab_links'][0]['confirmed']=false;
    expect(fn ()=>app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    expect(ClinicalLabLink::count())->toBe(0);
    $input['procedures'][0]['lab_links'][0]['confirmed']=true;
    $record=app(ClinicalRecordWriter::class)->save($input);
    expect(ClinicalLabLink::sole()->snapshot['confirmed'])->toBeTrue()
        ->and($record->audits()->sole()->after['procedures'][0]['lab_links'][0]['snapshot']['confirmed'])->toBeTrue()
        ->and($work->fresh()->getRawOriginal())->toBe($source);
    expect(fn ()=>app(ClinicalRecordWriter::class)->save([...$input,'request_key'=>(string)Str::uuid()]))->toThrow(ValidationException::class);
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical');
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    $component=$page->instance();
    $html=$component->getSchema($component->getMountedActionSchemaName())->toHtml();
    expect($html)->not->toContain('x-model="link.confirmed"', __('clinical.confirm_fixation'));
});

test('partial clinical fixation is editable independent of the lab source', function (string $status) {
    $work = clinicalJob($this->patient, $this->doctor, $status);
    $source = $work->fresh()->getRawOriginal();
    $case = $work->labCase->fresh()->getRawOriginal();
    $jobs = app(ClinicalLaboratory::class)->jobs($this->patient->id, 'permanent_fixation');
    expect($jobs[$work->id]['remaining'])->toBe(14)->and($jobs[$work->id]['completed_at'])->toBeNull()->and($jobs[$work->id]['jaw'])->toBeNull();
    $record = app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $work));
    expect(ClinicalLabLink::sole()->quantity)->toBe(12)->and(ClinicalLabLink::sole()->snapshot['source_quantity'])->toBe(14)
        ->and($work->fresh()->getRawOriginal())->toBe($source)->and($work->labCase->fresh()->getRawOriginal())->toBe($case);
    expect(app(ClinicalLaboratory::class)->jobs($this->patient->id, 'permanent_fixation')[$work->id]['remaining'])->toBe(2);
    expect(fn () => app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $work, 3)))->toThrow(ValidationException::class);
    app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $work, 2));
    expect((int) ClinicalLabLink::sum('quantity'))->toBe(14);
    $edit = app(ClinicalRecordWriter::class)->formData($record);
    $edit['procedures'][0]['lab_links'][0]['quantity'] = 10;
    app(ClinicalRecordWriter::class)->save($edit, $record->id);
    expect(app(ClinicalLaboratory::class)->jobs($this->patient->id, 'permanent_fixation')[$work->id]['remaining'])->toBe(2)
        ->and($work->fresh()->getRawOriginal())->toBe($source);
})->with(['open', 'completed']);

test('cross patient unfinished unconfirmed and duplicate lab links are rejected', function (string $case) {
    $work = clinicalJob($this->patient, $this->doctor, $case === 'unfinished' ? 'in_progress' : 'completed');
    $patient = $case === 'cross patient' ? Patient::create(['first_name' => 'Different', 'last_name' => 'Patient']) : $this->patient;
    $input = clinicalFixation($patient, $this->doctor, $work, 2);
    if ($case === 'unconfirmed') { $input['procedures'][0]['lab_links'][0]['confirmed'] = false; }
    if ($case === 'duplicate') { $input['procedures'][0]['lab_links'][] = $input['procedures'][0]['lab_links'][0]; }
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0)->and(ClinicalLabLink::count())->toBe(0);
})->with(['cross patient', 'unfinished', 'unconfirmed', 'duplicate']);

test('therapy is a read only financial-free projection with future cancelled and planned work excluded', function () {
    $service = \App\Models\TreatmentCase::create(['name' => 'Performed filling', 'category' => 'therapy', 'is_active' => true]);
    foreach (['past', 'future', 'cancelled'] as $state) {
        $visit = Visit::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id,
            'visit_type' => 'treatment', 'visit_date' => $state === 'future' ? '2026-12-10' : '2026-12-08', 'currency' => 'GEL', 'total_price' => 9876.54]);
        $visit->treatmentCaseItems()->create(['treatment_case_id' => $service->id, 'quantity' => 2, 'unit_price' => 9876.54, 'teeth' => '14, 16', 'comment' => 'Clinical filling']);
        if ($state === 'cancelled') { DB::table('visits')->where('id', $visit->id)->update(['cancelled_at' => now()]); }
    }
    $reader = app(ClinicalHistoryReader::class);
    $entries = $reader->query()->get();
    expect($entries)->toHaveCount(1)->and($entries->sole()->source)->toBe('visit')->and(ClinicalRecord::count())->toBe(0);
    $details = $reader->details($entries->sole());
    expect($details['procedures'][0]['details']['teeth'])->toBe(['14', '16'])
        ->and(json_encode($details))->not->toContain('9876.54', 'unit_price', 'paid_amount');
    Livewire::test(ClinicalHistory::class)->assertSuccessful()->assertCanSeeTableRecords($entries)->assertDontSee('9,876.54');
});

test('clinical global and patient interfaces share records and patient creation stays preselected', function () {
    $data = clinicalInput($this->patient, $this->doctor);
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical', data: $data)->assertHasNoTableActionErrors();
    $record = ClinicalRecord::sole();
    $entries = app(ClinicalHistoryReader::class)->query($this->patient->id)->get();
    Livewire::test(ClinicalHistoryRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
        ->assertCanSeeTableRecords($entries);
    $this->get('/clinical-history')->assertOk();
});

test('patient clinical tab shares row details updates exports and isolation for both groups', function (bool $partner) {
    if ($partner) $this->patient->update(['patient_group_id'=>PatientGroup::israelPartnerId()]);
    $writer = app(ClinicalRecordWriter::class);
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical', data:clinicalInput($this->patient,$this->doctor))
        ->assertHasNoTableActionErrors();
    $record = ClinicalRecord::sole();
    $other = Patient::create(['first_name'=>'Other','last_name'=>'Isolated']);
    $writer->save(clinicalInput($other,$this->doctor));
    $entry = app(ClinicalHistoryReader::class)->query($this->patient->id)->firstOrFail();
    $foreign = app(ClinicalHistoryReader::class)->query($other->id)->firstOrFail();
    expect(fn () => app(ClinicalHistoryReader::class)->details($foreign, $this->patient->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    $profile = fn () => Livewire::test(ClinicalHistoryRelationManager::class, ['ownerRecord'=>$this->patient,'pageClass'=>ViewPatient::class]);
    $page = $profile()->assertCanSeeTableRecords([$entry])->assertCanNotSeeTableRecords([$foreign])->assertCountTableRecords(1);
    expect($page->instance()->getTable()->getRecordAction($entry))->toBe('viewClinical');
    $main = Livewire::test(ClinicalHistory::class)->mountTableAction('viewClinical',$entry);
    $page->set('clinicalTooth','14')->mountTableAction('viewClinical',$entry);
    expect($page->instance()->getMountedAction()->getModalContent()->render())
        ->toBe($main->instance()->getMountedAction()->getModalContent()->render());
    $action = $main->instance()->getTable()->getAction('viewClinical');
    expect(trim($action->toHtml()))->toBe('');
    $export = $profile()->mountTableAction('exportClinical');
    expect($export->get('mountedActions.0.data.language'))->toBe('ka');
    $form = $writer->formData($record); $form['notes']='Updated from patient clinical tab';
    $profile()->callTableAction('editClinical',$entry,data:$form)->assertHasNoTableActionErrors();
    $main = Livewire::test(ClinicalHistory::class)->mountTableAction('viewClinical',$entry);
    expect($main->instance()->getMountedAction()->getModalContent()->render())->toContain('Updated from patient clinical tab');
    expect($record->fresh()->version)->toBe(2)->and($record->audits()->count())->toBe(2);
    $policy = new \App\Policies\ClinicalRecordPolicy;
    $assistant = User::factory()->create(['role'=>User::ROLE_ASSISTANT]);
    $record->created_by = $assistant->id;
    expect($policy->update($assistant,$record))->toBeFalse()->and($policy->audit($assistant,$record))->toBeFalse();
})->with([false,true]);

test('actor doctor patient and replay identities are protected', function () {
    $input = clinicalInput($this->patient, $this->doctor);
    $record = app(ClinicalRecordWriter::class)->save($input);
    expect(fn () => app(ClinicalRecordWriter::class)->save([...$input, 'created_by' => 1]))->toThrow(ValidationException::class);
    expect(fn () => app(ClinicalRecordWriter::class)->save([...$input, 'notes' => 'Different replay']))->toThrow(ValidationException::class);
    expect(fn () => app(ClinicalRecordWriter::class)->save([...$input, 'request_key' => (string) Str::uuid()]))->toThrow(ValidationException::class);
    $otherDoctor = Doctor::create(['first_name' => 'Other', 'last_name' => 'Doctor', 'is_active' => true]);
    $edit = app(ClinicalRecordWriter::class)->formData($record);
    $otherPatient = Patient::create(['first_name' => 'Other', 'last_name' => 'Identity']);
    expect(fn () => app(ClinicalRecordWriter::class)->save([...$edit, 'patient_id' => $otherPatient->id], $record->id))->toThrow(ValidationException::class);
    $corrected = app(ClinicalRecordWriter::class)->save([...$edit, 'doctor_id' => $otherDoctor->id], $record->id);
    expect($corrected->doctor_id)->toBe($otherDoctor->id)->and($corrected->audits()->count())->toBe(2);
});

test('full history modal ignores list filters preserves procedure dates and offers complete bilingual exports', function (string $locale) {
    app()->setLocale($locale);
    $writer = app(ClinicalRecordWriter::class);
    $record = $writer->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[
        ['direction'=>'surgery','type'=>'extraction','teeth'=>['14'],'treatment_date'=>'2026-12-02'],
        ['direction'=>'therapy','type'=>'check','treatment_date'=>'2026-12-03'],
        ['direction'=>'orthopedics','type'=>'zirconia','quantity'=>2,'treatment_date'=>'2026-12-04'],
    ]]));
    $anotherDoctor = Doctor::create(['first_name'=>'Second','last_name'=>'Treating Doctor']);
    $writer->save(clinicalInput($this->patient,$anotherDoctor,['procedures'=>[['direction'=>'therapy','type'=>'cleaning','treatment_date'=>'2026-12-05']]]));
    $reader = app(ClinicalHistoryReader::class);
    $entry = $reader->query($this->patient->id)->whereDate('treatment_date','2026-12-02')->sole();
    $visits = app(\App\Services\ClinicalFullHistory::class)->visits($this->patient);
    expect(array_column($visits,'date'))->toBe(['05.12.2026','04.12.2026','03.12.2026','02.12.2026'])
        ->and($visits[0]['doctor'])->toBe($anotherDoctor->full_name);
    $summary = view('filament.clinical.summary',['getRecord'=>fn ()=>$entry])->render();
    expect($summary)->not->toContain('02.12.2026');
    $page = Livewire::test(ClinicalHistory::class)->filterTable('direction','surgery')->mountTableAction('viewClinical',$entry);
    $html = $page->instance()->getMountedAction()->getModalContent()->render();
    expect($html)->toContain(__('clinical.view_full_history'), 'data-clinical-full-history','fullHistoryOpen = false','04.12.2026','03.12.2026','02.12.2026')
        ->not->toContain('total_price','paid_amount','salary');
    foreach (['ka','en'] as $language) {
        expect($html)->toContain(e(route('patients.clinical-history.pdf',['patient'=>$this->patient,'language'=>$language,'period'=>'all'])));
        $document = app(\App\Services\ClinicalHistoryExportService::class)->document($this->patient,['language'=>$language]);
        expect($document['visits'])->toHaveCount(4);
    }
    expect($writer->formData($record)['procedures'][0]['treatment_date'])->toBe('2026-12-02');
})->with(['ka','en']);

test('current procedure editor renders compact row below direction tabs in both languages', function (string $locale) {
    app()->setLocale($locale);
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical');
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    $component = $page->instance();
    $html = $component->getSchema($component->getMountedActionSchemaName())->toHtml();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//table[@data-clinical-current-procedure]/tbody/tr')->length)->toBe(1)
        ->and($xpath->query('//table[@data-clinical-current-procedure]/thead/tr/th')->length)->toBe(8)
        ->and($xpath->query('//table[@data-clinical-current-procedure]/tbody/tr/td')->length)->toBe(8)
        ->and($xpath->query('//input[@x-model="draft.upper_quantity"]/parent::td')->length)->toBe(1)
        ->and($xpath->query('//input[@x-model="draft.lower_quantity"]/parent::td')->length)->toBe(1)
        ->and($xpath->query('//table[@data-clinical-current-procedure]//input[@x-model="draft.notes"]')->length)->toBe(0)
        ->and($xpath->query('//table[@data-clinical-current-procedure]//button')->length)->toBe(0)
        ->and($xpath->query('//table[@data-clinical-current-procedure]//select[@x-model="draft.direction"]')->length)->toBe(0)
        ->and($html)->toContain('enterTeeth($event.target.value)', 'setProcedureDate($event.target.value)', 'commit()', 'x-model="draft.notes"', __('clinical.add_procedure'), 'cw-directions')
        ->not->toContain('min-width:1100px');
    $directory=storage_path('framework/testing/orthopedic-row-preview');
    if (!is_dir($directory)) mkdir($directory,0777,true);
    file_put_contents($directory.'/'.$locale.'-fragment.html', $html);
})->with(['ka','en']);

test('selected laboratory assignments remain read only and reload from original records', function (string $locale) {
    app()->setLocale($locale);
    $work = clinicalJob($this->patient, $this->doctor);
    $record = app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $work));
    $form = app(ClinicalRecordWriter::class)->formData($record);
    $link = $form['procedures'][0]['lab_links'][0];
    expect($link['lab_main_work_id'])->toBe($work->id)
        ->and($link['patient_name'])->toBe($work->labCase->patient_display)
        ->and($link['doctor_name'])->toBe($work->labCase->doctor_display);
    $form['procedures'][0]['lab_links'][0]['patient_name'] = 'Forged patient';
    $form['procedures'][0]['lab_links'][0]['doctor_name'] = 'Forged doctor';
    $form['notes'] = 'Presentation only';
    $record = app(ClinicalRecordWriter::class)->save($form, $record->id);
    $reloaded = app(ClinicalRecordWriter::class)->formData($record)['procedures'][0]['lab_links'][0];
    expect($reloaded['patient_name'])->toBe($link['patient_name'])->and($reloaded['doctor_name'])->toBe($link['doctor_name']);
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical');
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    $component = $page->instance();
    $html = $component->getSchema($component->getMountedActionSchemaName())->toHtml();
    expect($html)->toContain('link.patient_name', 'link.doctor_name')
        ->not->toContain("'#' + link.lab_main_work_id", 'x-model="link.patient_name"', 'x-model="link.doctor_name"');
})->with(['ka', 'en']);

test('workspace offers safe lab prefill and saves edited confirmed clinical values', function () {
    $work = clinicalJob($this->patient, $this->doctor);
    $job = app(ClinicalLaboratory::class)->jobs($this->patient->id)[$work->id];
    expect($job['remaining'])->toBe(14)->and($job['material'])->toBe('ცირკონი')->and($job['jaw'])->toBeNull();
    $data = clinicalFixation($this->patient, $this->doctor, $work);
    $data['procedures'][0]['lab_links'][0]['confirmed'] = false;
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical', data: $data)->assertHasTableActionErrors();
    $data['procedures'][0]['lab_links'][0] = ['lab_main_work_id' => $work->id, 'quantity' => 12, 'material' => 'კლინიკური ცირკონი', 'jaw' => 'upper', 'confirmed' => true];
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical', data: $data)->assertHasNoTableActionErrors();
    expect(ClinicalLabLink::sole()->quantity)->toBe(12)->and(ClinicalLabLink::sole()->snapshot['material'])->toBe('კლინიკური ცირკონი')->and($work->fresh()->quantity)->toBe(14);
});
test('patient tab adds an own record for its fixed patient even when form data is tampered', function () {
    $other = Patient::create(['first_name' => 'Another', 'last_name' => 'Patient']);
    $page = Livewire::test(ClinicalHistoryRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class]);
    $page->callTableAction('addClinical', data: clinicalInput($other, $this->doctor))->assertHasNoTableActionErrors();
    expect(ClinicalRecord::sole()->patient_id)->toBe($this->patient->id);
});

test('manual prosthetic records and multiple completed jobs support separate fixation stages', function () {
    $first = clinicalJob($this->patient, $this->doctor);
    $second = clinicalJob($this->patient, $this->doctor);
    $input = clinicalFixation($this->patient, $this->doctor, $first, 12, 'temporary_fixation');
    $input['procedures'][0]['lab_links'][] = ['lab_main_work_id' => $second->id, 'quantity' => 5, 'material' => 'PMMA', 'jaw' => 'lower', 'confirmed' => true];
    app(ClinicalRecordWriter::class)->save($input);
    app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $first, 14));
    $manual = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['direction' => 'orthopedics',
        'procedures' => [['type' => 'permanent_fixation', 'jaw' => 'both', 'material' => 'ხელით აღწერილი კონსტრუქცია', 'quantity' => 8]]]));
    expect(ClinicalLabLink::count())->toBe(3)->and($manual->procedures()->sole()->labLinks()->count())->toBe(0)
        ->and($first->fresh()->quantity)->toBe(14)->and($second->fresh()->quantity)->toBe(14);
});

test('all compact surgical procedures accept the requested optional dimensions', function () {
    $record = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['type' => 'implantation', 'quantity' => 2, 'manufacturer_id' => $this->manufacturer->id],
        ['type' => 'augmentation', 'jaw' => 'custom', 'location' => '14–16 მიდამო', 'graft_id' => $this->graft->id],
        ['type' => 'implant_removal', 'quantity' => 1, 'notes' => 'კლინიკური აღწერა'],
        ['type' => 'other', 'description' => 'შესრულებული სხვა პროცედურა'],
    ]]));
    expect($record->procedures()->count())->toBe(4)
        ->and($record->procedures()->first()->details)->not->toHaveKeys(['diameter', 'length', 'ref', 'lot', 'torque']);
});

test('assistant cannot forge legacy financial relation components or laboratory mutation actions', function () {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ASSISTANT]));
    foreach ([PaymentsRelationManager::class, VisitsRelationManager::class, \App\Filament\Resources\Patients\RelationManagers\LabCasesRelationManager::class,
        \App\Filament\Resources\PartnerPatients\RelationManagers\PartnerPaymentsRelationManager::class] as $component) {
        Livewire::test($component, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])->assertForbidden();
    }
    expect(Gate::allows('create', LabCase::class))->toBeFalse()->and(Gate::allows('viewAny', \App\Models\Payment::class))->toBeFalse()
        ->and(Gate::allows('create', ClinicalOption::class))->toBeFalse();
});

test('existing financial records and lab quantities remain identical after creation and correction', function () {
    $work = clinicalJob($this->patient, $this->doctor);
    $visit = Visit::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'visit_date' => today(), 'currency' => 'GEL', 'total_price' => 150]);
    $visit->payments()->create(['amount' => 57.92, 'currency' => 'USD', 'payment_method' => 'cash', 'payment_date' => today()]);
    $tables = ['visits', 'payments', 'payment_splits', 'cashbox_transactions', 'finance_transactions', 'partner_patient_payments',
        'partner_finance_transactions', 'lab_cases', 'lab_main_works', 'lab_work_items', 'salary_settlements', 'salary_settlement_items', 'lab_salary_settlements', 'payroll_entries'];
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    $before = $snapshot();
    $record = app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient, $this->doctor, $work));
    $edit = app(ClinicalRecordWriter::class)->formData($record);
    $edit['notes'] = 'Clinical correction only';
    app(ClinicalRecordWriter::class)->save($edit, $record->id);
    expect($snapshot())->toBe($before);
});

test('the shared edit modal saves an audited correction and preserves original option snapshots', function () {
    $input = clinicalInput($this->patient, $this->doctor, ['procedures' => [['type' => 'implantation', 'quantity' => 2, 'manufacturer_id' => $this->manufacturer->id]]]);
    $record = app(ClinicalRecordWriter::class)->save($input);
    $this->manufacturer->update(['name' => 'Renamed catalog system', 'is_active' => false]);
    $entry = app(ClinicalHistoryReader::class)->query()->firstOrFail();
    $data = app(ClinicalRecordWriter::class)->formData($record);
    $data['notes'] = 'Corrected using shared modal';
    Livewire::test(ClinicalHistory::class)->callTableAction('editClinical', $entry, data: $data)->assertHasNoTableActionErrors();
    expect($record->fresh()->version)->toBe(2)->and($record->fresh()->notes)->toBe('Corrected using shared modal')
        ->and($record->procedures()->sole()->details['manufacturer_name'])->toBe('Test system')
        ->and($record->audits()->count())->toBe(2);
});

test('editing a record from today does not require reselecting its date', function () {
    $record = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor));
    $entry = app(ClinicalHistoryReader::class)->query()->firstOrFail();
    Livewire::test(ClinicalHistory::class)->mountTableAction('editClinical', $entry)
        ->set('mountedActions.0.data.notes', 'Corrected without touching the date')
        ->callMountedAction()->assertHasNoTableActionErrors();
    expect($record->fresh()->version)->toBe(2)->and($record->fresh()->treatment_date->toDateString())->toBe('2026-12-09');
});

test('owner may select any existing doctor without a user assignment', function () {
    $doctor = Doctor::create(['first_name' => 'Historical', 'last_name' => 'Doctor', 'is_active' => false]);
    $record = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $doctor));
    expect($record->doctor_id)->toBe($doctor->id)->and($record->created_by)->toBe($this->owner->id);
});

test('mixed directions retain independent teeth including extraction and implantation at one position', function () {
    $input = clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['direction' => 'surgery', 'type' => 'extraction', 'teeth' => ['14','15','16'], 'quantity' => 99],
        ['direction' => 'surgery', 'type' => 'implantation', 'teeth' => ['14'], 'quantity' => 99, 'manufacturer_id' => $this->manufacturer->id, 'diameter' => 4, 'length' => 10],
        ['direction' => 'therapy', 'type' => 'restoration', 'teeth' => ['24','25']],
        ['direction' => 'orthopedics', 'type' => 'scan', 'jaw' => 'upper'],
    ]]);
    unset($input['direction']);
    $record = app(ClinicalRecordWriter::class)->save($input);
    $rows = $record->procedures;
    expect($record->direction)->toBe('mixed')->and($rows->pluck('direction')->all())->toBe(['surgery','surgery','therapy','orthopedics'])
        ->and(array_column($rows->pluck('details')->all(), 'teeth'))->toBe([['14','15','16'],['14'],['24','25']])
        ->and($rows[0]->details['quantity'])->toBe(3)->and($rows[1]->details['quantity'])->toBe(99)->and($rows[2]->details['quantity'])->toBe(2);
    $entry = app(ClinicalHistoryReader::class)->query()->first();
    foreach (['surgery','therapy','orthopedics'] as $direction) {
        Livewire::test(ClinicalHistory::class)->filterTable('direction', $direction)->assertCanSeeTableRecords([$entry]);
    }
});

test('implant quantities stay editable and removed dimension controls preserve historical data',function(){
    $writer=app(ClinicalRecordWriter::class);
    $record=$writer->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[
        ['type'=>'implantation','quantity'=>6,'manufacturer_id'=>$this->manufacturer->id,'teeth'=>[], 'diameter'=>4,'length'=>10,'implant_sizes'=>'Historical sizes'],
    ]]));
    expect($record->procedures()->sole()->details['quantity'])->toBe(6);
    $entry=app(ClinicalHistoryReader::class)->query()->sole();
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('editClinical',$entry);
    view()->share('errors',new \Illuminate\Support\ViewErrorBag());
    $component=$page->instance();$html=$component->getSchema($component->getMountedActionSchemaName())->toHtml();
    foreach(['x-model="draft.diameter"','x-model="draft.length"','x-model="draft.implant_sizes"','@click="addOverride(tooth)"'] as $removed)expect($html)->not->toContain($removed);
    $form=$writer->formData($record);$form['procedures'][0]['quantity']=4;$form['procedures'][0]['teeth']=['14','15'];
    foreach(['diameter','length','implant_sizes','implant_overrides'] as $field)unset($form['procedures'][0][$field]);
    $writer->save($form,$record->id);$details=$record->procedures()->sole()->details;
    expect($details['quantity'])->toBe(4)->and($details['diameter'])->toBe(4)->and($details['length'])->toBe(10)->and($details['implant_sizes'])->toBe('Historical sizes');
    foreach(['ka','en'] as $language){
        $raw=app(ClinicalHistoryReader::class)->details(app(ClinicalHistoryReader::class)->query()->sole());
        expect(implode(' ',app(\App\Services\ClinicalHistoryPresentation::class)->visit($raw,$language)['procedures'][0]['details']))->toContain('4 × 10','Historical sizes');
    }
});

test('implant quantity rejects nonpositive and fractional input even with selected teeth',function($quantity){
    expect(fn()=>app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[
        ['type'=>'implantation','quantity'=>$quantity,'teeth'=>['14'],'manufacturer_id'=>$this->manufacturer->id],
    ]])))->toThrow(ValidationException::class);
})->with([0,-1,1.5,'invalid']);

test('empty historical implant dimension placeholders are omitted in both languages',function(){
    $raw=['patient'=>'P','doctor'=>'D','date'=>'15.12.2026','procedures'=>[['type'=>'implantation','details'=>['manufacturer_name'=>'System','diameter'=>null,'length'=>'','implant_sizes'=>'','implant_overrides'=>[['tooth'=>'14','diameter'=>'','length'=>null]]],'lab_links'=>[]]]];
    foreach(['ka','en'] as $language)expect(app(\App\Services\ClinicalHistoryPresentation::class)->visit($raw,$language)['procedures'][0]['details'])->toBe(['System']);
});

test('individual implant sizes and all structured values survive editing one procedure', function () {
    $input = clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['direction' => 'surgery','type' => 'implantation', 'teeth' => ['14','15'], 'manufacturer_id' => $this->manufacturer->id, 'diameter' => 4, 'length' => 10,
            'implant_overrides' => [['tooth' => '15', 'diameter' => 4.5, 'length' => 12]]],
        ['direction' => 'surgery','type' => 'sinus_lift', 'side' => 'right', 'graft_id' => $this->graft->id],
    ]]);
    $record = app(ClinicalRecordWriter::class)->save($input);
    $before = $record->procedures->map->details->all();
    $data = app(ClinicalRecordWriter::class)->formData($record);
    $data['procedures'][1]['notes'] = 'Only this procedure corrected';
    app(ClinicalRecordWriter::class)->save($data, $record->id);
    expect($record->procedures()->first()->details)->toBe($before[0])->and($record->audits()->count())->toBe(2);
    expect(app(ClinicalRecordWriter::class)->formData($record->fresh())['procedures'][0]['implant_overrides'][0]['tooth'])->toBe('15');
});

test('procedure level direction teeth quantities and implant overrides are validated', function (array $procedure) {
    expect(fn () => app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['procedures' => [$procedure]])))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0);
})->with([
    [['direction' => 'invalid', 'type' => 'check']],
    [['direction' => 'therapy', 'type' => 'filling', 'teeth' => ['19']]],
    [['direction' => 'therapy', 'type' => 'root_canal', 'teeth' => []]],
    [['direction' => 'therapy', 'type' => 'restoration', 'teeth' => ['24','24']]],
    [['direction' => 'therapy', 'type' => 'implantation', 'quantity' => 1]],
    [['direction' => 'surgery', 'type' => 'implantation', 'teeth' => ['14'], 'manufacturer_id' => 1, 'implant_overrides' => [['tooth' => '15','diameter' => 4]]]],
    [['direction' => 'surgery', 'type' => 'implantation', 'teeth' => ['14'], 'manufacturer_id' => 1, 'implant_overrides' => [['tooth' => '14','length' => -1]]]],
]);

function clinicalTherapyVisit(Patient $patient, Doctor $doctor): array
{
    $catalog = \App\Models\TreatmentCase::create(['name' => 'Existing therapy', 'category' => 'therapy', 'is_active' => true]);
    $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-12-09', 'visit_type' => 'treatment', 'currency' => 'GEL', 'total_price' => 150]);
    $item = $visit->treatmentCaseItems()->create(['treatment_case_id' => $catalog->id, 'teeth' => '24, 25', 'quantity' => 2, 'unit_price' => 75]);
    return [$visit,$item];
}

test('therapy source linking reconciles exact items and corrections restore unlinked originals', function () {
    [$visit,$item] = clinicalTherapyVisit($this->patient, $this->doctor);
    $original = $item->fresh()->getRawOriginal();
    $input = clinicalInput($this->patient, $this->doctor, ['procedures' => [['direction' => 'therapy', 'type' => 'filling', 'teeth' => ['24','25'], 'source_visit_item_id' => $item->id]]]);
    $record = app(ClinicalRecordWriter::class)->save($input);
    expect(app(ClinicalHistoryReader::class)->query()->pluck('entry_key')->all())->toBe(['clinical-'.$record->id])->and($item->fresh()->getRawOriginal())->toBe($original);
    $duplicate = $input; $duplicate['notes'] = 'Different duplicate source'; $duplicate['request_key'] = (string) Str::uuid();
    expect(fn () => app(ClinicalRecordWriter::class)->save($duplicate))->toThrow(ValidationException::class);
    $data = app(ClinicalRecordWriter::class)->formData($record); $data['procedures'][0]['source_visit_item_id'] = null;
    app(ClinicalRecordWriter::class)->save($data, $record->id);
    expect(app(ClinicalHistoryReader::class)->query()->count())->toBe(2)->and($record->audits()->count())->toBe(2)->and($item->fresh()->getRawOriginal())->toBe($original);
});

test('therapy source linking rejects other patients cancelled dates doctors and nontherapy sources', function () {
    [$visit,$item] = clinicalTherapyVisit($this->patient, $this->doctor);
    $other = Patient::create(['first_name'=>'Other','last_name'=>'Patient']);
    $input = clinicalInput($other, $this->doctor, ['procedures' => [['direction'=>'therapy','type'=>'filling','teeth'=>['24'],'source_visit_item_id'=>$item->id]]]);
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    $input['patient_id'] = $this->patient->id; $input['treatment_date'] = '2026-12-08';
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    $input['treatment_date'] = '2026-12-09'; $visit->update(['cancelled_at'=>now()]);
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0);
});

test('independent therapy never deduplicates by matching patient date doctor or teeth', function () {
    clinicalTherapyVisit($this->patient,$this->doctor);
    app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[['direction'=>'therapy','type'=>'restoration','teeth'=>['24','25']]]]));
    expect(app(ClinicalHistoryReader::class)->query()->count())->toBe(2);
});

test('tooth filters show only explicit positions and complete history retains general and legacy quantity only records', function () {
    $writer = app(ClinicalRecordWriter::class);
    $toothRecord = $writer->save(clinicalInput($this->patient,$this->doctor));
    $general = $writer->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[['direction'=>'surgery','type'=>'implant_removal','quantity'=>2]]]));
    clinicalTherapyVisit($this->patient,$this->doctor);
    $reader = app(ClinicalHistoryReader::class);
    expect($reader->query($this->patient->id,'14')->pluck('entry_key')->all())->toBe(['clinical-'.$toothRecord->id])
        ->and($reader->query($this->patient->id,'24')->count())->toBe(1)->and($reader->query($this->patient->id,'48')->count())->toBe(0)
        ->and($reader->query($this->patient->id)->count())->toBe(3);
    $page = Livewire::test(ClinicalHistoryRelationManager::class,['ownerRecord'=>$this->patient,'pageClass'=>ViewPatient::class]);
    $page->assertCountTableRecords(3)->assertDontSeeHtml('class="clinical-odontogram"');
    $general->procedures()->update(['direction'=>null]);
    expect($writer->formData($general)['procedures'][0]['direction'])->toBe('surgery');
});

test('tooth summaries and direction filters refer to the same matching procedures', function () {
    app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient, $this->doctor, ['procedures' => [
        ['direction' => 'surgery', 'type' => 'extraction', 'teeth' => ['14']],
        ['direction' => 'therapy', 'type' => 'filling', 'teeth' => ['24']],
    ]]));
    $entry = app(ClinicalHistoryReader::class)->query($this->patient->id, '14')->firstOrFail();
    expect($entry->clinicalRecord->procedures->pluck('type')->all())->toBe(['extraction']);
    Livewire::test(ClinicalHistoryRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewPatient::class])
        ->filterTable('direction', 'therapy')->assertCountTableRecords(1)
        ->filterTable('direction', 'surgery')->assertCountTableRecords(1);
});

test('mixed clinical records remain financially neutral through audited correction', function () {
    $work = clinicalJob($this->patient,$this->doctor);
    $tables = ['visits','visit_treatment_cases','payments','cashbox_transactions','finance_transactions','partner_patient_payments','partner_finance_transactions','lab_cases','lab_main_works','salary_settlements','payroll_entries'];
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t=>DB::table($t)->orderBy('id')->get()->toJson()])->all();
    $before = $snapshot();
    $input = clinicalFixation($this->patient,$this->doctor,$work);
    $input['procedures'][0]['direction']='orthopedics';
    $input['procedures'][]=['direction'=>'therapy','type'=>'filling','teeth'=>['14']];
    $input['procedures'][]=['direction'=>'surgery','type'=>'extraction','teeth'=>['14']];
    $record = app(ClinicalRecordWriter::class)->save($input);
    $data = app(ClinicalRecordWriter::class)->formData($record); $data['notes']='Audited mixed correction';
    app(ClinicalRecordWriter::class)->save($data,$record->id);
    expect($snapshot())->toBe($before)->and($record->audits()->count())->toBe(2);
});

test('workspace renders executable Livewire binding and blocks a pending procedure draft', function () {
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(clinicalInput($this->patient,$this->doctor));
    $component = $page->instance();
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    $html = $component->getSchema($component->getMountedActionSchemaName())->toHtml();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($document);
    $nodes = $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," clinical-workspace ")]');
    expect($nodes->length)->toBe(1);
    $element = $nodes->item(0);
    $directory = storage_path('framework/testing/clinical-history');
    file_put_contents($directory.'/workspace-rendered-expression.js',$element->getAttribute('x-data'));
    expect($element->getAttribute('x-data'))->toContain('$wire.$entangle')->and(substr_count($html,'class="clinical-tooth"'))->toBe(32);
    $page->set('mountedActions.0.data.clinical_draft_pending',true)->callMountedAction()->assertHasActionErrors();
    expect(ClinicalRecord::count())->toBe(0);
});

test('financial source replacement is not blocked and original source identity remains audited', function () {
    [$visit,$item] = clinicalTherapyVisit($this->patient,$this->doctor);
    $record = app(ClinicalRecordWriter::class)->save(clinicalInput($this->patient,$this->doctor,['procedures'=>[['direction'=>'therapy','type'=>'filling','teeth'=>['24'],'source_visit_item_id'=>$item->id]]]));
    DB::table('visit_treatment_cases')->where('id',$item->id)->delete();
    expect($record->procedures()->sole()->source_visit_item_id)->toBeNull()
        ->and($record->audits()->first()->after['procedures'][0]['source_visit_item_id'])->toBe($item->id)
        ->and(app(ClinicalHistoryReader::class)->query($this->patient->id)->count())->toBe(1);
});

test('prosthetics offers completed patient jobs before selecting a procedure or positions', function () {
    $work = clinicalJob($this->patient,$this->doctor); $work->update(['quantity'=>28]);
    $other = Patient::create(['first_name'=>'Other','last_name'=>'Lab']); clinicalJob($other,$this->doctor);
    clinicalJob($this->patient,$this->doctor,'pending');
    $pmma = clinicalJob($this->patient,$this->doctor); $pmma->update(['material'=>'pmma']);
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$this->patient->id,'doctor_id'=>$this->doctor->id,'procedures'=>[]]);
    $component = $page->instance();$field = $component->getSchema($component->getMountedActionSchemaName())->getFlatFields()['procedures'];
    $config = $field->getViewData()['workspaceConfig'];
    expect(count($config['jobs']))->toBe(3)->and(collect($config['jobs'])->firstWhere('id',$work->id)['quantity'])->toBe(28)
        ->and(collect($config['jobs'])->firstWhere('id',$work->id)['suggested_type'])->toBe('permanent_fixation')
        ->and(collect($config['jobs'])->firstWhere('id',$pmma->id)['suggested_type'])->toBe('temporary_fixation');
    view()->share('errors',new \Illuminate\Support\ViewErrorBag);
    $html = $component->getSchema($component->getMountedActionSchemaName())->toHtml();
    $document = new DOMDocument; @$document->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new DOMXPath($document);
    $suggestions=$xpath->query('//*[@data-clinical-lab-suggestions]')->item(0);
    expect($suggestions->getAttribute('x-show'))->toBe("draft.direction === 'orthopedics'")
        ->and(ClinicalRecord::count())->toBe(0)->and(ClinicalLabLink::count())->toBe(0)->and($html)->not->toContain('<ul role="alert"');
});

test('compact workspace confirms patient changes while preserving manual and cancelled draft state', function () {
    $first=clinicalJob($this->patient,$this->doctor);$other=Patient::create(['first_name'=>'Changed','last_name'=>'Patient']);$second=clinicalJob($other,$this->doctor);
    $manual=['direction'=>'therapy','type'=>'cleaning','notes'=>'Keep manual'];$linked=['direction'=>'orthopedics','type'=>'permanent_fixation','lab_links'=>[['lab_main_work_id'=>$first->id]]];
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$this->patient->id,'procedures'=>[$manual,$linked],'clinical_procedure_draft'=>$manual,'clinical_draft_pending'=>true]);
    $page->set('mountedActions.0.data.patient_id',$other->id);
    expect((int)$page->get('mountedActions.0.data.patient_id'))->toBe($this->patient->id)->and((int)$page->get('mountedActions.0.data.pending_patient_id'))->toBe($other->id);
    $before=$page->get('mountedActions.0.data');$page->call('cancelClinicalPatientChange');
    expect($page->get('mountedActions.0.data.procedures'))->toBe($before['procedures'])->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBe($manual);
    $page->set('mountedActions.0.data.patient_id',$other->id)->call('confirmClinicalPatientChange');
    expect((int)$page->get('mountedActions.0.data.patient_id'))->toBe($other->id)->and($page->get('mountedActions.0.data.procedures'))->toBe([$manual]);
    $component=$page->instance();$config=$component->getSchema($component->getMountedActionSchemaName())->getFlatFields()['procedures']->getViewData()['workspaceConfig'];
    expect(array_column($config['jobs'],'id'))->toBe([$second->id]); // Patient-only discovery after confirmed change.
});
test('compact 28 unit prefill saves 26 units keeps two remaining and renders table details', function () {
    $work=clinicalJob($this->patient,$this->doctor);$work->update(['quantity'=>28]);$before=$work->fresh()->getRawOriginal();
    $input=clinicalFixation($this->patient,$this->doctor,$work,26);
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical',data:$input)->assertHasNoTableActionErrors();
    $record=ClinicalRecord::sole();$jobs=app(ClinicalLaboratory::class)->jobs($this->patient->id);
    expect($jobs[$work->id]['remaining'])->toBe(2)->and($jobs[$work->id]['quantity'])->toBe(28)->and($work->fresh()->getRawOriginal())->toBe($before);
    $reader=app(ClinicalHistoryReader::class);$entry=$reader->query($this->patient->id)->firstOrFail();$details=$reader->details($entry);
    $html=view('filament.clinical.details',['clinical'=>app(\App\Services\ClinicalHistoryPresentation::class)->visit($details)])->render();
    expect($html)->toContain('data-clinical-details-table')->not->toContain('წყაროს რაოდენობა')->not->toContain('<section')->not->toContain('<details open');
    $view = Livewire::test(ClinicalHistory::class)->mountTableAction('viewClinical',$entry);
    $action = $view->instance()->getMountedAction();
    expect($action->getModalContent()->render())->toContain('data-clinical-details-table')
        ->and($action->getModalCancelActionLabel())->toBe('დახურვა');
    $edit=app(ClinicalRecordWriter::class)->formData($record);$edit['notes']='Compact audited edit';
    Livewire::test(ClinicalHistory::class)->callTableAction('editClinical',$entry,data:$edit)->assertHasNoTableActionErrors();
    expect($record->audits()->count())->toBe(2)->and($work->fresh()->getRawOriginal())->toBe($before);
});

test('temporary lab suggestions use temporary stage remaining capacity', function () {
    $work=clinicalJob($this->patient,$this->doctor);$work->update(['material'=>'pmma']);
    app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient,$this->doctor,$work,14,'temporary_fixation'));
    $job=app(ClinicalLaboratory::class)->jobs($this->patient->id)[$work->id];
    expect($job['suggested_type'])->toBe('temporary_fixation')->and($job['remaining'])->toBe(0)->and($job['permanent_fixed'])->toBe(0)
        ->and(app(ClinicalLaboratory::class)->jobs($this->patient->id,'permanent_fixation')[$work->id]['remaining'])->toBe(14);
});

test('initial patient selection preserves manual procedures and unfinished manual draft', function () {
    $manual=['direction'=>'surgery','type'=>'extraction','teeth'=>['14','15']];
    $draft=['direction'=>'therapy','type'=>'restoration','teeth'=>['24'],'lab_links'=>[],'implant_overrides'=>[],'notes'=>'Unfinished manual note'];
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>null,'procedures'=>[$manual],'clinical_procedure_draft'=>$draft,'clinical_draft_pending'=>true]);
    $page->set('mountedActions.0.data.patient_id',$this->patient->id);
    expect($page->get('mountedActions.0.data.procedures'))->toBe([$manual])->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBe($draft)
        ->and($page->get('mountedActions.0.data.pending_patient_id'))->toBeNull()->and($page->get('mountedActions.0.data.clinical_draft_pending'))->toBeTrue();
});

test('confirmed patient change clears linked procedures and linked unfinished draft without touching sources', function () {
    $work=clinicalJob($this->patient,$this->doctor);$other=Patient::create(['first_name'=>'New','last_name'=>'Context']);
    $manual=['direction'=>'therapy','type'=>'cleaning'];$lab=['direction'=>'orthopedics','type'=>'permanent_fixation','lab_links'=>[['lab_main_work_id'=>$work->id]]];
    $source=['direction'=>'therapy','type'=>'filling','teeth'=>['24'],'source_visit_item_id'=>999];
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>$this->patient->id,'procedures'=>[$manual,$lab,$source],'clinical_procedure_draft'=>$lab,'clinical_draft_pending'=>true]);
    $page->set('mountedActions.0.data.patient_id',$other->id)->call('confirmClinicalPatientChange');
    expect($page->get('mountedActions.0.data.procedures'))->toBe([$manual])->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBeNull()
        ->and($page->get('mountedActions.0.data.clinical_draft_pending'))->toBeFalse()->and($work->fresh()->quantity)->toBe(14)->and(ClinicalRecord::count())->toBe(0);
});

test('Georgian required messages are localized and shown once after saving', function () {
    app()->setLocale('ka');
    $page=Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')->fillForm(['patient_id'=>null,'doctor_id'=>null,'treatment_date'=>null,'procedures'=>[]]);
    expect($page->instance()->getErrorBag()->isEmpty())->toBeTrue();
    $page->callMountedAction();$bag=$page->instance()->getErrorBag();
    $messages=collect($bag->getMessages())->flatten()->all();
    foreach(['აირჩიეთ პაციენტი.','აირჩიეთ ექიმი.','მიუთითეთ თარიღი.','დაამატეთ მინიმუმ ერთი პროცედურა.'] as $message) expect(array_count_values($messages)[$message] ?? 0)->toBe(1);
    expect(implode(' ',$messages))->not->toContain('The ');
    view()->share('errors',(new \Illuminate\Support\ViewErrorBag)->put('default',$bag));
    $component=$page->instance();$html=$component->getSchema($component->getMountedActionSchemaName())->toHtml();
    $dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$text=$dom->textContent;
    foreach(['აირჩიეთ პაციენტი.','აირჩიეთ ექიმი.','მიუთითეთ თარიღი.','დაამატეთ მინიმუმ ერთი პროცედურა.'] as $message) expect(substr_count($text,$message))->toBe(1);
});

test('clinical details exclude technical metadata while owner audit remains separately authorized', function () {
    $work=clinicalJob($this->patient,$this->doctor);$record=app(ClinicalRecordWriter::class)->save(clinicalFixation($this->patient,$this->doctor,$work));
    $reader=app(ClinicalHistoryReader::class);$entry=$reader->query()->firstOrFail();
    $clinical=app(\App\Services\ClinicalHistoryPresentation::class)->visit($reader->details($entry));
    $html=view('filament.clinical.details',compact('clinical'))->render();
    expect($html)->not->toContain('შესწორებების ისტორია')->not->toContain('წყაროს რაოდენობა')->not->toContain('ჩანაწერის ავტორი')->not->toContain('<th>მიმართულება</th>')
        ->and($clinical)->not->toHaveKeys(['author','created_at','updated_at','audits','modifier']);
    $this->actingAs(User::factory()->create(['role'=>User::ROLE_ASSISTANT]));
    expect(fn () => $reader->details($entry,null,null,true))->toThrow(AuthorizationException::class);
    $this->actingAs(User::factory()->create(['role'=>User::ROLE_OWNER]));
    expect(count($reader->details($entry,null,null,true)['audits']))->toBe(1)->and($record->audits()->count())->toBe(1);
});
