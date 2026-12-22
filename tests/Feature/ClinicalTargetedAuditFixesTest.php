<?php

use App\Filament\Pages\ClinicalHistory;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\User;
use App\Models\Visit;
use App\Services\ClinicalAccountManager;
use App\Services\ClinicalExportNames;
use App\Services\ClinicalPatientExport;
use App\Services\ClinicalRecordExport;
use App\Services\ClinicalRecordWriter;
use App\Services\ClinicalTherapySources;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-22 12:00:00');
    $this->owner = User::factory()->create(['role' => 'owner']);
    $this->actingAs($this->owner);
    $this->patient = Patient::create(['first_name' => 'Audit', 'last_name' => 'Patient', 'patient_group_id' => PatientGroup::clinicId()]);
    $this->doctor = Doctor::create(['first_name' => 'დემო', 'last_name' => 'ექიმი', 'specialties' => ['therapy']]);
    $this->otherDoctor = Doctor::create(['first_name' => 'Other', 'last_name' => 'Doctor', 'specialties' => ['therapy']]);
    // Deliberately share both the name and numeric ID. They are different identities.
    $this->employee = Employee::forceCreate(['id' => $this->doctor->id, 'first_name' => 'დემო', 'last_name' => 'ექიმი',
        'position_id' => EmployeePosition::where('name', 'Other')->sole()->id, 'is_active' => true, 'show_in_clinical_doctor_list' => true]);
});

function auditTherapySource(Patient $patient, Doctor $doctor, string $date = '2026-12-22'): array
{
    $visit = Visit::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => $date,
        'visit_type' => 'treatment', 'total_price' => 10, 'currency' => 'GEL']);
    $item = $visit->treatmentCaseItems()->create(['custom_service_name' => 'Cleaning', 'teeth' => '14', 'quantity' => 1, 'unit_price' => 10]);

    return [$visit, $item];
}

function auditClinicalInput(Patient $patient, int|string $doctor, array $procedures): array
{
    return ['patient_id' => $patient->id, 'doctor_id' => $doctor, 'treatment_date' => '2026-12-22',
        'request_key' => (string) Str::uuid(), 'procedures' => $procedures];
}

function auditFreshSession($test): void
{
    app('session')->invalidate();
    Auth::forgetGuards();
    $test->actingAs(User::findOrFail($test->owner->id));
}

test('therapy discovery matches canonical doctor identity for both patient groups', function (bool $israeli) {
    if ($israeli) {
        $this->patient->update(['patient_group_id' => PatientGroup::israelPartnerId()]);
    }
    [, $own] = auditTherapySource($this->patient, $this->doctor);
    [, $other] = auditTherapySource($this->patient, $this->otherDoctor);
    $otherPatient = Patient::create(['first_name' => 'Other', 'last_name' => 'Patient']);
    auditTherapySource($otherPatient, $this->doctor);
    $service = app(ClinicalTherapySources::class);
    expect(array_column($service->options($this->patient->id, $this->doctor->id), 'id'))->toBe([$own->id])
        ->and(array_column($service->options($this->patient->id, (string) $this->otherDoctor->id), 'id'))->toBe([$other->id])
        ->and($service->options($this->patient->id, 'employee:'.$this->employee->id))->toBe([])
        ->and($service->options($this->patient->id))->toBe([]);
})->with([false, true]);

test('forged incompatible therapy source selections remain rejected independently of discovery', function (bool $israeli, bool $employee) {
    if ($israeli) {
        $this->patient->update(['patient_group_id' => PatientGroup::israelPartnerId()]);
    }
    [$visit, $item] = auditTherapySource($this->patient, $this->doctor);
    $identity = $employee ? 'employee:'.$this->employee->id : $this->otherDoctor->id;
    $input = auditClinicalInput($this->patient, $identity, [['direction' => 'therapy', 'type' => 'cleaning', 'teeth' => ['14'], 'source_visit_item_id' => $item->id]]);
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    $item->delete();
    $visit->update(['treatment_notes' => 'Cleaning']);
    $input['procedures'][0] = ['direction' => 'therapy', 'type' => 'cleaning', 'source_visit_id' => $visit->id];
    expect(fn () => app(ClinicalRecordWriter::class)->save($input))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0);
})->with([false, true])->with([false, true]);

test('therapy discovery preserves linked-record correction exclusions dates cancellation and duplicates', function () {
    [$visit, $item] = auditTherapySource($this->patient, $this->doctor);
    $sourceBefore = $item->fresh()->getAttributes();
    $record = app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, $this->doctor->id,
        [['direction' => 'therapy', 'type' => 'cleaning', 'teeth' => ['14'], 'source_visit_item_id' => $item->id]]));
    $service = app(ClinicalTherapySources::class);
    expect($service->options($this->patient->id, $this->doctor->id))->toBe([])
        ->and(array_column($service->options($this->patient->id, $this->doctor->id, $record->id), 'id'))->toBe([$item->id]);
    $data = app(ClinicalRecordWriter::class)->formData($record);
    $data['notes'] = 'Reviewed correction';
    app(ClinicalRecordWriter::class)->save($data, $record->id);
    expect($item->fresh()->getAttributes())->toBe($sourceBefore);
    [$cancelled] = auditTherapySource($this->patient, $this->doctor);
    $cancelled->update(['cancelled_at' => now()]);
    auditTherapySource($this->patient, $this->doctor, '2026-12-23');
    expect($service->options($this->patient->id, $this->doctor->id))->toBe([]);
    $data['procedures'][0]['treatment_date'] = '2026-12-21';
    expect(fn () => app(ClinicalRecordWriter::class)->save($data, $record->id))->toThrow(ValidationException::class);
});

test('therapy doctor changes refresh options and clear staged sources while retaining independent procedures', function () {
    [, $first] = auditTherapySource($this->patient, $this->doctor);
    [, $second] = auditTherapySource($this->patient, $this->otherDoctor);
    $linked = ['direction' => 'therapy', 'type' => 'cleaning', 'source_visit_item_id' => $first->id];
    $manual = ['direction' => 'surgery', 'type' => 'check'];
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')
        ->fillForm(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id]);
    $page->set('mountedActions.0.data.procedures', [$linked, $manual])
        ->set('mountedActions.0.data.clinical_procedure_draft', $linked)
        ->set('mountedActions.0.data.clinical_draft_pending', true)
        ->set('mountedActions.0.data.doctor_id', $this->otherDoctor->id);
    expect($page->get('mountedActions.0.data.procedures'))->toBe([$manual])
        ->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBeNull()
        ->and($page->get('mountedActions.0.data.clinical_draft_pending'))->toBeFalse();
    $fields = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields();
    expect(array_column($fields['procedures']->getViewData()['workspaceConfig']['sources'], 'id'))->toBe([$second->id]);
    $page->set('mountedActions.0.data.doctor_id', 'employee:'.$this->employee->id);
    $fields = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields();
    expect($fields['procedures']->getViewData()['workspaceConfig']['sources'])->toBe([]);
});

test('confirmed patient changes refresh therapy options and clear stale staged selections', function () {
    [, $first] = auditTherapySource($this->patient, $this->doctor);
    $other = Patient::create(['first_name' => 'Another', 'last_name' => 'Patient']);
    [, $second] = auditTherapySource($other, $this->doctor);
    $page = Livewire::test(ClinicalHistory::class)->mountTableAction('addClinical')
        ->fillForm(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id]);
    $linked = ['direction' => 'therapy', 'type' => 'cleaning', 'source_visit_item_id' => $first->id];
    $page->set('mountedActions.0.data.procedures', [$linked])
        ->set('mountedActions.0.data.clinical_procedure_draft', $linked)
        ->set('mountedActions.0.data.patient_id', $other->id)->call('confirmClinicalPatientChange');
    expect($page->get('mountedActions.0.data.procedures'))->toBe([])
        ->and($page->get('mountedActions.0.data.clinical_procedure_draft'))->toBeNull();
    $fields = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields();
    expect(array_column($fields['procedures']->getViewData()['workspaceConfig']['sources'], 'id'))->toBe([$second->id]);
});

test('Employee English names persist across fresh sessions through both PDF confirmation paths', function (string $path, bool $israeli) {
    if ($israeli) {
        $this->patient->update(['patient_group_id' => PatientGroup::israelPartnerId()]);
    }
    $record = app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, 'employee:'.$this->employee->id,
        [['direction' => 'surgery', 'type' => 'check']]));
    $key = 'clinical-'.$record->id;
    $doctorKey = 'employee:'.$this->employee->id;
    $individual = route('patients.clinical-record.pdf', [$this->patient, $key, 'en']);
    $full = route('patients.clinical-history.pdf', ['patient' => $this->patient, 'language' => 'en']);
    $url = $path === 'individual' ? $individual : $full;
    $this->get($url)->assertOk()->assertSee('name="confirmed"', false);
    $context = $path === 'individual' ? app(ClinicalRecordExport::class)->context($this->patient, $key)
        : app(ClinicalPatientExport::class)->context($this->patient);
    $input = ['fingerprint' => $context['fingerprint'], 'confirmed' => 1, 'patient_name' => 'Audit Patient',
        ...($path === 'individual' ? ['doctor_name' => 'Confirmed Employee'] : ['doctor_names' => [$doctorKey => 'Confirmed Employee']])];
    $this->post($url, $input)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($this->employee->fresh()->first_name_en)->toBe('Confirmed')->and($this->employee->fresh()->last_name_en)->toBe('Employee')
        ->and($this->employee->fresh()->first_name)->toBe('დემო')->and($this->employee->fresh()->last_name)->toBe('ექიმი')
        ->and($this->doctor->fresh()->first_name_en)->toBeNull();
    auditFreshSession($this);
    expect((new ClinicalExportNames)->resolve(Employee::find($this->employee->id), true))->toBe(['name' => 'Confirmed Employee', 'ready' => true]);
    expect(app(ClinicalRecordExport::class)->context(Patient::find($this->patient->id), $key)['doctorName'])->toBe('Confirmed Employee')
        ->and(app(ClinicalPatientExport::class)->context(Patient::find($this->patient->id))['doctors'][$doctorKey]['name'])->toBe('Confirmed Employee');
    foreach ([$individual, $full] as $exportUrl) {
        $response = $this->get($exportUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect($response->getContent())->toStartWith('%PDF');
    }
})->with(['individual', 'full'])->with([false, true]);

test('regular Doctor English persistence is unaffected and never writes a coincident Employee identity', function (string $path) {
    $record = app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, $this->doctor->id,
        [['direction' => 'surgery', 'type' => 'check']]));
    $key = 'clinical-'.$record->id;
    $url = $path === 'individual' ? route('patients.clinical-record.pdf', [$this->patient, $key, 'en'])
        : route('patients.clinical-history.pdf', ['patient' => $this->patient, 'language' => 'en']);
    $context = $path === 'individual' ? app(ClinicalRecordExport::class)->context($this->patient, $key)
        : app(ClinicalPatientExport::class)->context($this->patient);
    $this->post($url, ['fingerprint' => $context['fingerprint'], 'confirmed' => true, 'patient_name' => 'Audit Patient',
        ...($path === 'individual' ? ['doctor_name' => 'Confirmed Doctor'] : ['doctor_names' => [$this->doctor->id => 'Confirmed Doctor']])])
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    auditFreshSession($this);
    expect($this->doctor->fresh()->first_name_en)->toBe('Confirmed')->and($this->doctor->fresh()->last_name_en)->toBe('Doctor')
        ->and($this->employee->fresh()->first_name_en)->toBeNull();
    $this->get($url)->assertHeader('Content-Type', 'application/pdf');
})->with(['individual', 'full']);

test('saved Employee names require explicit confirmation to change and Latin fallback stays available', function () {
    $this->employee->update(['first_name' => 'Latin', 'last_name' => 'Employee']);
    expect(app(ClinicalExportNames::class)->resolve($this->employee->fresh(), true))->toBe(['name' => 'Latin Employee', 'ready' => true]);
    $record = app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, 'employee:'.$this->employee->id,
        [['direction' => 'surgery', 'type' => 'check']]));
    $key = 'employee:'.$this->employee->id;
    $names = app(ClinicalExportNames::class);
    $names->remember($this->patient, [$key => 'Saved Employee'], ['confirmed' => true, 'patient_name' => 'Audit Patient']);
    expect(fn () => $names->remember($this->patient, [$key => 'Unconfirmed Change'], ['patient_name' => 'Audit Patient']))->toThrow(ValidationException::class);
    $url = route('patients.clinical-record.pdf', [$this->patient, 'clinical-'.$record->id, 'en']);
    $this->get($url.'?doctor_name=Unconfirmed+Change')->assertHeader('Content-Type', 'application/pdf');
    expect($this->employee->fresh()->first_name_en)->toBe('Saved');
    $names->remember($this->patient, [$key => 'Reviewed Employee'], ['confirmed' => true, 'patient_name' => 'Audit Patient']);
    expect($this->employee->fresh()->first_name_en)->toBe('Reviewed')->and($this->employee->fresh()->first_name)->toBe('Latin');
});

test('English name persistence rejects identities outside authorized patient history', function () {
    app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, $this->doctor->id, [['direction' => 'surgery', 'type' => 'check']]));
    $names = app(ClinicalExportNames::class);
    foreach ([$this->otherDoctor->id, 'employee:'.$this->employee->id] as $foreignIdentity) {
        expect(fn () => $names->remember($this->patient, [$foreignIdentity => 'Forged Name'], ['confirmed' => true, 'patient_name' => 'Audit Patient']))
            ->toThrow(HttpException::class);
    }
    expect($this->otherDoctor->fresh()->first_name_en)->toBeNull()->and($this->employee->fresh()->first_name_en)->toBeNull();
});

test('restricted clinical users keep Israeli-only therapy and PDF authorization', function () {
    auditTherapySource($this->patient, $this->doctor);
    $record = app(ClinicalRecordWriter::class)->save(auditClinicalInput($this->patient, 'employee:'.$this->employee->id, [['direction' => 'surgery', 'type' => 'check']]));
    $israeli = Patient::create(['first_name' => 'Allowed', 'last_name' => 'Patient', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    [, $allowed] = auditTherapySource($israeli, $this->doctor);
    $user = app(ClinicalAccountManager::class)->save($this->doctor, ['enabled' => true, 'email' => 'audit-clinical@example.test', 'password' => 'SyntheticPassword42']);
    $this->actingAs($user);
    $this->withSession(['clinical_session_version' => $user->clinicalAccess->session_version]);
    expect(array_column(app(ClinicalTherapySources::class)->options($israeli->id, $this->doctor->id), 'id'))->toBe([$allowed->id]);
    expect(fn () => app(ClinicalTherapySources::class)->options($this->patient->id, $this->doctor->id))->toThrow(ModelNotFoundException::class);
    $this->get(route('patients.clinical-record.pdf', [$this->patient, 'clinical-'.$record->id, 'en']))->assertNotFound();
    $this->get(route('patients.clinical-history.pdf', ['patient' => $this->patient, 'language' => 'en']))->assertNotFound();
    $this->get(route('patients.clinical-history.pdf', ['patient' => $israeli, 'language' => 'en']))->assertOk();
    expect(fn () => app(ClinicalExportNames::class)->remember($this->patient, ['employee:'.$this->employee->id => 'Forbidden Name'],
        ['confirmed' => true, 'patient_name' => 'Audit Patient']))->toThrow(AuthorizationException::class);
    expect($this->employee->fresh()->first_name_en)->toBeNull();
});
