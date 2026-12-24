<?php

use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\LabTechnicians\Pages\ViewLabTechnician;
use App\Models\{Employee, EmployeePosition, User, Patient, PatientGroup, Doctor, ClinicalRecord};
use App\Services\{ClinicalAccountManager, ClinicalRecordWriter};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Gate, Hash};
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create(['role' => 'owner']);
    $this->actingAs($this->owner);
    $this->employee = Employee::create([
        'first_name' => 'Synthetic', 'last_name' => 'Coordinator', 'is_active' => true,
        'position_id' => EmployeePosition::create(['name' => 'ისრაელის პაციენტების კოორდინატორი', 'is_active' => true, 'is_technician' => false])->id,
        'show_in_clinical_doctor_list' => false,
    ]);
});

test('Owner can use existing modal for any active employee with opt in access and eight character password', function (bool $technician) {
    if ($technician) {
        $this->employee->update(['position_id' => EmployeePosition::where('name', 'Technician')->sole()->id]);
    }
    $unchanged = $this->employee->fresh()->only(['position_id', 'salary_type', 'salary_active', 'show_in_clinical_doctor_list']);
    $manager = app(ClinicalAccountManager::class);
    expect($manager->eligible($this->employee))->toBeTrue()->and($manager->access($this->employee))->toBeNull();
    $page = Livewire::test($technician ? ViewLabTechnician::class : ViewEmployee::class, ['record' => $this->employee->id])
        ->mountAction('clinicalAccount')->assertActionMounted('clinicalAccount');
    $page->assertSchemaStateSet(['enabled' => false]);
    $page->setActionData(['enabled' => false, 'email' => 'coordinator@example.test', 'password' => 'Pass1234'])
        ->callMountedAction()->assertHasNoActionErrors();
    $user = User::findOrFail($manager->access($this->employee)->user_id);
    expect($user->hasClinicalAccess())->toBeFalse()->and(Hash::check('Pass1234', $user->password))->toBeTrue();
    $hash = $user->password;
    $page->mountAction('clinicalAccount')->setActionData(['enabled' => true, 'email' => $user->email, 'password' => ''])
        ->callMountedAction()->assertHasNoActionErrors();
    expect($user->fresh()->hasClinicalAccess())->toBeTrue()->and($user->fresh()->password)->toBe($hash)
        ->and($user->role)->toBe(User::ROLE_CLINICAL)->and($this->employee->fresh()->only(array_keys($unchanged)))->toBe($unchanged);
    $manager->save($this->employee, ['enabled' => false, 'email' => $user->email, 'password' => '']);
    expect($user->fresh()->hasClinicalAccess())->toBeFalse();
})->with([false, true]);

test('coordinator receives only existing restricted clinical capabilities', function () {
    $israel = Patient::create(['first_name' => 'Allowed', 'last_name' => 'Synthetic', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    $clinic = Patient::create(['first_name' => 'Hidden', 'last_name' => 'Synthetic', 'patient_group_id' => PatientGroup::clinicId()]);
    $doctor = Doctor::create(['first_name' => 'Treating', 'last_name' => 'Synthetic', 'is_active' => true]);
    $data = ['patient_id' => $israel->id, 'doctor_id' => $doctor->id, 'treatment_date' => today()->toDateString(),
        'request_key' => (string) Str::uuid(), 'procedures' => [['direction' => 'therapy', 'type' => 'check']]];
    $writer = app(ClinicalRecordWriter::class);
    $other = $writer->save([...$data, 'treatment_date' => today()->subDay()->toDateString()]);
    $user = app(ClinicalAccountManager::class)->save($this->employee, ['enabled' => true, 'email' => 'restricted@example.test', 'password' => 'Pass1234']);
    $this->actingAs($user)->withSession(['clinical_session_version' => $user->clinicalAccess->session_version]);
    expect(Patient::pluck('id')->all())->toBe([$israel->id]);
    $own = $writer->save([...$data, 'request_key' => (string) Str::uuid()]);
    expect(Gate::allows('create', ClinicalRecord::class))->toBeTrue()->and(Gate::allows('update', $own))->toBeTrue()
        ->and(Gate::allows('update', $other))->toBeFalse()->and(Gate::allows('view', $clinic))->toBeFalse()
        ->and(Gate::allows('exportClinicalHistory', $israel))->toBeTrue();
    $response = app(\App\Http\Responses\LoginResponse::class)->toResponse(request());
    expect($response->getTargetUrl())->toContain('clinical-history');
    foreach (['/finance', '/cashbox', '/employees', '/users', '/lab-cases'] as $url) {
        $this->get($url)->assertForbidden();
    }
    $this->employee->update(['is_active' => false]);
    expect($user->fresh()->hasClinicalAccess())->toBeFalse();
});

test('inactive employees and non Owners cannot be granted clinical access', function () {
    $manager = app(ClinicalAccountManager::class);
    $input = ['enabled' => true, 'email' => 'blocked@example.test', 'password' => 'Pass1234'];
    $stale = $this->employee->replicate();
    $stale->id = $this->employee->id;
    $this->employee->update(['is_active' => false]);
    expect($manager->eligible($this->employee))->toBeFalse();
    expect(fn () => $manager->save($stale, $input))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $this->employee->update(['is_active' => true]);
    $this->actingAs(User::factory()->create(['role' => 'administrator']));
    expect(fn () => $manager->save($this->employee, $input))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($manager->access($this->employee))->toBeNull();
});
