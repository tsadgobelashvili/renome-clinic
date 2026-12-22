<?php
namespace App\Filament\Support;

use App\Models\ClinicalOption;
use App\Models\Patient;
use App\Models\TreatmentCase;
use App\Services\ClinicalLaboratory;
use App\Services\ClinicalTherapySources;
use App\Support\ClinicalCatalog;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

final class ClinicalRecordForm
{
    private static function patientLabel(Patient $patient): string
    {
        return $patient->full_name.($patient->birth_date ? ' · '.$patient->birth_date->format('d.m.Y') : '');
    }

    public static function schema(?int $patientId = null, ?int $recordId = null, bool $therapyCorrection = false): array
    {
        return [Hidden::make('request_key')->default(fn () => (string) Str::uuid())->required(), Hidden::make('version'),
            Hidden::make('direction'), Hidden::make('clinical_draft_pending')->default(false)->dehydrated(false),
            Hidden::make('clinical_procedure_draft')->dehydrated(false), Hidden::make('pending_patient_id')->dehydrated(false),
            Grid::make(['default' => 1, 'md' => 3])->extraAttributes(['class' => 'clinical-meta-row'])->schema([
                Select::make('patient_id')->label(__('clinical.patient'))->default($patientId)->required()->searchable()->searchDebounce(300)->live()
                    ->validationMessages(['required' => __('clinical.validation.patient')])
                    ->disabled($patientId !== null || $recordId !== null)->dehydrated()
                    ->getSearchResultsUsing(fn (string $search) => \App\Support\ClinicalPatientSearch::options($search))
                    ->getOptionLabelUsing(fn ($value) => ($patient = Patient::find($value)) ? self::patientLabel($patient) : null)
                    ->afterStateUpdated(function ($state, $old, Get $get, Set $set) use ($patientId, $recordId): void {
                        if ($patientId !== null || $recordId !== null) {
                            $set('patient_id', $patientId ?? $old);
                            $set('pending_patient_id', null);
                            return;
                        }
                        if (filled($old) && (string) $old !== (string) $state) {
                            $set('pending_patient_id', $state);
                            $set('patient_id', $old);
                            return;
                        }
                        $set('pending_patient_id', null);
                        self::clearLinkedProcedures($get, $set);
                        $set('lab_page', 1);
                        $set('lab_search', null);
                        $set('lab_manual', false);
                    }),
                Select::make('doctor_id')->label(__('clinical.doctor'))->required()->searchable()->native(false)->live()
                    ->afterStateUpdated(function (Set $set, Get $get, $state, $old): void {
                        self::clearLinkedProcedures($get, $set, therapyOnly: true);
                        $automaticWork = $get('lab_auto_work_id');
                        $set('lab_auto_work_id', null);
                        if (blank($old) && $automaticWork) {
                            $case = \App\Models\LabMainWork::find($automaticWork)?->labCase;
                            $key = $case?->doctor_id ?: ($case?->assistant_employee_id ? 'employee:'.$case->assistant_employee_id : null);
                            if ($key && (string)$key === (string)$state) { $set('lab_page', 1); return; }
                        }
                        $set('lab_page', 1); $set('lab_manual', false); $set('lab_search', null);
                        self::clearLinkedProcedures($get, $set);
                    })
                    ->validationMessages(['required' => __('clinical.validation.doctor')])
                    ->getOptionLabelUsing(fn ($value) => \App\Support\ClinicalDoctorOptions::label($value))
                    ->disabled($recordId !== null && ! auth()->user()?->isOwner() && !auth()->user()?->isClinicalUser())->dehydrated()
                    ->options(fn () => \App\Support\ClinicalDoctorOptions::options(false, $recordId)),
                DatePicker::make('treatment_date')->label(__('clinical.date'))->default(today())->live()->native(false)->displayFormat('d.m.Y')->maxDate(fn () => today()->endOfDay())->required()
                    ->validationMessages(['required' => __('clinical.validation.date'), 'date' => __('clinical.validation.invalid'), 'before_or_equal' => __('clinical.validation.invalid')]),
            ])->columnSpanFull(),
            ViewField::make('patient_change_notice')->hiddenLabel()->dehydrated(false)->columnSpanFull()
                ->visible(fn (Get $get) => filled($get('pending_patient_id')))->view('filament.clinical.patient-change'),
            Hidden::make('lab_expanded')->default(false)->dehydrated(false),
            Hidden::make('lab_auto_work_id')->dehydrated(false),
            Hidden::make('lab_manual')->default(false)->dehydrated(false)->live()->afterStateUpdated(fn (Set $set) => $set('lab_page',1)),
            Hidden::make('lab_search')->dehydrated(false)->live()->afterStateUpdated(function (Set $set, $state): void { $set('lab_page',1); $set('lab_manual', filled($state)); }), Hidden::make('lab_page')->default(1)->dehydrated(false)->live(),
            ViewField::make('procedures')->hiddenLabel()->default([])->required()->columnSpanFull()->view('filament.clinical.workspace')
                ->validationMessages(['required' => __('clinical.validation.procedures'), 'min' => __('clinical.validation.procedures')])
                ->viewData(fn (Get $get) => ['workspaceConfig' => [
                    'patient' => (int) $get('patient_id'), 'patientName' => Patient::find($get('patient_id'))?->full_name, 'doctor' => $get('doctor_id'), 'today' => today()->toDateString(), 'labPage' => max(1,(int)$get('lab_page')), 'labExpanded' => (bool) $get('lab_expanded'), 'manualSearch' => (bool)$get('lab_manual'), 'treatmentDate' => $get('treatment_date'), 'draftPending' => (bool) $get('clinical_draft_pending'), 'directions' => ClinicalCatalog::directions(), 'procedures' => collect(ClinicalCatalog::PROCEDURES)->map(fn ($items, $key) => ClinicalCatalog::procedures($key))->all(),
                    'correction' => $recordId !== null, 'jawQuantities' => true, 'labels' => __('clinical'), 'options' => ClinicalOption::orderBy('name')->get(['id','category','name','is_active'])->toArray(),
                    'catalog' => TreatmentCase::where('category', 'therapy')->where('is_active', true)->orderBy('name')->get(['id','name'])->toArray(),
                    'jobs' => array_values(app(ClinicalLaboratory::class)->discover($get('doctor_id'), (int)$get('patient_id'), $recordId, (bool)$get('lab_manual'), (string)$get('lab_search'), null, null, max(1,(int)$get('lab_page')))),
                    'sources' => app(ClinicalTherapySources::class)->options((int) $get('patient_id'), $get('doctor_id'), $recordId),
                ]]),
            Grid::make(2)->schema([Textarea::make('notes')->label(__('clinical.notes'))->maxLength(10000)->rows(1)->autosize(),
                Textarea::make('recommendations')->label(__('clinical.recommendations'))->maxLength(5000)->rows(1)->autosize()])->columnSpanFull(),
        ];
    }

    private static function clearLinkedProcedures(Get $get, Set $set, bool $therapyOnly = false): void
    {
        $independent = fn ($row) => empty($row['source_visit_item_id']) && empty($row['source_visit_id'])
            && ($therapyOnly || empty($row['lab_links']));
        $set('procedures', array_values(array_filter($get('procedures') ?? [], $independent)));
        if (! $independent($get('clinical_procedure_draft') ?? [])) {
            $set('clinical_procedure_draft', null);
            $set('clinical_draft_pending', false);
        }
    }
}
