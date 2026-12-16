<?php

namespace App\Filament\Support;

use App\Services\ClinicalExportSelection;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class ClinicalHistoryExportAction
{
    public static function make($patient): Action
    {
        return Action::make('exportClinical')
            ->label('ისტორიის ექსპორტი')->modalHeading('ისტორიის ექსპორტი')
            ->modalWidth('5xl')->modalSubmitActionLabel('PDF')
            ->visible(fn () => value($patient) && Gate::allows('exportClinicalHistory', value($patient)))
            ->schema([
                Select::make('language')->label('ენა')
                    ->options(['ka' => 'ქართული — PDF', 'en' => 'English — PDF'])
                    ->default('ka')->required()->in(['ka', 'en'])->native()
                    ->extraFieldWrapperAttributes(['style' => 'max-width:240px']),
                ViewField::make('record_keys')->hiddenLabel()
                    ->default(fn () => app(ClinicalExportSelection::class)->entries(value($patient))->pluck('entry_key')->all())
                    ->live()->rules(['required', 'array', 'min:1'])
                    ->validationMessages([
                        'required' => 'აირჩიეთ მინიმუმ ერთი ჩანაწერი.',
                        'min' => 'აირჩიეთ მინიმუმ ერთი ჩანაწერი.',
                    ])
                    ->view('filament.clinical.export-selection')
                    ->viewData(fn () => ['rows' => app(ClinicalExportSelection::class)->rows(value($patient))]),
            ])
            ->modalSubmitAction(fn ($action, $livewire) => $action
                ->disabled(empty(data_get($livewire->mountedActions, '0.data.record_keys')))
                // Keep Filament's form-processing binding from overriding the empty-selection state.
                ->extraAttributes(['x-bind:disabled' => 'isProcessing || ! $wire.mountedActions[0]?.data?.record_keys?.length']))
            ->action(function (array $data) use ($patient) {
                $record = value($patient);
                app(ClinicalExportSelection::class)->entries($record, $data['record_keys'] ?? []);
                // Keep large selections out of the redirect URL; revalidate on every export request.
                $ticket = (string) Str::uuid();
                session()->put('clinical_export_selection.'.$ticket, ['patient_id' => $record->id, 'keys' => $data['record_keys']]);

                return redirect()->to(route('patients.clinical-history.pdf', [
                    'patient' => $record, 'language' => $data['language'], 'selection' => $ticket,
                ]));
            });
    }
}
