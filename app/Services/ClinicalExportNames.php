<?php
namespace App\Services;

final class ClinicalExportNames
{
    public function resolve(object $person,bool $doctor=false): array
    {
        $first=$doctor?'first_name_en':'first_name_latin';$last=$doctor?'last_name_en':'last_name_latin';
        $original=trim($person->first_name.' '.$person->last_name);
        $verified=filled($person->$first ?? null)&&($person->$last ?? null)!==null?trim($person->$first.' '.$person->$last):'';
        if($verified==='')$verified=$this->latin($original)?$original:'';
        return ['name'=>$verified?:\App\Support\GeorgianNameTransliterator::transliterate($original),'ready'=>$verified!==''];
    }
    private function latin(string $name): bool {return $name!=='' && preg_match('/\p{Latin}/u',$name) && preg_match('/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u',$name);}
    public function remember(\App\Models\Patient $patient,array $doctors,array $input): void
    {
        \Illuminate\Support\Facades\Gate::authorize('exportClinicalHistory',$patient);
        // GETs never persist names. Every write requires explicit confirmation.
        validator($input, ['confirmed'=>'required|accepted',
            'patient_name'=>'required|string|max:200|regex:/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u'])->validate();
        $allowed = app(ClinicalExportSelection::class)->entries($patient)->map(fn ($entry) => (string) $entry->treating_doctor_key)->all();
        foreach ($doctors as $id => $name) {
            abort_unless(in_array((string) $id, $allowed, true), 422);
            validator(['doctor_name'=>$name], ['doctor_name'=>'required|string|max:200|regex:/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u'])->validate();
        }
        \Illuminate\Support\Facades\DB::transaction(function()use($patient,$doctors,$input){
            $parts=preg_split('/\s+/',trim($input['patient_name']),2);
            \App\Models\Patient::whereKey($patient->id)->update(['first_name_latin'=>$parts[0],'last_name_latin'=>$parts[1]??'']);
            foreach($doctors as $id=>$name){
                if (preg_match('/^employee:([1-9][0-9]*)$/D', (string) $id, $match)) {
                    $person = \App\Models\Employee::query()->lockForUpdate()->findOrFail($match[1]);
                } else {
                    abort_unless(preg_match('/^[1-9][0-9]*$/D', (string) $id), 422);
                    $person = \App\Models\Doctor::query()->lockForUpdate()->findOrFail($id);
                }
                $parts=preg_split('/\s+/',trim($name),2);
                validator(['doctor_name'=>$parts[0],'doctor_last_name'=>$parts[1]??''],['doctor_name'=>'string|max:100','doctor_last_name'=>'string|max:100'],['max'=>__('clinical.translation_required')])->validate();
                $person->newQuery()->whereKey($person->id)->update(['first_name_en'=>$parts[0],'last_name_en'=>$parts[1]??'']);}
        });
    }
}
