<?php
namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Local, read-only export of exactly the entry opened in the shared modal. */
final class ClinicalRecordExport
{
    public function context(Patient $patient, string $key, ?array $doctorNames = null): array
    {
        Gate::authorize('exportClinicalHistory', $patient);
        $patient = $patient->fresh();
        $reader = app(ClinicalHistoryReader::class);
        $entry = $reader->query($patient->id)->where('entry_key', $key)->firstOrFail();
        $raw = $reader->details($entry, $patient->id);
        if (collect($raw['procedures'])->contains(fn ($p) => !empty($p['source_changed']))) throw ValidationException::withMessages(['procedures'=>__('clinical.confirm_inferred')]);
        $entry->load('doctor');
        $texts = [];
        $add = function ($value) use (&$texts): void {
            if (is_string($value) && preg_match('/[\x{10A0}-\x{10FF}\x{1C90}-\x{1CBF}]/u', $value)) $texts[hash('sha256',$value)] = $value;
        };
        $add($raw['notes'] ?? null); $add($raw['recommendations'] ?? null);
        $presenter = app(ClinicalHistoryPresentation::class);
        foreach ($raw['procedures'] as $procedure) {
            foreach (['notes','description','location','implant_sizes'] as $field) $add($procedure['details'][$field] ?? null);
            if (isset($procedure['details']['material'])) $add($presenter->material($procedure['details']['material'], 'en'));
            if (!isset($procedure['type'])) {
                $known = $procedure['label'] === __('clinical.endodontics',[],'ka') || collect(\App\Support\ClinicalCatalog::PROCEDURES)->flatten()->contains(fn ($code) => __('clinical.procedures.'.$code, [], 'ka') === $procedure['label']);
                if (!$known) $add($procedure['label']);
            }
            foreach ($procedure['lab_links'] as $link) {
                $add($link['snapshot']['notes'] ?? null);
                $add($presenter->material($link['snapshot']['material'], 'en'));
            }
        }
        $patientNames=app(ClinicalExportNames::class)->resolve($patient);$patientName=$patientNames['name'];
        $doctor = $entry->treating_doctor;
        $doctorNames??=$doctor?app(ClinicalExportNames::class)->resolve($doctor,true):['name'=>'','ready'=>false];$doctorName=$doctorNames['name'];
        return compact('raw','texts','patientName','doctorName') + ['doctorId'=>$entry->treating_doctor_key,'ready'=>$patientNames['ready']&&$doctorNames['ready']&&!$texts,'fingerprint'=>hash('sha256',json_encode([$raw,$patient->getRawOriginal(),$doctor?->getRawOriginal()], JSON_THROW_ON_ERROR))];
    }

    public function document(Patient $patient, string $key, string $language, array $input = []): array
    {
        abort_unless(in_array($language,['ka','en'],true),422);
        $context = $this->context($patient,$key); $raw = $context['raw'];
        $name = $patient->full_name;
        if ($language === 'en') {
            $rules = ['fingerprint'=>'required|string','confirmed'=>'required|accepted',
                'patient_name'=>'required|string|max:200|regex:/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u',
                'doctor_name'=>'required|string|max:200|regex:/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u', 'translations'=>'nullable|array'];
            foreach ($context['texts'] as $id=>$source) $rules['translations.'.$id] = 'required|string|max:10000|not_regex:/[\x{10A0}-\x{10FF}\x{1C90}-\x{1CBF}]/u';
            $data = validator($input,$rules,array_fill_keys(['required','accepted','regex','not_regex'],__('clinical.translation_required')))->validate();
            if (!hash_equals($context['fingerprint'],$data['fingerprint'])) throw ValidationException::withMessages(['fingerprint'=>__('clinical.conflict')]);
            $replace = function ($value) use (&$replace,$context,$data) {
                if (is_array($value)) {
                    foreach ($value as $key=>$item) $value[$key]=in_array($key,['manufacturer_name','graft_name','shade','cement'],true) ? $item : $replace($item);
                    return $value;
                }
                return is_string($value) && isset($context['texts'][hash('sha256',$value)]) ? $data['translations'][hash('sha256',$value)] : $value;
            };
            $raw = $replace($raw); $raw['translation_confirmed'] = true;
            $raw['doctor'] = $data['doctor_name']; $name = $data['patient_name'];
        }
        $visit = app(ClinicalHistoryPresentation::class)->visit($raw,$language,true);
        if ($language === 'en') {
            $visit['translation_confirmed'] = true;
            // Unknown catalog names were manually translated, not original-language labels.
            foreach ($visit['procedures'] as &$row) $row['procedure'] = str_replace(' ('.__('clinical.original_text',[],'en').')','',$row['procedure']);
            unset($row);
        }
        unset($visit['patient']);
        return ['filename_name'=>$language === 'en' ? $data['patient_name'] : $context['patientName'], 'language'=>$language,'patient'=>['name'=>$name,'number'=>$patient->formatted_patient_number,'birth_date'=>$patient->birth_date?->format('d.m.Y')],
            'visits'=>[$visit], 'labels'=>__('clinical',[],$language),'period'=>'all'];
    }
}
