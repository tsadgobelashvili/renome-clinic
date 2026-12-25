<?php

namespace App\Filament\Actions;

use App\Filament\Support\SalaryCalculationPreview;
use App\Models\Doctor;
use App\Models\PatientGroup;
use App\Services\DoctorCompensationCalculator;
use App\Services\EmployeeAdvanceService;
use App\Services\IsraeliLabSalaryItems;
use App\Services\IsraeliManualLabSalaryCases;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\SalarySettlementService;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class DoctorSalaryAction
{
    public static function make(bool $standalone = false): Action
    {
        $action = Action::make('calculateSalary')
            ->label('ხელფასის დათვლა')
            ->icon('heroicon-o-calculator')
            ->color('primary')
            ->modalHeading(fn (Doctor $record): string => $record->full_name.' — ხელფასის დათვლა')
            ->modalWidth(fn (Action $action): Width => ($action->getRawData()['patient_group'] ?? null) === PatientGroup::ISRAEL_PARTNER_SLUG
                ? Width::FiveExtraLarge : Width::SevenExtraLarge)
            ->modalSubmitActionLabel(fn (Action $action): string => ($action->getRawData()['patient_group'] ?? null) === PatientGroup::ISRAEL_PARTNER_SLUG ? __('salary-payout.confirm') : 'ხელფასის დაფიქსირება')
            ->extraModalWindowAttributes(fn (Action $action): array => [
                'class' => ($action->getRawData()['patient_group'] ?? null) === PatientGroup::ISRAEL_PARTNER_SLUG
                    ? 'renome-israeli-salary-modal' : '',
            ])
            ->modalCancelActionLabel('დახურვა')
            ->registerModalActions([
                fn ($livewire): Action => $livewire->israeliSalaryHistoryAction(),
                fn ($livewire): Action => $livewire->payIsraeliSalaryAction(),
                fn ($livewire): Action => $livewire->closeSalaryRoundingAction(),
            ])
            ->visible(function (): bool {
                $user = auth()->user();

                return $user?->isOwner() || $user?->isAdministrator();
            })
            ->fillForm(function (Doctor $record, array $arguments, $livewire): array {
                $livewire->prepareDoctorSalary($record->getKey());

                return self::initialData($record, $arguments);
            })
            ->schema([
                Grid::make()->columns(4)->schema([
                    Select::make('patient_group')
                        ->label('წყარო')
                        ->options([
                            PatientGroup::CLINIC_SLUG => 'Clinic',
                            PatientGroup::ISRAEL_PARTNER_SLUG => 'Israeli',
                        ])
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Set $set, Get $get, Doctor $record): void {
                            $group = $state ?: PatientGroup::CLINIC_SLUG;
                            $set('cutoff_visit_id', null);
                            $set('from', app(DoctorCompensationCalculator::class)
                                ->defaultPeriodStart($record->getKey(), $group));
                            self::resetLabSelection($record, $get, $set);
                            if ($group === PatientGroup::ISRAEL_PARTNER_SLUG) {
                                $remaining = app(\App\Services\IsraeliSalaryPayoutCarry::class)->preview($record->id,
                                    self::salaryPayable($record, $get), [], $get('deduct_external') ? app(\App\Services\ExternalLabDebt::class)->balance($record->id) : 0)['remaining_gel'];
                                $set('allocations', [SalaryAllocationFields::defaultRow($remaining)]);
                                $set('close_salary_rounding', false);
                                $set('closure_confirmed', false);
                                $set('closure_large_confirmed', false);
                                $set('closure_expected', null);
                            }
                        }),
                    DatePicker::make('from')
                        ->suffixAction(Action::make('open_from_calendar')->label('კალენდარი')->icon('heroicon-o-calendar-days')
                            ->alpineClickHandler("\$el.closest('.fi-input-wrp').querySelector('.fi-fo-date-time-picker-trigger')?.click()"))
                        ->label(fn (Get $get): string => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG ? 'დან' : 'პერიოდის დასაწყისი')->required()
                        ->native(false)
                        ->closeOnDateSelection()
                        ->displayFormat('d.m.Y')->live()
                        ->afterStateUpdated(fn (Set $set, Get $get, Doctor $record) => self::resetLabSelection($record, $get, $set)),
                    DatePicker::make('until')
                        ->suffixAction(Action::make('open_until_calendar')->label('კალენდარი')->icon('heroicon-o-calendar-days')
                            ->alpineClickHandler("\$el.closest('.fi-input-wrp').querySelector('.fi-fo-date-time-picker-trigger')?.click()"))
                        ->label(fn (Get $get): string => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG ? 'მდე' : 'პერიოდის ბოლო')->required()
                        ->native(false)
                        ->closeOnDateSelection()
                        ->displayFormat('d.m.Y')->afterOrEqual('from')->live()
                        ->afterStateUpdated(fn (Set $set, Get $get, Doctor $record) => self::resetLabSelection($record, $get, $set)),
                    // Finalization snapshots exact included item IDs, including same-day visits.
                    Hidden::make('cutoff_visit_id'),
                    Hidden::make('approved_full_discount_item_ids')->default([])->rules(['array']),
                    TextInput::make('percentage')->label('ექიმის %')->numeric()->required()
                        ->hidden(fn (Get $get): bool => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG)
                        ->dehydratedWhenHidden()
                        ->minValue(fn (Get $get): float => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG ? 0 : 0.01)->maxValue(100)->step(0.01)->suffix('%')->live(debounce: 300),
                    TextEntry::make('clinic_payment_method')->label(__('clinic-payroll.doctor_method'))
                        ->state(fn (Doctor $record) => __('employees.payroll.'.($record->clinic_salary_payment_method ?? 'bank_transfer')))
                        ->visible(fn (Get $get) => $get('patient_group') === PatientGroup::CLINIC_SLUG),
                    TextEntry::make('doctor_salary_advance')->label('ხელფასის ავანსი (GEL)')
                        ->state(fn (Get $get, Doctor $record) => Currency::format(
                            (float) (self::salaryReport($record, $get)['totals']['GEL']['doctor_share'] ?? 0) - self::salaryPayable($record, $get), 'GEL')),
                    TextEntry::make('israeli_payment_method')->label(__('israeli-compensation.method'))
                        ->state(fn (Doctor $record) => __('employees.payroll.'.(($record->israeli_salary_payment_method ?? 'cash') === 'bank_transfer' ? 'bank' : 'cash')))
                        ->visible(fn (Get $get) => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG),
                    CheckboxList::make('selected_lab_work_ids')
                        ->label('ლაბორატორიული სამუშაოები')
                        ->options(fn (Get $get, Doctor $record): array => self::labOptions($record, $get))
                        ->view('filament.resources.doctors.israeli-salary-items')
                        ->viewData(fn (Get $get, Doctor $record): array => [
                            'rows' => collect(self::salaryReport($record, $get, true)['details'])->where('source_type', 'lab')->values()->all(),
                        ])
                        ->columns(1)->columnSpanFull()->live()
                        ->visible(fn (Get $get, Doctor $record): bool => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG && ! $record->usesManualIsraeliLabSalary())
                        ->required(fn (Get $get, Doctor $record): bool => collect(self::salaryReport($record, $get, true)['details'])->where('source_type', 'visit')->isEmpty())
                        ->minItems(fn (Get $get, Doctor $record): int => collect(self::salaryReport($record, $get, true)['details'])->where('source_type', 'visit')->isEmpty() ? 1 : 0),
                    ...(Gate::allows('manageCompensation', Doctor::class) ? [
                        Hidden::make('manual_case_amounts')->default([])->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, Doctor $record) => self::syncManualAllocation($record, $get, $set)),
                    ] : []),
                    CheckboxList::make('selected_manual_case_ids')->label(__('manual-lab-salary.title'))
                        ->options(fn (Get $get, Doctor $record): array => app(IsraeliManualLabSalaryCases::class)
                            ->eligible($record, $get('from'), $get('until'))->mapWithKeys(fn ($group) => [$group['id'] => $group['root']->patient?->lab_name ?? '—'])->all())
                        ->view('filament.resources.doctors.israeli-manual-case-salary')
                        ->viewData(fn (Get $get, Doctor $record): array => [
                            'rows' => collect(self::salaryReport($record, $get, true)['details'])->where('source_type', 'manual_lab_case')->all(),
                            'canEdit' => Gate::allows('manageCompensation', Doctor::class),
                        ])
                        ->columnSpanFull()->live()->disabled(fn (): bool => ! Gate::allows('manageCompensation', Doctor::class))
                        ->visible(fn (Get $get, Doctor $record): bool => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG && $record->usesManualIsraeliLabSalary())
                        ->afterStateUpdated(fn (Get $get, Set $set, Doctor $record) => self::syncManualAllocation($record, $get, $set)),
                    CheckboxList::make('selected_visit_ids')->label(__('israeli-compensation.visits'))->options(fn (Get $get, Doctor $record) => DoctorCompensationCalculator::selectableVisitRows(self::salaryReport($record, $get, true))->mapWithKeys(fn ($row) => [$row['visit_id'] => $row['patient']])->all())
                        ->view('filament.resources.doctors.israeli-visit-salary-items')->rules(['array'])->live()->columnSpanFull()
                        ->visible(fn (Get $get, Doctor $record): bool => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG && filled($record->israeli_visit_salary_type))
                        ->viewData(fn (Get $get, Doctor $record): array => [
                            'rows' => collect(self::salaryReport($record, $get, true)['details'])->where('source_type', 'visit'),
                            'method' => $record->israeli_salary_payment_method ?? 'cash',
                        ]),
                    Grid::make(1)->columnSpanFull()
                        ->visible(fn (Get $get) => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG)
                        ->schema(SalaryAllocationFields::make(fn (Get $get, Doctor $record) => self::salaryPayable($record, $get),
                            allowEmpty: fn (Get $get, Doctor $record): bool => self::salaryPayable($record, $get) === 0.0,
                            accrued: fn (Get $get, Doctor $record) => (float) (self::salaryReport($record, $get)['totals']['GEL']['doctor_share'] ?? 0))),
                    CheckboxList::make('selected_visit_ids')->options(fn (Get $get, Doctor $record) => DoctorCompensationCalculator::selectableVisitRows(self::salaryReport($record, $get, true))->mapWithKeys(fn ($row) => [$row['visit_id'] => $row['patient']])->all())
                        ->view('filament.resources.doctors.salary-calculation-modal')->rules(['array'])->live()
                        ->key('salary-report')
                        ->visible(fn (Get $get): bool => $get('patient_group') !== PatientGroup::ISRAEL_PARTNER_SLUG)
                        ->columnSpanFull()
                        ->viewData(fn (Get $get, Doctor $record, CheckboxList $component): array => [
                            'report' => self::salaryReport($record, $get), 'visitRows' => self::salaryReport($record, $get, true)['details'],
                            'approvalStatePath' => $component->getContainer()->getStatePath().'.approved_full_discount_item_ids',
                            'cutoffVisitId' => filled($get('cutoff_visit_id')) ? (int) $get('cutoff_visit_id') : null,
                            'lastSettled' => [],
                            'ownerSplitEligible' => $record->isOwnerSplitDoctor(),
                            'paymentCurrency' => $get('payment_currency') ?: Currency::DEFAULT,
                            'doctorId' => $record->getKey(),
                            'actualPaidUsd' => is_numeric($get('actual_paid_usd')) ? (float) $get('actual_paid_usd') : null,
                            'exchangeRate' => is_numeric($get('exchange_rate')) ? (float) $get('exchange_rate') : null,
                        ]),
                    View::make('filament.resources.doctors.salary-history')
                        ->columnSpanFull()
                        ->visible(fn (): bool => auth()->user()?->canViewSalaryHistory() ?? false)
                        ->viewData(fn (Doctor $record, $livewire, Get $get): array => [
                            'doctorId' => $record->getKey(),
                            'isIsraeli' => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG,
                            'historyVisible' => $livewire->isDoctorSalaryHistoryVisible($record->getKey()),
                            'settlements' => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG ? collect() : $livewire->doctorSalaryHistory($record->getKey()),
                        ]),
                ]),
            ])
            ->action(function (Doctor $record, array $data, SalarySettlementService $service): void {
                $user = auth()->user();
                abort_unless($user?->isOwner() || $user?->isAdministrator(), 403);

                if (($data['patient_group'] ?? null) === PatientGroup::ISRAEL_PARTNER_SLUG) {
                    app(IsraeliSalaryPayoutService::class)->finalizeAndPay($record->id, $data['from'], $data['until'],
                        $data['selected_lab_work_ids'] ?? [], $data['allocations'] ?? [], $data['payout_request_key'], $user, (bool) ($data['deduct_external'] ?? false),
                        $data['manual_case_amounts'] ?? [], $data['selected_manual_case_ids'] ?? [], $record->israeli_visit_salary_type ? ($data['selected_visit_ids'] ?? []) : null, closure: SalaryAllocationFields::closureApproval($data));
                    SalaryCalculationPreview::clear();
                    $record->clearCompensationSummaryCache();
                    Notification::make()->success()->title(__('salary-payout.saved'))->send();

                    return;
                }
                $service->settle(
                    $record->getKey(),
                    $data['from'],
                    $data['until'],
                    (float) $data['percentage'],
                    auth()->id(),
                    filled($data['cutoff_visit_id'] ?? null) ? (int) $data['cutoff_visit_id'] : null,
                    $data['patient_group'] ?? PatientGroup::CLINIC_SLUG,
                    approvedFullDiscountItemIds: $data['approved_full_discount_item_ids'] ?? [], selectedVisitIds: $data['selected_visit_ids'] ?? [],
                );
                SalaryCalculationPreview::clear();
                $record->clearCompensationSummaryCache();
                Notification::make()->success()->title('ხელფასი დაფიქსირდა.')->send();
            });

        if ($standalone) {
            $action
                ->model(Doctor::class)
                ->record(fn ($livewire): ?Doctor => filled($livewire->activeSalaryDoctorId)
                    ? Doctor::query()->findOrFail((int) $livewire->activeSalaryDoctorId)
                    : null)
                ->extraAttributes(['class' => 'hidden']);
        }

        return $action;
    }

    /** @return array<string, mixed> */
    private static function initialData(Doctor $doctor, array $arguments): array
    {
        $patientGroup = ($arguments['source'] ?? null) === 'israeli'
            ? PatientGroup::ISRAEL_PARTNER_SLUG
            : PatientGroup::CLINIC_SLUG;
        $from = $arguments['from'] ?? app(DoctorCompensationCalculator::class)
            ->defaultPeriodStart($doctor->getKey(), $patientGroup);
        $until = $arguments['until'] ?? today()->toDateString();
        $percentage = (float) ($doctor->compensation_percentage ?? 0);
        $selectedLabWorkIds = [];

        if ($patientGroup === PatientGroup::ISRAEL_PARTNER_SLUG) {
            $selectedLabWorkIds = app(IsraeliLabSalaryItems::class)
                ->eligible($doctor, $from, $until)
                ->modelKeys();
            $selectedLabWorkIds = array_map('strval', $selectedLabWorkIds);
        }

        return [
            'from' => $from,
            'until' => $until,
            'cutoff_visit_id' => null,
            'patient_group' => $patientGroup,
            'percentage' => $percentage,
            'payout_request_key' => (string) Str::uuid(),
            'allocations' => [['currency' => 'GEL', 'source' => 'israeli', 'amount' => null, 'exchange_rate' => null]],
            'selected_lab_work_ids' => $selectedLabWorkIds,
            'selected_visit_ids' => DoctorCompensationCalculator::selectableVisitRows(app(DoctorCompensationCalculator::class)->calculate($doctor->id, $from, $until, $percentage, patientGroup: $patientGroup, israeliLabOnly: $patientGroup === PatientGroup::ISRAEL_PARTNER_SLUG))->pluck('visit_id')->map('strval')->all(),
            'selected_manual_case_ids' => [], 'manual_case_amounts' => [],
            'approved_full_discount_item_ids' => [],
        ];
    }

    /** @return array<string, mixed> */
    private static function salaryReport(Doctor $doctor, Get $get, bool $allLabItems = false): array
    {
        $from = $get('from');
        $until = $get('until');
        $percentage = $get('percentage');

        if (blank($from) || blank($until) || $until < $from) {
            return ['totals' => [], 'details' => [], 'percentage' => 0.0];
        }

        $previewPercentage = is_numeric($percentage) ? (float) $percentage : 0.0;

        if ($previewPercentage < 0 || $previewPercentage > 100) {
            return ['totals' => [], 'details' => [], 'percentage' => $previewPercentage];
        }

        $arguments = [
            'doctorId' => $doctor->getKey(), 'from' => $from, 'until' => $until, 'percentage' => $previewPercentage,
            'cutoffVisitId' => filled($get('cutoff_visit_id')) ? (int) $get('cutoff_visit_id') : null,
            'patientGroup' => $get('patient_group') ?: PatientGroup::CLINIC_SLUG,
            'selectedLabWorkIds' => $allLabItems ? null : ($get('selected_lab_work_ids') ?? []),
            'israeliLabOnly' => $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG,
            'approvedFullDiscountItemIds' => $get('approved_full_discount_item_ids') ?? [],
            'manualCaseAmounts' => $get('manual_case_amounts') ?? [],
            'selectedManualCaseIds' => $allLabItems ? null : ($get('selected_manual_case_ids') ?? []),
            'selectedVisitIds' => $allLabItems ? null : $get('selected_visit_ids'),
        ];

        return SalaryCalculationPreview::remember('report:'.hash('sha256', json_encode($arguments)),
            fn (): array => app(DoctorCompensationCalculator::class)->calculate(...$arguments));
    }

    private static function labOptions(Doctor $doctor, Get $get): array
    {
        return collect(self::salaryReport($doctor, $get, true)['details'])
            ->where('source_type', 'lab')->mapWithKeys(fn (array $row): array => [
                $row['items'][0]['id'] => $row['patient'].' — '.$row['items'][0]['name'].' ×'.$row['items'][0]['quantity']
                    .' — '.Currency::format($row['doctor_share'], $row['currency'])
                    .' · '.$row['visit_date'].' · Lab #'.$row['lab_case_id'],
            ])->all();
    }

    private static function salaryPayable(Doctor $doctor, Get $get): float
    {
        $salary = (float) (self::salaryReport($doctor, $get)['totals']['GEL']['doctor_share'] ?? 0);

        return round($salary - array_sum(SalaryCalculationPreview::remember('advance:'.$doctor->id.':'.$salary, fn () => app(EmployeeAdvanceService::class)->doctorSalaryAllocation($doctor->id, 'GEL', $salary))), 2);
    }

    private static function resetLabSelection(Doctor $doctor, Get $get, Set $set): void
    {
        $set('cutoff_visit_id', null);
        $set('approved_full_discount_item_ids', []);
        $set('selected_manual_case_ids', []);
        $set('selected_visit_ids', DoctorCompensationCalculator::selectableVisitRows(self::salaryReport($doctor, $get, true))->pluck('visit_id')->map('strval')->all());
        $set('selected_lab_work_ids', $get('patient_group') === PatientGroup::ISRAEL_PARTNER_SLUG
            ? array_map('strval', array_keys(self::labOptions($doctor, $get))) : []);
    }

    private static function syncManualAllocation(Doctor $doctor, Get $get, Set $set): void
    {
        if (! Gate::allows('manageCompensation', Doctor::class) || ! $doctor->usesManualIsraeliLabSalary()) {
            return;
        }
        $total = (float) (self::salaryReport($doctor, $get)['totals']['GEL']['doctor_share'] ?? 0);
        $set('allocations', $total > 0 ? [['source' => 'israeli', 'currency' => 'GEL', 'amount' => $total, 'exchange_rate' => null]] : []);
    }
}
