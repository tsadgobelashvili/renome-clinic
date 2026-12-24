<?php
namespace App\Filament\Support;

use App\Models\ClinicalHistoryEntry;
use App\Models\ClinicalRecord;
use App\Models\Patient;
use App\Models\User;
use App\Services\ClinicalHistoryReader;
use App\Services\ClinicalRecordWriter;
use App\Support\ClinicalCatalog;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

final class ClinicalHistoryTable
{
    public static function configure(Table $table, ?Patient $patient = null, ?string $tooth = null): Table
    {
        Gate::authorize('viewAny', ClinicalRecord::class);
        return $table->description(fn ($livewire) => \App\Support\AllTimeSearch::indicator($livewire))->query(fn () => app(ClinicalHistoryReader::class)->query($patient?->id))
            ->extraAttributes(['class'=>$patient ? 'clinical-patient-history' : ''])
            ->columns([
                TextColumn::make('treatment_date')->label(__('clinical.date'))->date('d.m.Y')->sortable(),
                TextColumn::make('patient.full_name')->label(__('clinical.patient'))->visible($patient === null)
                    ->searchable(query: fn ($query, string $search) => $query->whereHas('patient', fn ($q) => $q->searchForClinic($search))),
                TextColumn::make('treating_doctor.full_name')->label(__('clinical.doctor')),
                TextColumn::make('direction')->label(__('clinical.direction'))->formatStateUsing(fn ($state) => __('clinical.directions.'.$state))->badge(),
                ViewColumn::make('summary')->label(__('clinical.performed'))->view('filament.clinical.summary'),
                TextColumn::make('author.name')->label(__('clinical.author'))->placeholder(__('clinical.not_recorded')),
            ])->filters([
                Filter::make('dates')->schema([DatePicker::make('from')->label(__('clinical.from'))->displayFormat('d.m.Y'),
                    DatePicker::make('until')->label(__('clinical.until'))->displayFormat('d.m.Y')])
                    ->query(fn ($query, array $data, $livewire) => $query->when(\App\Support\AllTimeSearch::date($data, 'from', $livewire), fn ($q, $date) => $q->where('treatment_date', '>=', $date))
                        ->when(\App\Support\AllTimeSearch::date($data, 'until', $livewire), fn ($q, $date) => $q->where('treatment_date', '<=', $date))),
                SelectFilter::make('doctor_id')->label(__('clinical.doctor'))->searchable()
                    ->options(fn () => \App\Support\ClinicalDoctorOptions::options(true))
                    ->query(fn ($query, array $data) => $query->when($data['value'] ?? null, fn ($query, $value) => str_starts_with((string) $value, 'employee:')
                        ? $query->where('treating_employee_id', (int) substr($value, 9)) : $query->where('doctor_id', $value))),
                SelectFilter::make('direction')->label(__('clinical.direction'))->options(ClinicalCatalog::directions())
                    ->query(fn ($query, array $data, $livewire) => $query->when($data['value'] ?? null, fn ($q, $direction) => $q->where(fn ($q) => $q
                        ->where(fn ($v) => $v->where('source', 'visit')->where('direction', $direction))
                        ->orWhere(fn ($c) => $c->where('source', 'clinical')->whereExists(fn ($p) => $p->selectRaw('1')->from('clinical_procedures as cp')
                            ->join('clinical_records as c', 'c.id', '=', 'cp.clinical_record_id')
                            ->whereColumn('cp.clinical_record_id', 'clinical_history.source_id')->where('cp.direction', $direction)
                            ->whereRaw(app(ClinicalHistoryReader::class)->procedureDateExpression().' = SUBSTR(CAST(clinical_history.treatment_date AS VARCHAR),1,10)')))))),
                SelectFilter::make('patient_group')->label(__('clinical.group'))->placeholder(__('clinical.all'))->visible($patient === null)
                    ->options(['clinic' => __('clinical.clinic'), 'israel-partner' => __('clinical.israeli')])
                    ->query(fn ($query, array $data, $livewire) => $query->when($data['value'] ?? null, fn ($q, $slug) => $q->whereHas('patient.patientGroup', fn ($g) => $g->where('slug', $slug)))),
                SelectFilter::make('created_by')->label(__('clinical.author'))->searchable()->options(fn () => User::whereIn('role', [User::ROLE_OWNER, User::ROLE_ASSISTANT,User::ROLE_CLINICAL])->orderBy('name')->pluck('name', 'id')->all()),
            ])->headerActions([
                ClinicalHistoryExportAction::make($patient),
                Action::make('addClinical')->label(__('clinical.add'))->visible(fn () => Gate::allows('create', ClinicalRecord::class))
                    ->modalHeading('')
                    ->schema(fn () => ClinicalRecordForm::schema($patient?->id))->modalWidth('7xl')->modalSubmitActionLabel(__('clinical.save'))
                    ->extraModalWindowAttributes(['class' => 'clinical-record-modal'])
                    ->stickyModalFooter()->modalFooterActionsAlignment('end')->modalAutofocus(false)->closeModalByClickingAway(false)->closeModalByEscaping(false)->modalCloseButton(false)
                    ->modalCancelAction(fn ($action) => $action->extraAttributes(['x-on:click.capture' => "if (!confirm('".__('clinical.discard_record')."')) { event.preventDefault(); event.stopImmediatePropagation(); }"]))
                    ->beforeFormValidated(fn ($livewire) => self::assertDraftAdded($livewire))
                    ->action(function (array $data, $livewire) use ($patient): void {
                        if ($patient) { $data['patient_id'] = $patient->id; }
                        self::saveValidated($livewire, $data);
                        Notification::make()->success()->title(__('clinical.saved'))->send();
                    }),
            ])->recordUrl(null)->recordAction('viewClinical')->recordActions([
                Action::make('viewClinical')->label(__('clinical.view'))->modalHeading(__('clinical.title'))->modalWidth('6xl')
                    ->view('filament.clinical.row-details-action')
                    ->extraModalWindowAttributes(['class'=>'clinical-details-modal'])
                    ->extraModalFooterActions(fn (ClinicalHistoryEntry $record) => [
                        self::contextPdfAction($record, 'ka', 'recordPdfKa', 'PDF — ქართული'),
                        self::contextPdfAction($record, 'en', 'recordPdfEn', 'PDF — English'),
                    ])
                    ->stickyModalFooter()->modalFooterActionsAlignment('end')->modalCancelActionLabel(__('clinical.close'))
                    ->modalSubmitAction(false)->modalContent(function (ClinicalHistoryEntry $record) use ($patient) {
                        $raw = app(ClinicalHistoryReader::class)->details($record, $patient?->id);
                        $selectedPatient = Patient::findOrFail($record->patient_id);
                        return view('filament.clinical.details', [
                            'clinical' => app(\App\Services\ClinicalHistoryPresentation::class)->visit($raw, app()->getLocale()),
                            'fullHistory' => app(\App\Services\ClinicalFullHistory::class)->visits($selectedPatient),
                            'historyPatient' => $selectedPatient,
                        ]);
                    }),
                Action::make('clinicalAudit')->label(__('clinical.audit'))->visible(fn (ClinicalHistoryEntry $record) => $record->source === 'clinical' && Gate::allows('audit', ClinicalRecord::findOrFail($record->source_id)))
                    ->icon('heroicon-o-clock')->iconButton()->size('xs')->tooltip('შესწორებების ისტორია')
                    ->modalHeading(__('clinical.audit'))->modalSubmitAction(false)->modalCancelActionLabel(__('clinical.close'))
                    ->modalContent(function (ClinicalHistoryEntry $record) use ($patient) {
                        abort_unless($record->source === 'clinical', 403);
                        Gate::authorize('audit', ClinicalRecord::findOrFail($record->source_id));
                        $audits = app(ClinicalHistoryReader::class)->details($record, $patient?->id, null, true)['audits'];
                        $labAudits = app(\App\Services\ClinicalLabAssociation::class)->recordAudits(ClinicalRecord::findOrFail($record->source_id));
                        return view('filament.clinical.audit', ['audits' => collect([...$audits, ...$labAudits])
                            ->sortBy(fn ($a) => \Illuminate\Support\Carbon::createFromFormat('d.m.Y H:i', $a['date'])->timestamp)->values()->all()]);
                    }),
                Action::make('editClinical')->label(__('clinical.edit'))
                    ->icon('heroicon-o-pencil-square')->iconButton()->size('xs')->tooltip('შესწორება')
                    ->modalHeading('')
                    ->visible(fn (ClinicalHistoryEntry $record) => $record->source === 'visit' ? (auth()->user()?->is_active && auth()->user()?->isOwner()) : Gate::allows('update', ClinicalRecord::findOrFail($record->source_id)))
                    ->fillForm(fn (ClinicalHistoryEntry $record) => self::editData($record, $patient))
                    ->schema(fn (ClinicalHistoryEntry $record) => ClinicalRecordForm::schema($patient?->id ?? ($record->source === 'visit' ? (int)$record->patient_id : null), $record->source === 'clinical' ? (int)$record->source_id : null, $record->source === 'visit'))
                    ->modalWidth('7xl')->modalSubmitActionLabel(__('clinical.save'))
                    ->extraModalWindowAttributes(['class' => 'clinical-record-modal'])
                    ->stickyModalFooter()->modalFooterActionsAlignment('end')->modalAutofocus(false)->closeModalByClickingAway(false)->closeModalByEscaping(false)->modalCloseButton(false)
                    ->modalCancelAction(fn ($action) => $action->extraAttributes(['x-on:click.capture' => "if (!confirm('".__('clinical.discard_record')."')) { event.preventDefault(); event.stopImmediatePropagation(); }"]))
                    ->beforeFormValidated(fn ($livewire) => self::assertDraftAdded($livewire))
                    ->action(function (array $data, ClinicalHistoryEntry $record, $livewire) use ($patient): void {
                        if ($record->source === 'visit') {
                            abort_unless(auth()->user()?->isOwner() && auth()->user()?->is_active,403);
                            $original = self::editData($record,$patient);
                            $data['patient_id'] = $original['patient_id'];
                            self::saveValidated($livewire, $data);
                        } else {
                            $source = self::editable($record, $patient);
                            self::saveValidated($livewire, $data, $source->id);
                        }
                        Notification::make()->success()->title(__('clinical.saved'))->send();
                    }),
            ])->defaultSort(fn ($query) => $query->orderByDesc('treatment_date')->orderByDesc('source_id')->orderBy('entry_key'))
            ->paginated([10, 25, 50])->defaultPaginationPageOption(10)->emptyStateHeading(__('clinical.title'));
    }

    private static function contextPdfAction(ClinicalHistoryEntry $record, string $language, string $name, string $label): Action
    {
        $single = route('patients.clinical-record.pdf', [$record->patient_id, $record->entry_key, $language]);
        $full = route('patients.clinical-history.pdf', ['patient'=>$record->patient_id, 'language'=>$language, 'period'=>'all']);
        // Read the reactive mode from this modal, never from list filters or a global store.
        $destination = "Alpine.\$data(\$el.closest('.clinical-details-modal').querySelector('.clinical-details')).fullHistoryOpen ? "
            .\Illuminate\Support\Js::from($full)->toHtml()." : ".\Illuminate\Support\Js::from($single)->toHtml();
        return Action::make($name)->label($label)->size('sm')->url($single)
            ->extraAttributes(['x-bind:href'=>$destination])
            ->openUrlInNewTab()->close(false)->livewireClickHandlerEnabled(false);
    }

    private static function assertDraftAdded($livewire): void
    {
        if (filled($livewire->mountedActions[0]['data']['pending_patient_id'] ?? null)) {
            Notification::make()->danger()->persistent()->title(__('clinical.patient_change_explanation'))->send();
            throw \Illuminate\Validation\ValidationException::withMessages(['patient_id' => __('clinical.patient_change_explanation')]);
        }
        if ($livewire->mountedActions[0]['data']['clinical_draft_pending'] ?? false) {
            Notification::make()->danger()->persistent()->title(__('clinical.add_draft_first'))->send();
            throw \Illuminate\Validation\ValidationException::withMessages(['procedures' => __('clinical.add_draft_first')]);
        }
    }

    private static function saveValidated($livewire, array $data, ?int $recordId = null): void
    {
        try {
            app(ClinicalRecordWriter::class)->save($data, $recordId);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            Notification::make()->danger()->persistent()->title(__('clinical.validation.invalid'))
                ->body(implode(' ', array_unique(\Illuminate\Support\Arr::flatten($exception->errors()))))->send();
            $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $target = in_array($field, ['patient_id','doctor_id','treatment_date','notes','recommendations'], true) ? $field : 'procedures';
                $errors[$path.'.'.$target] = [...($errors[$path.'.'.$target] ?? []), ...$messages];
            }
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    private static function editable(ClinicalHistoryEntry $entry, ?Patient $patient): ClinicalRecord
    {
        abort_unless($entry->source === 'clinical', 403);
        $record = ClinicalRecord::when($patient, fn ($q) => $q->where('patient_id', $patient->id))->findOrFail($entry->source_id);
        Gate::authorize('update', $record);
        return $record;
    }

    private static function editData(ClinicalHistoryEntry $entry, ?Patient $patient): array
    {
        if ($entry->source === 'clinical') return app(ClinicalRecordWriter::class)->formData(self::editable($entry,$patient));
        abort_unless(auth()->user()?->isOwner() && auth()->user()?->is_active,403);
        $reader = app(ClinicalHistoryReader::class);
        $entry = $reader->query($patient?->id)->where('entry_key',$entry->entry_key)->firstOrFail();
        $raw = $reader->details($entry,$patient?->id);
        return ['patient_id'=>$entry->patient_id,'doctor_id'=>$entry->doctor_id,'treatment_date'=>$entry->treatment_date->toDateString(),
            'request_key'=>(string)\Illuminate\Support\Str::uuid(),'notes'=>$raw['notes'],'procedures'=>collect($raw['procedures'])->map(fn ($p) => [
                'direction'=>'therapy','type'=>$p['suggested_type'],'source_visit_item_id'=>$p['source_visit_item_id'], 'source_confirmed'=>false,
                'source_visit_id'=>$p['source_visit_id'] ?? null,'source_inferred'=>$p['inferred'],
                'teeth'=>$p['details']['teeth'],'quantity'=>$p['details']['quantity'],'description'=>$p['label'],'notes'=>$p['details']['notes'],
                'treatment_date'=>$entry->treatment_date->toDateString()])->all()];
    }
}
