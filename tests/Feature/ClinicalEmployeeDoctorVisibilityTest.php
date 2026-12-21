<?php

use App\Filament\Pages\ClinicalHistory;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Models\ClinicalRecord;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\Patient;
use App\Models\User;
use App\Services\ClinicalHistoryReader;
use App\Services\ClinicalPatientExport;
use App\Services\ClinicalRecordWriter;
use App\Support\ClinicalDoctorOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->employee = Employee::create([
        'first_name' => 'Clinical', 'last_name' => 'Employee', 'is_active' => true,
        'position_id' => EmployeePosition::where('name', 'Other')->sole()->id,
    ])->fresh();
    $this->patient = Patient::create(['first_name' => 'Clinical', 'last_name' => 'Patient']);
    $this->input = [
        'patient_id' => $this->patient->id, 'doctor_id' => 'employee:'.$this->employee->id,
        'treatment_date' => today()->toDateString(), 'request_key' => (string) Str::uuid(),
        'direction' => 'surgery', 'procedures' => [['type' => 'extraction', 'teeth' => ['14']]],
    ];
});

test('clinical employee visibility defaults off and is independent from laboratory visibility and accounts', function () {
    $employee = $this->employee;
    $key = 'employee:'.$employee->id;
    $original = $employee->getAttributes();
    $doctors = Doctor::count();
    expect($employee->show_in_clinical_doctor_list)->toBeFalse()
        ->and(ClinicalDoctorOptions::options())->not->toHaveKey($key);

    Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])
        ->fillForm(['show_in_clinical_doctor_list' => true])->call('save')->assertHasNoFormErrors();
    expect(ClinicalDoctorOptions::options())->toHaveKey($key)
        ->and($employee->fresh()->show_in_lab_doctor_list)->toBeFalse()
        ->and($employee->fresh()->position_id)->toBe($original['position_id'])
        ->and($employee->fresh()->user_id)->toBeNull()
        ->and(Doctor::count())->toBe($doctors);

    $employee->refresh()->update(['show_in_lab_doctor_list' => true, 'show_in_clinical_doctor_list' => false]);
    expect(ClinicalDoctorOptions::options())->not->toHaveKey($key)
        ->and($employee->fresh()->show_in_lab_doctor_list)->toBeTrue();
    $employee->update(['show_in_clinical_doctor_list' => true]);
    $employee->update(['show_in_lab_doctor_list' => false]);
    expect(ClinicalDoctorOptions::options())->toHaveKey($key);
});

test('employee selection uses the existing identity and survives disabling in history corrections filters and exports', function () {
    $this->employee->update(['show_in_clinical_doctor_list' => true]);
    // Numeric IDs can overlap without confusing a doctor with an employee.
    $doctor = Doctor::create(['first_name' => 'Existing', 'last_name' => 'Doctor']);
    $count = Doctor::count();
    Livewire::test(ClinicalHistory::class)->callTableAction('addClinical', data: $this->input)->assertHasNoTableActionErrors();
    $record = ClinicalRecord::sole();
    expect($record->doctor_id)->toBeNull()->and($record->treating_employee_id)->toBe($this->employee->id)
        ->and(Doctor::count())->toBe($count);
    $this->employee->update(['show_in_clinical_doctor_list' => false, 'is_active' => false]);
    $key = 'employee:'.$this->employee->id;
    expect(ClinicalDoctorOptions::options())->not->toHaveKey($key)
        ->and(ClinicalDoctorOptions::options(false, $record->id))->toHaveKey($key);

    $reader = app(ClinicalHistoryReader::class);
    $entry = $reader->query($this->patient->id)->sole();
    expect($reader->details($entry)['doctor'])->toBe($this->employee->full_name);
    Livewire::test(ClinicalHistory::class)->filterTable('doctor_id', $key)->assertCanSeeTableRecords([$entry]);
    Livewire::test(ClinicalHistory::class)->filterTable('doctor_id', $doctor->id)->assertCanNotSeeTableRecords([$entry]);
    $writer = app(ClinicalRecordWriter::class);
    $form = $writer->formData($record);
    $form['notes'] = 'Historical correction';
    $corrected = $writer->save($form, $record->id);
    expect($corrected->treating_employee_id)->toBe($this->employee->id)
        ->and($corrected->audits()->latest('id')->first()->after['treating_employee_id'])->toBe($this->employee->id);

    $export = app(ClinicalPatientExport::class);
    $context = $export->context($this->patient);
    expect($context['doctors'])->toHaveKey($key);
    $document = $export->document($this->patient, [
        'fingerprint' => $context['fingerprint'], 'confirmed' => true,
        'patient_name' => $context['patientName'], 'doctor_names' => [$key => 'Clinical Employee'],
    ]);
    expect($document['visits'][0]['doctor'])->toBe('Clinical Employee');
    expect(fn () => $this->employee->delete())->toThrow(ValidationException::class);
});

test('disabled inactive and forged employee identities are rejected for new clinical records', function () {
    $writer = app(ClinicalRecordWriter::class);
    expect(fn () => $writer->save($this->input))->toThrow(ValidationException::class);
    $this->employee->update(['show_in_clinical_doctor_list' => true, 'is_active' => false]);
    expect(fn () => $writer->save($this->input))->toThrow(ValidationException::class);
    expect(fn () => $writer->save([...$this->input, 'doctor_id' => 'employee:999999']))->toThrow(ValidationException::class);
    expect(fn () => $writer->save([...$this->input, 'doctor_id' => 'employee:1abc']))->toThrow(ValidationException::class);
    expect(ClinicalRecord::count())->toBe(0);
});
