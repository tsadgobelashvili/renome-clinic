<?php
namespace App\Services;

use App\Models\ClinicalHistoryEntry;
use App\Models\ClinicalRecord;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ClinicalHistoryReader
{
    public function query(?int $patientId = null, ?string $tooth = null): Builder
    {
        Gate::authorize('viewAny', ClinicalRecord::class);
        abort_unless($tooth === null || isset(\App\Support\ClinicalCatalog::teeth()[$tooth]), 422);
        $date = $this->procedureDateExpression();
        $clinical = DB::table('clinical_records as c')->join('clinical_procedures as cp','cp.clinical_record_id','=','c.id')
            ->selectRaw("'clinical-' || CAST(c.id AS VARCHAR) || CASE WHEN {$date} = SUBSTR(CAST(c.treatment_date AS VARCHAR),1,10) THEN '' ELSE '-' || {$date} END AS entry_key,
            c.id AS source_id, 'clinical' AS source, c.patient_id, c.doctor_id, c.treating_employee_id, {$date} AS treatment_date, c.direction, c.summary, c.created_by")
            ->groupBy('c.id','c.patient_id','c.doctor_id','c.treating_employee_id','c.treatment_date','c.direction','c.summary','c.created_by')->groupByRaw($date);
        if ($tooth) { $clinical->whereJsonContains('cp.details->teeth', $tooth); }
        $therapy = DB::table('visits as v')->whereNull('v.cancelled_at')->where('v.visit_type', 'treatment')
            ->whereDate('v.visit_date', '<=', today()->toDateString())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('clinical_procedures as linked')->whereRaw(DB::connection()->getDriverName() === 'pgsql'
                ? "CAST(COALESCE(linked.details->>'source_visit_id','0') AS BIGINT) = v.id" : "CAST(COALESCE(json_extract(linked.details, '$.source_visit_id'),0) AS INTEGER) = v.id"))
            ->where(fn ($q) => $q->whereExists(fn ($q) => $this->therapyItems($q->from('visit_treatment_cases as i'), true, $tooth)
                ->whereColumn('i.visit_id', 'v.id')->selectRaw('1'))
                ->orWhere(fn ($q) => $q->whereNotExists(fn ($i) => $i->selectRaw('1')->from('visit_treatment_cases as i')->whereColumn('i.visit_id','v.id'))
                    ->whereNotNull('v.treatment_notes')->where('v.treatment_notes','!=','')
                    ->whereExists(fn ($d) => $d->selectRaw('1')->from('doctors as treating')->whereColumn('treating.id','v.doctor_id')->whereJsonContains('treating.specialties','therapy'))));
        $aggregate = DB::connection()->getDriverName() === 'pgsql' ? 'STRING_AGG' : 'GROUP_CONCAT';
        $summary = $this->therapyItems(DB::table('visit_treatment_cases as i'), true, $tooth)->leftJoin('treatment_cases as tc', 'tc.id', '=', 'i.treatment_case_id')
            ->whereColumn('i.visit_id', 'v.id')->selectRaw("{$aggregate}(COALESCE(tc.name, i.custom_service_name, '') || ' ×' || CAST(i.quantity AS VARCHAR), ', ')");
        $therapy->selectRaw("'visit-' || CAST(v.id AS VARCHAR) AS entry_key, v.id AS source_id, 'visit' AS source,
            v.patient_id, v.doctor_id, NULL AS treating_employee_id, SUBSTR(CAST(v.visit_date AS VARCHAR),1,10) AS treatment_date, 'therapy' AS direction")
            ->selectSub($summary, 'summary')->selectRaw('NULL AS created_by');
        return ClinicalHistoryEntry::query()->fromSub($clinical->unionAll($therapy), 'clinical_history')
            ->when(auth()->user()?->isClinicalUser(),fn($q)=>$q->whereIn('patient_id',\App\Models\Patient::query()->select('id')))
            ->when($patientId, fn ($q) => $q->where('patient_id', $patientId))
            ->with(['treatingEmployee:id,first_name,last_name,first_name_en,last_name_en', 'patient:id,first_name,last_name,patient_number', 'doctor:id,first_name,last_name,first_name_en,last_name_en', 'author:id,name',
                'clinicalRecord.procedures' => fn ($q) => $q->when($tooth, fn ($q) => $q->whereJsonContains('details->teeth', $tooth)),
                'clinicalRecord.procedures.labLinks']);
    }

    public function fullPatientDetails(\App\Models\Patient $patient): array
    {
        Gate::authorize('view', $patient);
        $entries = $this->query($patient->id)->orderByDesc('treatment_date')->orderByDesc('source_id')->orderBy('entry_key')->get();
        $entries->loadMissing(['clinicalRecord.patient', 'clinicalRecord.modifier:id,name']);
        return $entries->map(fn ($entry) => $this->presentDetails($entry))->all();
    }

    public function procedureDateExpression(): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? "COALESCE(cp.details->>'treatment_date', SUBSTR(CAST(c.treatment_date AS VARCHAR),1,10))"
            : "COALESCE(json_extract(cp.details, '$.treatment_date'), SUBSTR(CAST(c.treatment_date AS VARCHAR),1,10))";
    }

    public function therapyItems($query, bool $unlinkedOnly = true, ?string $tooth = null)
    {
        return $query->when($unlinkedOnly, fn ($q) => $q->whereNotExists(fn ($link) => $link->selectRaw('1')->from('clinical_procedures as cp')->whereColumn('cp.source_visit_item_id', 'i.id')))
            ->when($tooth, fn ($q) => \App\Support\ClinicalToothNumbers::constrainLegacy($q, $tooth))
            ->where(function ($q): void {
            $q->whereExists(fn ($catalog) => $catalog->selectRaw('1')->from('treatment_cases as category')
                ->whereColumn('category.id', 'i.treatment_case_id')->where('category.category', 'therapy'))
                ->orWhere(fn ($manual) => $manual->whereNull('i.treatment_case_id')->where(fn ($q) => $q->whereNotNull('i.custom_service_name')->orWhereNotNull('i.teeth')->orWhereNotNull('i.comment'))
                    ->whereExists(fn ($doctor) => $doctor->selectRaw('1')->from('visits as manual_visit')
                        ->join('doctors as treating', 'treating.id', '=', 'manual_visit.doctor_id')
                        ->whereColumn('manual_visit.id', 'i.visit_id')->whereJsonContains('treating.specialties', 'therapy')));
        });
    }

    public function details(ClinicalHistoryEntry $entry, ?int $patientId = null, ?string $tooth = null, bool $includeAudit = false): array
    {
        Gate::authorize('viewAny', ClinicalRecord::class);
        // Re-resolve from the authorized reader; do not trust serialized source or patient IDs.
        $entry = $this->query($patientId, $tooth)->where('entry_key', $entry->entry_key)->firstOrFail();
        return $this->presentDetails($entry, $tooth, $includeAudit);
    }

    /** Resolve all identifiers through the authorized reader before presenting a batch. */
    public function detailsForEntries(\App\Models\Patient $patient, array $keys): array
    {
        if (!$keys) return [];
        $entries = app(ClinicalExportSelection::class)->entries($patient, $keys);
        $entries->loadMissing(['clinicalRecord.patient', 'clinicalRecord.modifier:id,name']);
        return $entries->mapWithKeys(fn ($entry) => [$entry->entry_key => $this->presentDetails($entry)])->all();
    }

    private function presentDetails(ClinicalHistoryEntry $entry, ?string $tooth = null, bool $includeAudit = false): array
    {
        $base = ['date' => $entry->treatment_date->format('d.m.Y'), 'patient' => $entry->patient->full_name,
            'doctor' => $entry->treating_doctor?->full_name, 'direction' => __('clinical.directions.'.$entry->direction),
            'author' => $entry->author?->name ?? __('clinical.not_recorded'), 'source' => $entry->source];
        if ($entry->source === 'clinical') {
            $record = $entry->clinicalRecord;
            $record->loadMissing(['procedures.labLinks', 'modifier:id,name', 'patient']);
            Gate::authorize('view', $record);
            if ($includeAudit) { Gate::authorize('audit', $record); $record->load('audits.actor:id,name'); }
            return [...$base, 'notes' => $record->notes, 'recommendations' => $record->recommendations,
                'created_at' => $record->created_at?->format('d.m.Y H:i'), 'updated_at' => $record->updated_at?->format('d.m.Y H:i'),
                'modifier' => $record->modifier?->name,
                'procedures' => $record->procedures->filter(fn ($p) => ($p->details['treatment_date'] ?? $record->treatment_date->toDateString()) === $entry->treatment_date->toDateString() && (! $tooth || in_array($tooth, $p->details['teeth'] ?? [], true)))->map(fn ($p) => ['type' => $p->type, 'direction' => __('clinical.directions.'.($p->direction ?? $record->direction)), 'label' => __('clinical.procedures.'.$p->type), 'details' => [...$p->details, 'treatment_date' => $p->details['treatment_date'] ?? $record->treatment_date->toDateString()],
                    'source_changed'=>$this->sourceChanged($p->details['source_snapshot'] ?? null),
                    'lab_links' => $p->labLinks->map->only(['lab_main_work_id', 'quantity', 'snapshot'])->all()])->all(),
                'audits' => $includeAudit ? $record->audits->map(fn ($a) => ['action' => $a->action, 'actor' => $a->actor?->name,
                    'date' => $a->created_at->format('d.m.Y H:i'), 'before' => $a->before, 'after' => $a->after])->all() : []];
        }
        $visit = Visit::select(['id', 'patient_id', 'doctor_id', 'complaint', 'diagnosis', 'treatment_notes', 'doctor_notes', 'created_at'])
            ->findOrFail($entry->source_id);
        $procedures = $this->therapyProcedures($visit->id, $tooth);
        return [...$base, 'notes' => collect([$visit->complaint, $visit->diagnosis, $visit->treatment_notes, $visit->doctor_notes])->filter()->join("\n"),
            'recommendations' => null, 'procedures' => $procedures, 'audits' => []];
    }

    public function therapyProcedures(int $visitId, ?string $tooth = null): array
    {
        Gate::authorize('viewAny', ClinicalRecord::class);
        $rows = $this->therapyItems(DB::table('visit_treatment_cases as i'), true, $tooth)->leftJoin('treatment_cases as tc','tc.id','=','i.treatment_case_id')
            ->where('i.visit_id',$visitId)->get(['i.id','tc.name','i.custom_service_name','i.teeth','i.quantity','i.comment'])->map(function ($i) {
                $p = app(ClinicalTherapyProjection::class)->describe($i);
                return ['direction'=>__('clinical.directions.therapy'),'label'=>$p['label'],'inferred'=>$p['inferred'],'suggested_type'=>$p['type'],'source_visit_item_id'=>$i->id,
                    'details'=>['teeth'=>$p['teeth'],'quantity'=>$i->quantity,'notes'=>$i->comment], 'lab_links'=>[]];
            })->all();
        if ($rows || DB::table('visit_treatment_cases')->where('visit_id',$visitId)->exists()) return $rows;
        $visit = Visit::findOrFail($visitId);
        $p = app(ClinicalTherapyProjection::class)->describe((object)['custom_service_name'=>$visit->treatment_notes]);
        return [['direction'=>__('clinical.directions.therapy'),'label'=>$p['label'],'inferred'=>$p['inferred'],'suggested_type'=>$p['type'],
            'source_visit_item_id'=>null,'source_visit_id'=>$visitId,'details'=>['teeth'=>$p['teeth'],'quantity'=>count($p['teeth']) ?: 1,'notes'=>null],'lab_links'=>[]]];
    }

    private function sourceChanged(?array $snapshot): bool
    {
        if (!$snapshot) return false;
        if (isset($snapshot['visit_only'])) {
            $visit = Visit::find($snapshot['visit_id']);
            return !$visit || $visit->cancelled_at || $visit->patient_id != ($snapshot['patient_id'] ?? $visit->patient_id) || $visit->treatment_notes !== $snapshot['original_name'] || $visit->doctor_id != $snapshot['doctor_id']
                || $visit->visit_date->toDateString() !== $snapshot['date'] || $visit->treatmentCaseItems()->exists();
        }
        $source = DB::table('visit_treatment_cases as i')->join('visits as v','v.id','=','i.visit_id')->leftJoin('treatment_cases as tc','tc.id','=','i.treatment_case_id')
            ->where('i.id',$snapshot['item_id'])->first(['i.visit_id','i.teeth','i.quantity','i.custom_service_name','i.comment','tc.name','v.patient_id','v.doctor_id','v.visit_date','v.cancelled_at']);
        if (!$source || $source->cancelled_at) return true;
        return ($source->name ?? $source->custom_service_name) !== $snapshot['original_name'] || $source->teeth !== $snapshot['original_teeth']
            || $source->patient_id != ($snapshot['patient_id'] ?? $source->patient_id) || $source->quantity != ($snapshot['original_quantity'] ?? $source->quantity)
            || $source->comment !== $snapshot['original_comment'] || (int)$source->doctor_id !== (int)$snapshot['doctor_id'] || substr($source->visit_date,0,10) !== $snapshot['date'];
    }
}
