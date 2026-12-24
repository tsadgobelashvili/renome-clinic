<?php
namespace App\Services;

use App\Models\Patient;

/** Full patient history, using the same confirmed record exporter and PDF template. */
final class ClinicalPatientExport
{
    public function context(Patient $patient, ?array $keys=null): array
    {
        \Illuminate\Support\Facades\Gate::authorize('exportClinicalHistory',$patient);
        $patient=$patient->fresh();
        $contexts=[];$texts=[];$doctors=[];
        foreach(app(ClinicalExportSelection::class)->entries($patient,$keys)->reverse() as $entry){
            if(!isset($doctors[$entry->treating_doctor_key]))$doctors[$entry->treating_doctor_key]=[...($entry->treating_doctor?app(ClinicalExportNames::class)->resolve($entry->treating_doctor,true):['name'=>'','ready'=>false]),'original'=>$entry->treating_doctor?->full_name??'—'];
            $context=app(ClinicalRecordExport::class)->context($patient,$entry->entry_key,$doctors[$entry->treating_doctor_key]);
            $contexts[$entry->entry_key]=$context;$texts+=$context['texts'];
        }
        $names=app(ClinicalExportNames::class)->resolve($patient);
        return ['contexts'=>$contexts,'texts'=>$texts,'doctors'=>$doctors,'ready'=>$names['ready']&&collect($contexts)->every(fn($c)=>$c['ready']),'patientName'=>$names['name'],
            'fingerprint'=>hash('sha256',json_encode([$patient->getRawOriginal(),array_map(fn($c)=>$c['fingerprint'],$contexts)]))];
    }
    public function document(Patient $patient,array $input): array
    {
        $context=$this->context($patient,$input['record_keys']??null);
        abort_unless(hash_equals($context['fingerprint'],(string)($input['fingerprint']??'')),422,__('clinical.conflict'));
        validator($input,['confirmed'=>'required|accepted','patient_name'=>'required|string|max:200|regex:/^[\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]+$/u'])->validate();
        $document=app(ClinicalHistoryExportService::class)->document($patient,['language'=>'en','record_keys'=>array_keys($context['contexts'])]);$document['visits']=[];
        $document['patient']['name']=$input['patient_name'];
        $document['filename_name']=$input['patient_name'];
        foreach($context['contexts'] as $key=>$record){
            $part=app(ClinicalRecordExport::class)->document($patient,$key,'en',[...$input,'fingerprint'=>$record['fingerprint'],'doctor_name'=>$input['doctor_names'][$record['doctorId']]??$input['doctor_names'][$key]??'']);
            array_push($document['visits'],...$part['visits']);
        }
        return $document;
    }
}
