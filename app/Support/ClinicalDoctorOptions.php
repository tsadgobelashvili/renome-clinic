<?php

namespace App\Support;

use App\Models\Doctor;
use App\Models\Employee;

final class ClinicalDoctorOptions
{
    public static function options(bool $historical = false, ?int $recordId = null): array
    {
        $doctors = Doctor::orderBy('first_name')->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Doctor $doctor) => [$doctor->id => $doctor->full_name])->all();
        $employees = Employee::query()->where(fn ($query) => $query
            ->where(fn ($query) => $query->where('is_active', true)->where('show_in_clinical_doctor_list', true))
            ->when($historical, fn ($query) => $query->orWhereHas('clinicalRecords'))
            ->when($recordId, fn ($query) => $query->orWhereHas('clinicalRecords', fn ($records) => $records->whereKey($recordId))))
            ->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn (Employee $employee) => ['employee:'.$employee->id => $employee->full_name])->all();

        return $doctors + $employees;
    }

    public static function label($value): ?string
    {
        return str_starts_with((string) $value, 'employee:')
            ? Employee::find(substr($value, 9))?->full_name
            : Doctor::find($value)?->full_name;
    }
}
