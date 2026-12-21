<?php

namespace App\Support;

use App\Models\Patient;

final class ClinicalPatientSearch
{
    public static function options(string $search): array
    {
        $terms = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return Patient::query()->where(function ($matches) use ($search, $terms): void {
            $matches->searchForClinic($search);
            if ($terms) $matches->orWhere(function ($aliases) use ($terms): void {
                foreach ($terms as $term) $aliases->whereRaw('LOWER(lab_display_name) LIKE ?', ['%'.mb_strtolower($term).'%']);
            });
        })->limit(30)->get(['id','first_name','last_name','birth_date'])
            ->mapWithKeys(fn (Patient $patient) => [$patient->id => self::label($patient)])->all();
    }

    public static function label(Patient $patient): string
    {
        return $patient->full_name.($patient->birth_date ? ' · '.$patient->birth_date->format('d.m.Y') : '');
    }
}
