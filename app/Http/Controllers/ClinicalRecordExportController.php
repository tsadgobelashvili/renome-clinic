<?php
namespace App\Http\Controllers;

use App\Models\Patient;
use App\Services\ClinicalRecordExport;
use App\Services\ClinicalHistoryExportService;
use Illuminate\Http\Request;

final class ClinicalRecordExportController extends Controller
{
    public function __invoke(Request $request, Patient $patient, string $entry, string $language, ClinicalRecordExport $export)
    {
        \Illuminate\Support\Facades\Gate::authorize('exportClinicalHistory', $patient);
        try {
            return $this->export($request, $patient, $entry, $language, $export);
        } catch (\Illuminate\Validation\ValidationException $error) {
            if (!$request->isMethod('get')) throw $error;
            return app(\App\Services\ClinicalExportFailure::class)->response($patient, $error, $entry);
        }
    }

    private function export(Request $request, Patient $patient, string $entry, string $language, ClinicalRecordExport $export)
    {
        abort_unless(in_array($language,['ka','en'],true),404);
        if ($language === 'en' && $request->isMethod('get')) {
            $context=$export->context($patient,$entry);
            if($context['ready'])return app(ClinicalHistoryExportService::class)->render($export->document($patient,$entry,'en',['fingerprint'=>$context['fingerprint'],'confirmed'=>true,'patient_name'=>$context['patientName'],'doctor_name'=>$context['doctorName']]));
            return response()->view('exports.clinical-english-preview', ['patient'=>$patient,'entry'=>$entry,'context'=>$context])
                ->header('Cache-Control','private, no-store')->header('Pragma','no-cache');
        }
        $nameContext=$language==='en'?$export->context($patient,$entry):null;
        $document=$export->document($patient,$entry,$language,$request->only(['fingerprint','confirmed','patient_name','doctor_name','translations']));
        if($language==='en'&&$request->isMethod('post')){
            app(\App\Services\ClinicalExportNames::class)->remember($patient,[$nameContext['doctorId']=>$request->input('doctor_name')],$request->all());
        }
        return app(ClinicalHistoryExportService::class)->render($document);
    }
}
