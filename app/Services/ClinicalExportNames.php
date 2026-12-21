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
        \Illuminate\Support\Facades\DB::transaction(function()use($patient,$doctors,$input){
            $parts=preg_split('/\s+/',trim($input['patient_name']),2);
            \App\Models\Patient::whereKey($patient->id)->update(['first_name_latin'=>$parts[0],'last_name_latin'=>$parts[1]??'']);
            foreach($doctors as $id=>$name){if(str_starts_with((string)$id,'employee:'))continue;$parts=preg_split('/\s+/',trim($name),2);
                validator(['doctor_name'=>$parts[0],'doctor_last_name'=>$parts[1]??''],['doctor_name'=>'string|max:100','doctor_last_name'=>'string|max:100'],['max'=>__('clinical.translation_required')])->validate();
                \App\Models\Doctor::whereKey($id)->update(['first_name_en'=>$parts[0],'last_name_en'=>$parts[1]??'']);}
        });
    }
}
