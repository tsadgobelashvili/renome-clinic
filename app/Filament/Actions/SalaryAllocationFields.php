<?php

namespace App\Filament\Actions;

use App\Models\Doctor;
use App\Models\FinanceTransaction;
use App\Models\PatientGroup;
use App\Services\ExternalLabDebt;
use App\Services\IsraeliSalaryPayoutCarry;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\NbgExchangeRate;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Illuminate\Support\Str;

class SalaryAllocationFields
{
    public static function make(\Closure $salary, ?\Closure $paid = null, ?\Closure $allowEmpty = null, ?\Closure $accrued = null): array
    {
        $grossSalary = $salary;
        $deduction = fn (Get $get, $record): float => $get('deduct_external')
            ? min(max(0, (float) $grossSalary($get, $record) - ($paid ? (float) $paid($record) : 0)),
                app(ExternalLabDebt::class)->balance($record instanceof Doctor ? $record->id : $record->doctor_id)) : 0;
        $salary = fn (Get $get, $record): float => (float) $grossSalary($get, $record) - $deduction($get, $record);
        $preview = function (Get $get, $record, array $rows) use ($grossSalary, $paid, $deduction): array {
            return app(IsraeliSalaryPayoutCarry::class)->preview($record instanceof Doctor ? $record->id : $record->doctor_id,
                max(0, (float) $grossSalary($get, $record) - ($paid ? (float) $paid($record) : 0)), $rows,
                $deduction($get, $record));
        };
        $balances = fn ($record) => app(IsraeliSalaryPayoutCarry::class)->balances($record instanceof Doctor ? $record->id : $record->doctor_id);
        $autoFill = function (Get $get, Set $set, Component $component, $record) use ($preview): void {
            $repeater = $component->getContainer()->getParentComponent();
            $root = $repeater->getGetCallback();
            if ($record instanceof Doctor && $root('patient_group') !== PatientGroup::ISRAEL_PARTNER_SLUG) {
                return;
            }
            self::loadRate($get, $set);
            $key = $component->getContainer()->getStatePath(false);
            $other = collect($repeater->getState())->except($key)->sum(fn ($row) => IsraeliSalaryPayoutService::equivalent($row));
            $remaining = max(0, round($preview($root, $record, [])['remaining_gel'] - $other, 2));
            $set('amount', self::remainingAmount($remaining, $get('currency') ?? 'USD', (float) $get('exchange_rate')));
        };

        return [
            Checkbox::make('close_salary_rounding')->label('ხელფასის სრულად დახურვა')->default(false)->live()->columnSpanFull()
                ->visible(fn () => auth()->user()?->isOwner())
                ->afterStateUpdated(function (Set $set) {
                    $set('closure_confirmed', false);
                    $set('closure_large_confirmed', false);
                    $set('closure_expected', null);
                }),
            TextEntry::make('closure_warning')->hiddenLabel()->columnSpanFull()->visible(fn (Get $get) => (bool) $get('close_salary_rounding'))
                ->state(fn (Get $get, $record) => self::closureDifference($preview($get, $record, $get('allocations') ?? [])).' GEL — '.(abs(self::closureDifference($preview($get, $record, $get('allocations') ?? []))) > 10 ? 'დიდი სხვაობაა. ეს თანხა არ გადაიცემა მომავალ ხელფასზე.' : 'არაფულადი კორექტირება; მომავალ ხელფასზე არ გადავა.')),
            TextInput::make('closure_reason')->label('კორექტირების მიზეზი')->maxLength(2000)->minLength(3)
                ->visible(fn (Get $get) => (bool) $get('close_salary_rounding'))->required(fn (Get $get) => (bool) $get('close_salary_rounding'))->columnSpanFull(),
            Hidden::make('closure_expected'),
            Checkbox::make('closure_confirmed')->label(fn (Get $get, $record) => 'ვადასტურებ კორექტირებას: '.self::closureDifference($preview($get, $record, $get('allocations') ?? [])).' GEL')
                ->default(false)->live()->visible(fn (Get $get) => (bool) $get('close_salary_rounding'))->accepted(fn (Get $get) => (bool) $get('close_salary_rounding'))
                ->afterStateUpdated(function ($state, Set $set, Get $get, $record) use ($preview) {
                    $set('closure_expected', $state ? self::closureDifference($preview($get, $record, $get('allocations') ?? [])) : null);
                }),
            Checkbox::make('closure_large_confirmed')->label('ვადასტურებ დიდ სხვაობას და მის სრულად ჩამოწერას')->default(false)
                ->visible(fn (Get $get, $record) => (bool) $get('close_salary_rounding') && abs(self::closureDifference($preview($get, $record, $get('allocations') ?? []))) > 10),
            TextEntry::make('payout_composition_notice')->hiddenLabel()
                ->state(__('israeli-payout-history.allocation_notice'))->columnSpanFull(),
            Checkbox::make('deduct_external')->label('გარე სამუშაოების დაქვითვა')
                ->helperText('მონიშვნის შეცვლისას გასაცემი თანხის განაწილება თავიდან ივსება.')->default(false)->live()->columnSpanFull()
                ->afterStateUpdated(function (Get $get, Set $set, $record) use ($preview) {
                    $remaining = $preview($get, $record, [])['remaining_gel'];
                    $row = collect($get('allocations') ?? [])->first() ?? ['source' => 'israeli', 'currency' => 'GEL', 'exchange_rate' => null];
                    $row['amount'] = self::remainingAmount($remaining, $row['currency'] ?? 'GEL', (float) ($row['exchange_rate'] ?? 0));
                    $set('allocations', $remaining > 0 ? [$row] : []);
                }),
            View::make('filament.resources.doctors.external-lab-debt')->columnSpanFull()
                ->visible(fn (Get $get) => (bool) $get('deduct_external'))
                ->viewData(fn (Get $get, $record) => [
                    'charges' => app(ExternalLabDebt::class)->outstanding($record instanceof Doctor ? $record->id : $record->doctor_id),
                    'gross' => max(0, (float) $grossSalary($get, $record) - ($paid ? (float) $paid($record) : 0)),
                    'deduction' => $deduction($get, $record),
                ]),
            Hidden::make('payout_request_key')->default(fn () => (string) Str::uuid())->required(),
            View::make('filament.resources.doctors.salary-allocation-totals')->columnSpanFull()->viewData(function (Get $get, $record) use ($salary, $paid, $grossSalary, $preview, $accrued) {
                $total = (float) $salary($get, $record);
                $allocated = round(collect($get('allocations') ?? [])->sum(fn ($row) => IsraeliSalaryPayoutService::equivalent($row)), 2);

                $alreadyPaid = $paid ? (float) $paid($record) : 0.0;

                $carry = $preview($get, $record, $get('allocations') ?? []);
                $roundingDifference = $carry['remaining_gel'] - $carry['advance_created_gel'];
                $closing = (bool) $get('close_salary_rounding');
                if ($closing) {
                    $carry['remaining_gel'] = 0;
                    $carry['credits']['GEL'] = 0;
                    $carry['advance_created_gel'] = 0;
                }

                return ['salary' => $accrued ? (float) $accrued($get, $record) : (float) ($record->salary_total ?? $grossSalary($get, $record)),
                    'roundingDifference' => $roundingDifference, 'closing' => $closing, 'usdAmount' => collect($get('allocations') ?? [])->where('currency', 'USD')->sum('amount'),
                    'deducted' => $carry['deducted_gel'], 'paid' => $alreadyPaid, 'allocated' => $allocated,
                    'remaining' => $carry['remaining_gel'], 'carry' => $carry];
            }),
            Repeater::make('allocations')->hiddenLabel()->addActionLabel(__('salary-payout.add'))
                ->extraAttributes(['class' => 'renome-salary-allocations'])->compact()
                ->table([
                    TableColumn::make(__('employees.payroll.currency'))->width('6rem'),
                    TableColumn::make(__('salary-payout.source'))->width('8rem'),
                    TableColumn::make(__('salary-payout.amount'))->width('8rem'),
                    TableColumn::make(__('salary-payout.rate'))->width('7rem'),
                    TableColumn::make(__('salary-payout.equivalent')),
                ])
                ->addAction(fn (Action $action) => $action->link()->size('xs'))
                ->deleteAction(fn (Action $action) => $action->color('gray')->size('xs'))
                ->extraItemActions([
                    Action::make('fillRemaining')->label(__('salary-payout.fill_remaining'))->link()->size('xs')
                        ->action(function (array $arguments, Repeater $component, Get $get, $record) use ($preview) {
                            $rows = $component->getState();
                            $key = $arguments['item'];
                            if (! isset($rows[$key])) {
                                return;
                            }
                            if (($rows[$key]['currency'] ?? 'USD') === 'USD' && blank($rows[$key]['exchange_rate'] ?? null)) {
                                $rows[$key]['exchange_rate'] = self::officialRate();
                            }
                            $other = collect($rows)->except($key)->sum(fn ($row) => IsraeliSalaryPayoutService::equivalent($row));
                            $remaining = max(0, round($preview($get, $record, [])['remaining_gel'] - $other, 2));
                            $rows[$key]['amount'] = self::remainingAmount($remaining, $rows[$key]['currency'] ?? 'GEL', (float) ($rows[$key]['exchange_rate'] ?? 0));
                            $component->state($rows);
                        }),
                ])
                ->defaultItems(1)->minItems(fn (Get $get, $record) => $get('deduct_external') || ($allowEmpty && $allowEmpty($get, $record))
                    || $balances($record)['GEL'] > 0 ? 0 : 1)->maxItems(20)->reorderable(false)->columnSpanFull()->live()
                ->schema([
                    Select::make('currency')->label(__('employees.payroll.currency'))->options(['GEL' => 'GEL', 'USD' => 'USD'])->default('USD')->required()->selectablePlaceholder(false)->live()
                        ->afterStateUpdated(function (Get $get, Set $set, $component, $record) use ($autoFill) {
                            if ($get('currency') === 'USD') {
                                $set('source', 'israeli');
                            }
                            $autoFill($get, $set, $component, $record);
                        }),
                    Select::make('source')->label(__('salary-payout.source'))->options(fn (Get $get) => [
                        'israeli' => __('salaries.israeli'),
                        ...($get('currency') === 'GEL' ? ['withdrawn_cash' => FinanceTransaction::CASH_SOURCES['withdrawn_cash']] : []),
                    ])->default('israeli')->required()->selectablePlaceholder(false)->live(),
                    TextInput::make('amount')->label(__('salary-payout.amount'))->numeric()->type('text')->minValue(0.01)->step(0.01)->required()->live(debounce: 150),
                    TextInput::make('exchange_rate')->label(__('salary-payout.rate'))->numeric()->minValue(0.000001)->step(0.000001)
                        ->visible(fn (Get $get) => $get('currency') === 'USD')->required(fn (Get $get) => $get('currency') === 'USD')->live(debounce: 150)
                        ->afterStateHydrated(function (Get $get, Set $set, $component, $record) use ($autoFill) {
                            if (blank($get('amount'))) {
                                $autoFill($get, $set, $component, $record);
                            }
                        }),
                    TextEntry::make('gel_equivalent')->label(__('salary-payout.equivalent'))
                        ->state(fn (Get $get) => Currency::format(IsraeliSalaryPayoutService::equivalent(['amount' => $get('amount'), 'currency' => $get('currency'), 'exchange_rate' => $get('exchange_rate')]), 'GEL')),
                ]),

        ];
    }

    public static function remainingAmount(float $remaining, string $currency, float $rate): ?float
    {
        if ($remaining <= 0 || ($currency === 'USD' && $rate <= 0)) {
            return null;
        }
        $rate = $currency === 'USD' ? $rate : 1;
        $amount = round($remaining / $rate, 2);
        if (round($amount * $rate, 2) > round($remaining, 2)) {
            $amount = round($amount - 0.01, 2);
        }

        return $amount > 0 ? $amount : null;
    }

    private static function closureDifference(array $carry): string
    {
        return number_format(round($carry['remaining_gel'] - $carry['advance_created_gel'], 2), 2, '.', '');
    }

    public static function closureApproval(array $data): ?array
    {
        if (empty($data['close_salary_rounding'])) {
            return null;
        }

        return ['confirmed' => $data['closure_confirmed'] ?? false, 'expected_adjustment' => $data['closure_expected'] ?? null,
            'reason' => $data['closure_reason'] ?? '', 'large_confirmed' => $data['closure_large_confirmed'] ?? false];
    }

    private static function loadRate(Get $get, Set $set): void
    {
        if ($get('currency') !== 'USD' || filled($get('exchange_rate'))) {
            return;
        }
        $set('exchange_rate', self::officialRate());
    }

    public static function defaultRow(float $remaining): array
    {
        $rate = self::officialRate();

        return ['currency' => 'USD', 'source' => 'israeli', 'exchange_rate' => $rate,
            'amount' => self::remainingAmount($remaining, 'USD', (float) $rate)];
    }

    private static function officialRate(): ?float
    {
        try {
            return app(NbgExchangeRate::class)->usdGel();
        } catch (\Throwable $exception) {
            report($exception);
            Notification::make()->warning()->title(__('salary-payout.rate_unavailable'))->send();

            return null;
        }
    }
}
