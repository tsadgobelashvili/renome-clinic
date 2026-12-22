<?php
namespace App\Services;

use App\Models\ClinicalLabLink;
use App\Models\ClinicalOption;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAudit;
use App\Models\LabMainWork;
use App\Models\Patient;
use App\Support\ClinicalCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ClinicalRecordWriter
{
    public function save(array $input, ?int $recordId = null): ClinicalRecord
    {
        Gate::authorize($recordId ? 'update' : 'create', $recordId ? ClinicalRecord::findOrFail($recordId) : ClinicalRecord::class);
        // The selector keeps doctor IDs unchanged and namespaces employee identities.
        $selection = $input['doctor_id'] ?? null;
        $employeeId = is_string($selection) && preg_match('/^employee:([1-9][0-9]*)$/D', $selection, $match) ? (int) $match[1] : null;
        if ($employeeId) $input['doctor_id'] = null;
        $data = \App\Support\ClinicalValidation::make($input, [
            'patient_id' => 'required|integer|exists:patients,id', 'doctor_id' => ($employeeId ? 'nullable' : 'required').'|integer|exists:doctors,id',
            'treatment_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'direction' => ['nullable', Rule::in([...array_keys(ClinicalCatalog::PROCEDURES), 'mixed'])],
            'notes' => 'nullable|string|max:10000', 'recommendations' => 'nullable|string|max:5000',
            'procedures' => 'required|array|min:1|max:30', 'procedures.*' => 'array',
            'request_key' => 'required|uuid', 'version' => $recordId ? 'required|integer|min:1' : 'nullable|integer',
            'created_by' => 'prohibited', 'updated_by' => 'prohibited',
        ])->validated();
        $data['patient_id'] = (int) $data['patient_id'];
        Gate::authorize('view',Patient::findOrFail($data['patient_id']));
        $data['doctor_id'] = $employeeId ? null : (int) $data['doctor_id'];
        $data['treating_employee_id'] = $employeeId;
        foreach (['notes', 'recommendations'] as $field) { $data[$field] = filled($data[$field] ?? null) ? trim($data[$field]) : null; }
        return DB::transaction(function () use ($data, $recordId): ClinicalRecord {
            // Serialize duplicate submissions and all corrections for one patient.
            Patient::whereKey($data['patient_id'])->lockForUpdate()->firstOrFail();
            $record = $recordId ? ClinicalRecord::lockForUpdate()->findOrFail($recordId) : null;
            if ($data['treating_employee_id']) {
                $employee = \App\Models\Employee::whereKey($data['treating_employee_id'])->lockForUpdate()->first();
                $retained = $record && (int) $record->treating_employee_id === $data['treating_employee_id'];
                if (! $employee || (! $retained && (! $employee->is_active || ! $employee->show_in_clinical_doctor_list))) {
                    $this->reject('doctor_id', 'invalid');
                }
            }
            if ($record) {
                Gate::authorize('update', $record);
                if ((int) $record->patient_id !== (int) $data['patient_id']
                    || (! auth()->user()->isOwner() && !auth()->user()->isClinicalUser() && ((int) $record->doctor_id !== (int) $data['doctor_id'] || (int) $record->treating_employee_id !== (int) $data['treating_employee_id']))) {
                    $this->reject('doctor_id', 'identity_locked');
                }
                if ($record->version !== (int) $data['version']) { $this->reject('version', 'conflict'); }
            }
            $before = $record ? $this->snapshot($record) : null;
            $procedures = $this->normalize($data, $record);
            $content = [...Arr::only($data, ['patient_id', 'doctor_id', 'treatment_date', 'direction', 'notes', 'recommendations']), 'procedures' => $procedures];
            if ($data['treating_employee_id']) $content['treating_employee_id'] = $data['treating_employee_id'];
            $directions = array_values(array_unique(array_column($procedures, 'direction')));
            $content['direction'] = count($directions) === 1 ? $directions[0] : 'mixed';
            $content['summary'] = $this->summary($procedures);
            $businessContent = Arr::except($content, ['summary']);
            $legacyContent = $businessContent; $legacyCompatible = true;
            foreach ($businessContent['procedures'] as $index => &$procedure) {
                foreach ($procedure['lab_links'] as &$link) { unset($link['identity_confirmed']); }
                unset($link);
                $legacyCompatible = $legacyCompatible && $procedure['details']['treatment_date'] === $data['treatment_date'];
                $legacyContent['procedures'][$index] = $procedure;
                unset($legacyContent['procedures'][$index]['details']['treatment_date']);
            }
            unset($procedure);
            $fingerprint = hash('sha256', json_encode($this->canonical($businessContent), JSON_THROW_ON_ERROR));
            $fingerprints = [$fingerprint];
            if ($legacyCompatible) $fingerprints[] = hash('sha256', json_encode($this->canonical($legacyContent), JSON_THROW_ON_ERROR));
            $hash = hash('sha256', $fingerprint.'|'.auth()->id());
            if (! $record && ($existing = ClinicalRecord::where('request_key', $data['request_key'])->first())) {
                if (! hash_equals($existing->payload_hash, $hash)) { $this->reject('request_key', 'conflict'); }
                return $existing;
            }
            if (ClinicalRecord::whereIn('content_fingerprint', $fingerprints)->when($record, fn ($q) => $q->whereKeyNot($record->id))->exists()) {
                $this->reject('procedures', 'duplicate');
            }
            // Explicit links reconcile only these source items; matching dates/teeth never deduplicates.
            $therapySources = app(ClinicalTherapySources::class);
            $doctorIdentity = $data['treating_employee_id'] ? 'employee:'.$data['treating_employee_id'] : $data['doctor_id'];
            $sources = [];
            foreach ($procedures as &$procedure) {
                if (! $id = $procedure['source_visit_item_id']) { continue; }
                abort_unless(auth()->user()?->isOwner() || auth()->user()?->hasClinicalAccess(),403);
                $source = $therapySources->eligible($data['patient_id'], $doctorIdentity)->where('i.id', $id)->lockForUpdate()->first(['i.id', 'v.doctor_id', 'v.visit_date']);
                if (! $source || ! $therapySources->matchesDoctor($source->doctor_id, $doctorIdentity) || substr($source->visit_date, 0, 10) !== $procedure['details']['treatment_date']
                    || isset($sources[$id]) || \App\Models\ClinicalProcedure::where('source_visit_item_id', $id)->when($record, fn ($q) => $q->where('clinical_record_id', '!=', $record->id))->exists()) {
                    $this->reject('procedures', 'therapy_link_invalid');
                }
                $sources[$id] = true;
                $evidence = DB::table('visit_treatment_cases as i')->leftJoin('treatment_cases as tc','tc.id','=','i.treatment_case_id')
                    ->where('i.id',$id)->first(['i.id','i.visit_id','i.teeth','i.quantity','i.custom_service_name','i.comment','tc.name']);
                $projection = app(ClinicalTherapyProjection::class)->describe($evidence);
                if ($projection['inferred']) abort_unless(auth()->user()?->isOwner(),403);
                if ($projection['inferred'] && empty($procedure['details']['source_confirmed'])) $this->reject('procedures','confirm_inferred');
                $procedure['details']['source_snapshot'] = ['visit_id'=>$evidence->visit_id,'item_id'=>$id,'original_name'=>$evidence->name ?? $evidence->custom_service_name,
                    'original_teeth'=>$evidence->teeth,'original_quantity'=>$evidence->quantity,'patient_id'=>$data['patient_id'],'original_comment'=>$evidence->comment,'doctor_id'=>$source->doctor_id,'date'=>substr($source->visit_date,0,10),'classification_inferred'=>$projection['inferred']];
            }
            unset($procedure);
            $visitSources = [];
            foreach ($procedures as &$procedure) {
                if (!$visitId = $procedure['details']['source_visit_id'] ?? null) continue;
                abort_unless(auth()->user()?->isOwner(),403);
                $visit = \App\Models\Visit::lockForUpdate()->find($visitId);
                if (!$visit || $procedure['direction'] !== 'therapy' || $procedure['source_visit_item_id'] || $visit->patient_id !== $data['patient_id'] || ! $therapySources->matchesDoctor($visit->doctor_id, $doctorIdentity)
                    || $visit->cancelled_at || $visit->visit_type !== 'treatment' || $visit->visit_date->toDateString() !== $procedure['details']['treatment_date']
                    || !in_array('therapy',$visit->doctor->specialties ?? [],true) || $visit->treatmentCaseItems()->exists() || isset($visitSources[$visitId])
                    || \App\Models\ClinicalProcedure::where('details->source_visit_id',$visitId)->when($record,fn ($q)=>$q->where('clinical_record_id','!=',$record->id))->exists()) $this->reject('procedures','therapy_link_invalid');
                $projection = app(ClinicalTherapyProjection::class)->describe((object)['custom_service_name'=>$visit->treatment_notes]);
                if ($projection['inferred'] && empty($procedure['details']['source_confirmed'])) $this->reject('procedures','confirm_inferred');
                $procedure['details']['source_snapshot']=['visit_only'=>true,'visit_id'=>$visitId,'original_name'=>$visit->treatment_notes,
                    'patient_id'=>$visit->patient_id,'doctor_id'=>$visit->doctor_id,'date'=>$visit->visit_date->toDateString(),'classification_inferred'=>$projection['inferred']];
                $visitSources[$visitId]=true;
            }
            unset($procedure);
            // Lock original lab jobs in a stable order. No source record is saved.
            $oldIds = $record ? ClinicalLabLink::whereIn('clinical_procedure_id', $record->procedures()->select('id'))->pluck('lab_main_work_id')->all() : [];
            $newIds = collect($procedures)->flatMap(fn ($p) => collect($p['lab_links'])->pluck('lab_main_work_id'))->all();
            $jobs = LabMainWork::whereKey(array_unique([...$oldIds, ...$newIds]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if(auth()->user()?->isClinicalUser())foreach($jobs as $job)abort_unless($job->labCase?->patient?->isIsraelPartner(),403);
            $seen = [];
            foreach ($procedures as $procedure) {
                foreach ($procedure['lab_links'] as $link) {
                    $job = $jobs->get($link['lab_main_work_id']);
                    $case = $job?->labCase()->lockForUpdate()->first();
                    if(auth()->user()?->isClinicalUser())abort_unless($case && ($data['treating_employee_id']
                        ? (int)$case->assistant_employee_id === $data['treating_employee_id']
                        : (int)$case->doctor_id === $data['doctor_id']),403);
                    if (! $job || ! $case || ! in_array($case->status, ['open', 'completed'], true)) {
                        $this->reject('procedures', 'lab_invalid');
                    }
                    app(ClinicalLabAssociation::class)->confirm($job, $data['patient_id'], (bool)($link['identity_confirmed'] ?? false));
                    $key = $job->id.'|'.$link['stage'];
                    if (isset($seen[$key])) { $this->reject('procedures', 'duplicate'); }
                    $seen[$key] = true;
                    $used = ClinicalLabLink::where('lab_main_work_id', $job->id)->where('stage', $link['stage'])
                        ->when($record, fn ($q) => $q->whereNotIn('clinical_procedure_id', $record->procedures()->select('id')))->sum('quantity');
                    if ($link['quantity'] + (int) $used > $job->quantity) { $this->reject('procedures', 'lab_quantity'); }
                }
            }
            if ($record) {
                ClinicalLabLink::whereIn('clinical_procedure_id', $record->procedures()->select('id'))->delete();
                $record->procedures()->delete();
                $record->fill([...Arr::except($content, ['procedures']), 'treating_employee_id' => $data['treating_employee_id']])->forceFill(['updated_by' => auth()->id(),
                    'version' => $record->version + 1, 'content_fingerprint' => $fingerprint])->save();
            } else {
                $record = ClinicalRecord::create([...Arr::except($content, ['procedures']), 'created_by' => auth()->id(),
                    'updated_by' => auth()->id(), 'request_key' => $data['request_key'], 'payload_hash' => $hash,
                    'content_fingerprint' => $fingerprint, 'version' => 1]);
            }
            foreach ($procedures as $order => $procedure) {
                $row = $record->procedures()->create(['direction' => $procedure['direction'], 'source_visit_item_id' => $procedure['source_visit_item_id'], 'type' => $procedure['type'], 'details' => $procedure['details'], 'sort_order' => $order]);
                foreach ($procedure['lab_links'] as $link) {
                    $job = $jobs->get($link['lab_main_work_id']);
                    $row->labLinks()->create([...Arr::except($link, ['confirmed', 'identity_confirmed']), 'snapshot' => [...$link['snapshot'], 'confirmed' => true,
                        'source_quantity' => $job->quantity, 'source_material' => $job->material, 'lab_case_id' => $job->lab_case_id,
                        'source_jaw' => null, 'completed_at' => null]]);
                }
            }
            foreach (array_diff($oldIds, $newIds) as $removedJobId) {
                app(ClinicalLabAssociation::class)->releaseUnused((int) $removedJobId, $data['patient_id'], $record->id);
            }
            $record->unsetRelation('procedures');
            ClinicalRecordAudit::create(['clinical_record_id' => $record->id, 'user_id' => auth()->id(),
                'action' => $before ? 'updated' : 'created', 'before' => $before, 'after' => $this->snapshot($record), 'created_at' => now()]);
            return $record->fresh();
        }, 3);
    }

    public function formData(ClinicalRecord $record): array
    {
        Gate::authorize('update', $record);
        $assignments = LabMainWork::whereIn('id', ClinicalLabLink::whereIn('clinical_procedure_id', $record->procedures()->select('id'))->select('lab_main_work_id'))
            ->with(['labCase.patient', 'labCase.doctor', 'labCase.assistantEmployee'])->get()->keyBy('id');
        return [...Arr::only($record->getAttributes(), ['patient_id', 'doctor_id', 'direction', 'notes', 'recommendations', 'version', 'request_key']),
            'doctor_id' => $record->treating_doctor_key,
            'treatment_date' => $record->treatment_date->toDateString(),
            'procedures' => $record->procedures()->with('labLinks')->get()->map(fn ($p) => ['_clinical_procedure_id'=>$p->id, 'direction' => $p->direction ?? $record->direction, 'source_visit_item_id' => $p->source_visit_item_id, 'type' => $p->type, ...$p->details, 'treatment_date' => $p->details['treatment_date'] ?? $record->treatment_date->toDateString(),
                'lab_links' => $p->labLinks->map(fn ($l) => ['lab_main_work_id' => $l->lab_main_work_id, 'quantity' => $l->quantity,
                    'patient_name' => $assignments->get($l->lab_main_work_id)?->labCase?->patient_display,
                    'doctor_name' => $assignments->get($l->lab_main_work_id)?->labCase?->doctor_display,
                    ...Arr::only($l->snapshot, ['material', 'jaw', 'notes']), 'confirmed' => true])->all()])->all()];
    }

    private function snapshot(ClinicalRecord $record): array
    {
        return [...Arr::only($record->getAttributes(), ['id', 'patient_id', 'doctor_id', 'treating_employee_id', 'direction', 'notes', 'recommendations', 'created_by', 'updated_by', 'version', 'created_at', 'updated_at']),
            'treatment_date' => $record->treatment_date->toDateString(),
            'procedures' => $record->procedures()->with('labLinks')->get()->map(fn ($p) => ['direction' => $p->direction ?? $record->direction, 'source_visit_item_id' => $p->source_visit_item_id, 'type' => $p->type, 'details' => $p->details,
                'lab_links' => $p->labLinks->map->only(['lab_main_work_id', 'stage', 'quantity', 'snapshot'])->all()])->all()];
    }

    private function normalize(array $data, ?ClinicalRecord $record): array
    {
        $rows = [];
        foreach (array_values($data['procedures']) as $procedureIndex => $input) {
            $linkInput = \App\Support\ClinicalValidation::make($input, ['lab_links' => 'nullable|array|max:20', 'lab_links.*' => 'array'])->validate();
            $type = $input['type'] ?? '';
            $direction = $input['direction'] ?? $data['direction'] ?? null;
            if (! is_string($direction) || ! isset(ClinicalCatalog::PROCEDURES[$direction]) || ! is_string($type)) { $this->reject('procedures', 'invalid_direction'); }
            $input['treatment_date'] = $input['treatment_date'] ?? $data['treatment_date'];
            if ($type==='implantation' && !isset($input['quantity']) && !empty($input['teeth']) && is_array($input['teeth'])) $input['quantity']=count($input['teeth']);
            $priorProcedure = !empty($input['_clinical_procedure_id']) && $record ? $record->procedures()->whereKey($input['_clinical_procedure_id'])->where('type',$type)->first() : null;
            $unchangedQuantities = $priorProcedure && collect(['quantity','upper_quantity','lower_quantity'])->every(fn ($key) => ($input[$key] ?? null) == ($priorProcedure->details[$key] ?? null));
            $input=\App\Support\ClinicalJawQuantities::normalize($type,$input,$unchangedQuantities);
            $rules = ['source_visit_id'=>'nullable|integer|min:1', 'source_confirmed'=>'nullable|boolean', 'treatment_date' => 'required|date_format:Y-m-d|before_or_equal:today', 'type' => ['required', Rule::in(ClinicalCatalog::PROCEDURES[$direction])], 'notes' => 'nullable|string|max:5000'];
            if ($direction === 'orthopedics') $rules += ['shade'=>'nullable|string|max:150', 'cement'=>'nullable|string|max:300'];
            if(in_array($type,['implantation','zirconia','temporary_crown'],true)) $rules += ['jaw_mode'=>'nullable|boolean','upper_quantity'=>'nullable|integer|min:1|max:1000','lower_quantity'=>'nullable|integer|min:1|max:1000'];
            $rules += match ($type) {
                'extraction' => ['teeth' => 'required|array|min:1|max:52', 'teeth.*' => ['required', 'distinct', Rule::in(array_keys(ClinicalCatalog::teeth()))]],
                'implantation' => ['quantity' => 'required|integer|min:1|max:100', 'manufacturer_id' => 'nullable|integer', 'manufacturer_name'=>'nullable|string|max:300',
                    'diameter' => 'nullable|numeric|gt:0|max:20', 'length' => 'nullable|numeric|gt:0|max:100', 'implant_sizes' => 'nullable|string|max:1000'],
                'sinus_lift' => ['side' => ['required', Rule::in(['right', 'left', 'both'])], 'graft_id' => 'nullable|integer', 'graft_name'=>'nullable|string|max:300'],
                'augmentation' => ['jaw' => ['required', Rule::in(['upper', 'lower', 'both', 'custom'])], 'location' => 'required_if:jaw,custom|nullable|string|max:300', 'graft_id' => 'nullable|integer', 'graft_name'=>'nullable|string|max:300'],
                'implant_removal' => ['quantity' => 'required|integer|min:1|max:100'],
                'other' => ['description' => 'required|string|max:1000'],
                default => ['jaw' => ['nullable', Rule::in(['upper', 'lower', 'both'])], 'material' => 'nullable|string|max:150', 'quantity' => 'nullable|integer|min:1|max:1000'],
            };
            if (ClinicalCatalog::isFixation($type) && !in_array($type,['denture','implant_denture'],true)) {
                $rules['quantity'] = empty($input['lab_links']) ? 'required|integer|min:1|max:1000' : 'nullable|integer|min:1|max:1000';
                $rules['material'] = empty($input['lab_links']) && !in_array($type,['zirconia','temporary_crown'],true) ? 'required|string|max:150' : 'nullable|string|max:150';
            }
            if (isset($input['teeth']) && $type !== 'extraction') {
                $rules += ['teeth' => 'nullable|array|max:52', 'teeth.*' => ['distinct', Rule::in(array_keys(ClinicalCatalog::teeth()))]];
            }
            if (in_array($type, ['filling', 'root_canal', 'restoration'], true)) {
                $rules['teeth'] = 'required|array|min:1|max:52';
                $rules['teeth.*'] = ['distinct', Rule::in(array_keys(ClinicalCatalog::adultTeeth()))];
            }
            if ($type === 'implantation') {
                $historicalImplant = !empty($input['_clinical_procedure_id']) && $record ? $record->procedures()->whereKey($input['_clinical_procedure_id'])->where('type','implantation')->first() : null;
                if ($historicalImplant) $input += Arr::only($historicalImplant->details,['diameter','length','implant_sizes','implant_overrides']);
                if (!isset($input['quantity']) && !empty($input['teeth']) && is_array($input['teeth'])) $input['quantity'] = count($input['teeth']);
                $rules += ['implant_overrides' => 'nullable|array|max:32', 'implant_overrides.*.tooth' => ['required', 'distinct', Rule::in(array_keys(ClinicalCatalog::adultTeeth()))],
                    'implant_overrides.*.diameter' => 'nullable|numeric|gt:0|max:20', 'implant_overrides.*.length' => 'nullable|numeric|gt:0|max:100'];
                if (isset($input['teeth'])) { $rules['teeth.*'] = ['distinct', Rule::in(array_keys(ClinicalCatalog::adultTeeth()))]; }
            }
            $sourceIds = \App\Support\ClinicalValidation::make($input, ['source_visit_item_id' => 'nullable|integer|min:1', 'catalog_treatment_case_id' => 'nullable|integer|min:1'])->validate();
            if (! empty($sourceIds['source_visit_item_id']) && $direction !== 'therapy') { $this->reject('procedures', 'therapy_link_invalid'); }
            try {
                $details = \App\Support\ClinicalValidation::make($input, $rules)->validate();
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn ($messages, $field) => [$field => array_map(
                    fn ($message) => __('clinical.procedure').' '.($procedureIndex + 1).' ('.__('clinical.procedures.'.$type).') — '.__('clinical.'.$field).': '.$message,
                    $messages)])->all());
            }
            if (! empty($sourceIds['catalog_treatment_case_id'])) {
                $catalog = \App\Models\TreatmentCase::whereKey($sourceIds['catalog_treatment_case_id'])->where('category', 'therapy')->first();
                if ($direction !== 'therapy' || ! $catalog) { $this->reject('procedures', 'therapy_link_invalid'); }
                $details['catalog_treatment_case_id'] = $catalog->id; $details['catalog_name'] = $catalog->name;
            }
            if ($type === 'extraction' || ($direction === 'therapy' && ! empty($details['teeth']))) { $details['quantity'] = count($details['teeth']); }
            foreach ($details['implant_overrides'] ?? [] as $override) {
                if (! in_array((string) $override['tooth'], array_map('strval', $details['teeth'] ?? []), true)
                    && !($type === 'implantation' && isset($historicalImplant) && in_array($override,$historicalImplant->details['implant_overrides'] ?? [],true))) { $this->reject('procedures', 'invalid_teeth'); }
            }
            if (isset($details['implant_overrides'])) { $details['implant_overrides'] = array_map(fn ($o) => [...$o, 'tooth' => (string) $o['tooth']], $details['implant_overrides']); }
            unset($details['type']);
            if (isset($details['teeth'])) { $details['teeth'] = array_map('strval', $details['teeth']); sort($details['teeth']); }
            foreach (['manufacturer_id' => 'manufacturer', 'graft_id' => 'graft'] as $field => $category) {
                $nameField=$category.'_name';
                if (array_key_exists($nameField,$details)) {
                    $details[$nameField]=trim($details[$nameField] ?? '');
                    // A text correction replaces the selection, while unchanged historical selections retain their ID and snapshot.
                    if (!$priorProcedure || ($priorProcedure->details[$nameField] ?? null) !== $details[$nameField]) {
                        unset($details[$field]);
                        continue;
                    }
                }
                if (empty($details[$field])) { continue; }
                $option = ClinicalOption::whereKey($details[$field])->where('category', $category)->first();
                $prior = $record?->procedures()->get()->first(fn ($p) => (int) ($p->details[$field] ?? 0) === (int) $details[$field]);
                $alreadyUsed = $prior !== null;
                if (! $option || (! $option->is_active && ! $alreadyUsed)) { $this->reject('procedures', 'unavailable'); }
                unset($details[$category.'_name']);
                $details[$category.'_name'] = $prior?->details[$category.'_name'] ?? $option->name;
            }
            $links = [];
            foreach (array_values($linkInput['lab_links'] ?? []) as $link) {
                if (! ClinicalCatalog::isFixation($type)) { $this->reject('procedures', 'lab_invalid'); }
                $link = \App\Support\ClinicalValidation::make($link, ['lab_main_work_id' => 'required|integer', 'quantity' => 'required|integer|min:1|max:1000',
                    'material' => 'required|string|max:150', 'jaw' => ['nullable', Rule::in(['upper', 'lower', 'both'])],
                    'identity_confirmed' => 'nullable|boolean', 'notes' => 'nullable|string|max:5000', 'confirmed' => 'required|accepted'])->validate();
                $links[] = ['lab_main_work_id' => (int) $link['lab_main_work_id'], 'stage' => ClinicalCatalog::stage($type),
                    'identity_confirmed' => (bool)($link['identity_confirmed'] ?? false), 'quantity' => (int) $link['quantity'], 'snapshot' => Arr::only($link, ['material', 'jaw', 'notes'])];
            }
            if($links && in_array($type,['zirconia','temporary_crown','denture','implant_denture'],true) && array_sum(array_column($links,'quantity')) !== (int)$input['quantity']) $this->reject('procedures','jaw_quantity_invalid');
            $rows[] = ['direction' => $direction, 'source_visit_item_id' => filled($sourceIds['source_visit_item_id'] ?? null) ? (int) $sourceIds['source_visit_item_id'] : null, 'type' => $type, 'details' => $details, 'lab_links' => $links];
        }
        return $rows;
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('clinical.'.$message)]);
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) { ksort($value); }
        return array_map(fn ($item) => is_array($item) ? $this->canonical($item) : $item, $value);
    }

    private function summary(array $procedures): string
    {
        return collect($procedures)->map(function (array $procedure): string {
            $details = $procedure['details'];
            $parts = [__('clinical.directions.'.$procedure['direction']), __('clinical.procedures.'.$procedure['type'])];
            if (! empty($details['teeth'])) { $parts[] = implode(', ', $details['teeth']); }
            foreach (['manufacturer_name', 'graft_name', 'material', 'description', 'location'] as $field) {
                if (filled($details[$field] ?? null)) { $parts[] = $details[$field]; }
            }
            if (filled($details['jaw'] ?? null)) { $parts[] = __('clinical.jaws.'.$details['jaw']); }
            if (filled($details['side'] ?? null)) { $parts[] = __('clinical.sides.'.$details['side']); }
            if (isset($details['quantity'])) { $parts[] = (string) $details['quantity']; }
            if ($jaws = \App\Support\ClinicalJawQuantities::description($details,app()->getLocale())) { $parts[] = $jaws; }
            foreach ($procedure['lab_links'] as $link) {
                $snapshot = $link['snapshot'];
                $parts[] = $snapshot['material'].' · '.(filled($snapshot['jaw'] ?? null) ? __('clinical.jaws.'.$snapshot['jaw']).' · ' : '').$link['quantity'];
            }
            return implode(' — ', $parts);
        })->join("\n");
    }
}
