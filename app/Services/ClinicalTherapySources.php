<?php
namespace App\Services;

use App\Models\ClinicalRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ClinicalTherapySources
{
    public function eligible(int $patientId)
    {
        Gate::authorize('viewAny', ClinicalRecord::class);
        if(auth()->user()?->isClinicalUser() && $patientId)Gate::authorize('view',\App\Models\Patient::findOrFail($patientId));
        return app(ClinicalHistoryReader::class)->therapyItems(DB::table('visit_treatment_cases as i'), false)
            ->join('visits as v', 'v.id', '=', 'i.visit_id')->where('v.patient_id', $patientId)
            ->whereNull('v.cancelled_at')->where('v.visit_type', 'treatment')->whereDate('v.visit_date', '<=', today()->toDateString());
    }

    public function options(int $patientId, ?int $recordId = null): array
    {
        return $this->eligible($patientId)->leftJoin('treatment_cases as tc', 'tc.id', '=', 'i.treatment_case_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clinical_procedures as cp')->whereColumn('cp.source_visit_item_id', 'i.id')
                ->when($recordId, fn ($q) => $q->where('cp.clinical_record_id', '!=', $recordId)))
            ->orderByDesc('v.visit_date')->get(['i.id', 'i.visit_id', 'i.teeth', 'i.quantity', 'i.custom_service_name', 'i.comment', 'tc.name', 'v.visit_date', 'v.doctor_id'])
            ->map(fn ($i) => ['id' => $i->id, 'doctor_id' => $i->doctor_id, 'date' => substr($i->visit_date, 0, 10),
                'label' => '#'.$i->visit_id.' · '.substr($i->visit_date, 0, 10).' · '.app(ClinicalTherapyProjection::class)->describe($i)['label'],
                'teeth' => app(ClinicalTherapyProjection::class)->describe($i)['teeth'], 'inferred'=>app(ClinicalTherapyProjection::class)->describe($i)['inferred'], 'quantity' => $i->quantity])->all();
    }
}
