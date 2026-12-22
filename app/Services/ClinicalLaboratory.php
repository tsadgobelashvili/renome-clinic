<?php
namespace App\Services;

use App\Models\ClinicalLabLink;
use App\Models\LabMainWork;
use App\Support\ClinicalCatalog;
use Illuminate\Support\Facades\Gate;

/** A clinical-only projection: never returns costs, payable quantities or technician data. */
final class ClinicalLaboratory
{
    public function discover(int|string|null $doctorId, int $patientId, ?int $excludeRecord = null, bool $manual = false, string $search = '', ?string $from = null, ?string $until = null, int $page = 1): array
    {
        Gate::authorize('create', \App\Models\ClinicalRecord::class);
        if (!$patientId) return [];
        $employeeId = str_starts_with((string)$doctorId, 'employee:') ? (int)substr($doctorId,9) : null;
        if(auth()->user()?->isClinicalUser() && $patientId)\Illuminate\Support\Facades\Gate::authorize('view',\App\Models\Patient::findOrFail($patientId));
        if (!$manual && !$patientId) return [];
        $patient = !$manual && $patientId ? \App\Models\Patient::findOrFail($patientId) : null;
        $query = LabMainWork::query()->select(['id','lab_case_id','material','quantity','shade'])
            ->whereHas('labCase', fn ($q) => $q->whereIn('status', ['open', 'completed'])
                ->when($doctorId, fn ($q) => $employeeId ? $q->where('assistant_employee_id',$employeeId) : $q->where('doctor_id',$doctorId)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clinical_lab_associations as a')->whereColumn('a.lab_main_work_id','lab_main_works.id')->where('a.patient_id','!=',$patientId))
            ->with(['labCase:id,patient_id,doctor_id,assistant_employee_id,external_patient_name,external_doctor_name,source,case_date,status',
                'labCase.patient:id,first_name,last_name,first_name_latin,last_name_latin,lab_display_name,birth_date', 'labCase.doctor:id,first_name,last_name,first_name_en,last_name_en', 'labCase.assistantEmployee']);
        if (!$manual) {
            $aliases = collect([$patient->full_name, trim($patient->first_name_latin.' '.$patient->last_name_latin), $patient->lab_display_name])
                ->filter(fn ($name) => filled($name))->map(fn ($name) => mb_strtolower(trim($name)))->unique()->values()->all();
            $query->where(fn ($q) => $q
                ->whereHas('labCase', fn ($c) => $c->where('patient_id', $patientId)
                    ->orWhere(fn ($external) => $external->whereNull('patient_id')->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(external_patient_name))'), $aliases)))
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('clinical_lab_associations as a')->whereColumn('a.lab_main_work_id', 'lab_main_works.id')->where('a.patient_id', $patientId)));
        }
        if (filled($from)) $query->whereHas('labCase', fn ($q) => $q->whereDate('case_date','>=',$from));
        if(auth()->user()?->isClinicalUser())$query->whereHas('labCase.patient');
        if (filled($until)) $query->whereHas('labCase', fn ($q) => $q->whereDate('case_date','<=',$until));
        if (filled($search)) {
            $term = '%'.mb_strtolower(trim($search)).'%';
            $query->where(function ($q) use ($term,$search) {
                // PostgreSQL integer IDs cannot be compared with patient names or material text.
                $jobNumber = ltrim(trim($search), '#');
                if (ctype_digit($jobNumber) && strlen($jobNumber) <= 18) {
                    $q->where('id', $jobNumber);
                }
                $q->orWhereRaw('LOWER(material) LIKE ?',[$term])
                    ->orWhereHas('labCase', function ($c) use ($term) {
                        $c->whereRaw("LOWER(COALESCE(external_patient_name,'') || ' ' || COALESCE(external_doctor_name,'')) LIKE ?",[$term])
                            ->orWhereHas('patient', fn ($p) => $p->searchForLab(trim($term,'%')))
                            ->orWhereHas('doctor', fn ($p) => $p->whereRaw("LOWER(first_name || ' ' || last_name || ' ' || COALESCE(first_name_en,'') || ' ' || COALESCE(last_name_en,'')) LIKE ?",[$term]))
                            ->orWhereHas('assistantEmployee', fn ($p) => $p->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?",[$term]));
                    });
                foreach (['zircon','pmma','other'] as $code) {
                    if (str_contains(mb_strtolower(__('clinical.materials.'.$code)),mb_strtolower(trim($search)))) $q->orWhere('material',$code);
                }
            });
        }
        $works = $query->orderByDesc(\App\Models\LabCase::select('case_date')->whereColumn('lab_cases.id','lab_main_works.lab_case_id'))->orderByDesc('id')->offset((max(1,$page)-1)*10)->limit(10)->get();
        $used = ClinicalLabLink::selectRaw('lab_main_work_id, stage, SUM(quantity) AS total')->whereIn('lab_main_work_id',$works->modelKeys())
            ->when($excludeRecord,fn ($q) => $q->whereNotIn('clinical_procedure_id',\App\Models\ClinicalProcedure::where('clinical_record_id',$excludeRecord)->select('id')))
            ->groupBy('lab_main_work_id','stage')->get()->keyBy(fn ($r) => $r->lab_main_work_id.'|'.$r->stage);
        $associations = \Illuminate\Support\Facades\DB::table('clinical_lab_associations')->whereIn('lab_main_work_id',$works->modelKeys())->pluck('patient_id','lab_main_work_id');
        return $works->mapWithKeys(fn ($w) => [$w->id => ['id'=>$w->id,'patient_id'=>(int)$w->labCase->patient_id,'patient_name'=>$w->labCase->patient_display,
            'doctor_key'=>$w->labCase->doctor_id ?: (($w->labCase->assistantEmployee?->is_active && $w->labCase->assistantEmployee?->show_in_clinical_doctor_list) ? 'employee:'.$w->labCase->assistant_employee_id : null),
            'birth_date'=>$w->labCase->patient?->birth_date?->format('d.m.Y'),'doctor_name'=>$w->labCase->doctor_display,
            'associated'=>(int)$associations->get($w->id) === $patientId && $patientId > 0,'material'=>__('clinical.materials.'.$w->material),'material_code'=>$w->material,'quantity'=>$w->quantity,'shade'=>$w->shade,
            'suggested_type'=>$w->material === 'pmma' ? 'temporary_fixation' : 'permanent_fixation','jaw'=>null,'case_date'=>$w->labCase->case_date?->format('d.m.Y'),
            'temporary_fixed'=>(int)($used->get($w->id.'|temporary')?->total ?? 0),'permanent_fixed'=>(int)($used->get($w->id.'|permanent')?->total ?? 0),
            'remaining'=>max(0,$w->quantity-(int)($used->get($w->id.'|permanent')?->total ?? 0))]])->all();
    }

    public function jobs(int $patientId, ?string $type = null, ?int $excludeRecord = null): array
    {
        if(auth()->user()?->isClinicalUser())Gate::authorize('view',\App\Models\Patient::findOrFail($patientId));
        Gate::authorize('viewAny', \App\Models\ClinicalRecord::class);
        $works = LabMainWork::query()->select(['id', 'lab_case_id', 'material', 'quantity'])
            ->whereHas('labCase', fn ($q) => $q->where('patient_id', $patientId)->whereIn('status', ['open', 'completed']))
            ->with(['labCase:id,patient_id,case_date,status'])->orderByDesc('id')->get();
        $used = ClinicalLabLink::query()->selectRaw('lab_main_work_id, stage, SUM(quantity) AS total')
            ->when($excludeRecord, fn ($q) => $q->whereNotIn('clinical_procedure_id',
                \App\Models\ClinicalProcedure::where('clinical_record_id', $excludeRecord)->select('id')))
            ->whereIn('lab_main_work_id', $works->modelKeys())->groupBy('lab_main_work_id', 'stage')->get()
            ->keyBy(fn ($row) => $row->lab_main_work_id.'|'.$row->stage);
        return $works->mapWithKeys(function ($work) use ($used, $type): array {
            $temporary = (int) ($used->get($work->id.'|temporary')?->total ?? 0);
            $permanent = (int) ($used->get($work->id.'|permanent')?->total ?? 0);
            $stage = $type ? ClinicalCatalog::stage($type) : ($work->material === 'pmma' ? 'temporary' : 'permanent');
            return [$work->id => ['id' => $work->id, 'lab_case_id' => $work->lab_case_id,
                'material' => __('clinical.materials.'.$work->material), 'quantity' => $work->quantity,
                'material_code' => $work->material, 'suggested_type' => $work->material === 'pmma' ? 'temporary_fixation' : 'permanent_fixation',
                'jaw' => null, 'completed_at' => null, 'case_date' => $work->labCase->case_date?->format('d.m.Y'),
                'temporary_fixed' => $temporary, 'permanent_fixed' => $permanent,
                'remaining' => max(0, $work->quantity - ($stage === 'temporary' ? $temporary : $permanent))]];
        })->all();
    }
}
