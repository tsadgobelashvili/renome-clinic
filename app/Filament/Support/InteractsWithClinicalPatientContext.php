<?php
namespace App\Filament\Support;

use App\Models\ClinicalRecord;
use App\Models\Patient;
use Illuminate\Support\Facades\Gate;

trait InteractsWithClinicalPatientContext
{
    public function confirmClinicalPatientChange(): void
    {
        Gate::authorize('create', ClinicalRecord::class);
        abort_if($this instanceof \Filament\Resources\RelationManagers\RelationManager, 403);
        abort_unless(($this->mountedActions[0]['name'] ?? null) === 'addClinical', 403);
        $data = $this->mountedActions[0]['data'];
        $patient = Patient::findOrFail($data['pending_patient_id'] ?? null);
        Gate::authorize('view', $patient);
        $data['procedures'] = array_values(array_filter($data['procedures'] ?? [], self::manualClinicalProcedure(...)));
        if (! self::manualClinicalProcedure($data['clinical_procedure_draft'] ?? [])) {
            $data['clinical_procedure_draft'] = null;
            $data['clinical_draft_pending'] = false;
        }
        $data['patient_id'] = $patient->id;
        $data['lab_page'] = 1;
        $data['lab_search'] = null;
        $data['lab_manual'] = false;
        $data['pending_patient_id'] = null;
        $this->mountedActions[0]['data'] = $data;
        $this->resetValidation();
    }

    public function cancelClinicalPatientChange(): void
    {
        Gate::authorize('create', ClinicalRecord::class);
        abort_if($this instanceof \Filament\Resources\RelationManagers\RelationManager, 403);
        abort_unless(($this->mountedActions[0]['name'] ?? null) === 'addClinical', 403);
        $this->mountedActions[0]['data']['pending_patient_id'] = null;
        $this->resetValidation();
    }

    private static function manualClinicalProcedure(mixed $row): bool
    {
        return is_array($row) && empty($row['lab_links']) && empty($row['source_visit_item_id']) && empty($row['source_visit_id']);
    }
}
