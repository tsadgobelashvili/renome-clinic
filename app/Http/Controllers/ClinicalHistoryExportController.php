<?php
namespace App\Http\Controllers;

use App\Models\Patient;
use App\Services\ClinicalHistoryExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ClinicalHistoryExportController extends Controller
{
    public function __invoke(Request $request, Patient $patient, ClinicalHistoryExportService $exporter): \Illuminate\Http\Response
    {
        Gate::authorize('exportClinicalHistory', $patient);
        try {
            return $this->export($request, $patient, $exporter);
        } catch (\Illuminate\Validation\ValidationException $error) {
            if (!$request->isMethod('get')) throw $error;
            return app(\App\Services\ClinicalExportFailure::class)->response($patient, $error);
        }
    }

    private function export(Request $request, Patient $patient, ClinicalHistoryExportService $exporter): \Illuminate\Http\Response
    {
        Gate::authorize('exportClinicalHistory', $patient);
        validator($request->all(),['selection'=>'nullable|uuid','record_keys'=>'sometimes|required|array|min:1','record_keys.*'=>'required|string|max:100|distinct'])->validate();
        if($request->filled('selection')){
            $ticket=session('clinical_export_selection.'.$request->input('selection'));
            abort_unless($ticket && (int)$ticket['patient_id']===$patient->id,422,'არჩეული ჩანაწერები აღარ არის ხელმისაწვდომი.');
            $request->merge(['record_keys'=>$ticket['keys']]);
        }
        $keys=$request->input('record_keys');
        if($keys!==null)app(\App\Services\ClinicalExportSelection::class)->entries($patient,$keys);
        if($request->input('language')==='en'){
            $service=app(\App\Services\ClinicalPatientExport::class);
            $context=$service->context($patient,$keys);
            if($request->isMethod('get')){
                if($context['ready'])return $exporter->render($service->document($patient,['record_keys'=>$keys,'fingerprint'=>$context['fingerprint'],'confirmed'=>true,'patient_name'=>$context['patientName'],'doctor_names'=>array_map(fn($d)=>$d['name'],$context['doctors'])]));
                return response()->view('exports.clinical-english-preview',['patient'=>$patient,'context'=>$context,'fullHistory'=>true,'recordKeys'=>$keys])->header('Cache-Control','private, no-store');
            }
            $document=$service->document($patient,$request->only(['record_keys','fingerprint','confirmed','patient_name','doctor_names','translations']));
            app(\App\Services\ClinicalExportNames::class)->remember($patient,array_intersect_key($request->input('doctor_names',[]),$context['doctors']),$request->all());
            return $exporter->render($document);
        }
        return $exporter->pdf($patient, $request->only(['record_keys','language','period','from','until']));
    }
}
