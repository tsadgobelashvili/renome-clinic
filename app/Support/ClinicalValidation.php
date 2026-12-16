<?php
namespace App\Support;

final class ClinicalValidation
{
    public static function make(array $data, array $rules)
    {
        $messages = array_fill_keys(['required', 'required_if', 'integer', 'numeric', 'array', 'string', 'in', 'distinct', 'exists', 'uuid', 'max', 'min', 'gt', 'accepted', 'prohibited', 'date_format', 'before_or_equal'], __('clinical.validation.invalid'));
        $messages += ['patient_id.required' => __('clinical.validation.patient'), 'doctor_id.required' => __('clinical.validation.doctor'),
            'treatment_date.required' => __('clinical.validation.date'), 'procedures.required' => __('clinical.validation.procedures'), 'procedures.min' => __('clinical.validation.procedures')];
        return validator($data, $rules, $messages);
    }
}
