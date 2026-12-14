<?php

namespace App\Filament\Concerns;

use App\Filament\Actions\SalaryAllocationFields;
use App\Filament\Support\SalaryCalculationPreview;
use App\Models\Doctor;
use App\Models\SalarySettlement;
use App\Models\Visit;
use App\Models\VisitTreatmentCase;
use App\Services\DirectExpenseService;
use App\Services\DoctorSalaryHistory;
use App\Services\IsraeliDoctorPayoutHistory;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\SalaryRoundingClosureService;
use App\Services\SalarySettlementService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

trait InteractsWithDoctorSalary
{
    public function israeliSalaryHistoryAction(): Action
    {
        return Action::make('israeliSalaryHistory')->label(__('salaries.history'))
            ->visible(fn (): bool => auth()->user()?->canViewSalaryHistory() ?? false)
            ->modalHeading(__('israeli-payout-history.title'))->modalWidth('7xl')
            ->modalSubmitAction(false)->modalCancelActionLabel(__('israeli-payout-history.close'))
            ->registerModalActions([
                fn (): Action => $this->payIsraeliSalaryAction(),
                fn (): Action => $this->closeSalaryRoundingAction(),
                fn (): Action => $this->israeliPayoutDetailsAction(),
            ])
            ->modalContent(function () {
                abort_unless(auth()->user()?->canViewSalaryHistory(), 403);
                $settlements = app(DoctorSalaryHistory::class)->forDoctor($this->salaryDoctorId())
                    ->where('patient_group_slug', \App\Models\PatientGroup::ISRAEL_PARTNER_SLUG);

                return view('filament.resources.doctors.salary-history-records', ['settlements' => $settlements, 'showPaymentDetails' => true]);
            });
    }

    public function israeliPayoutDetailsAction(): Action
    {
        return Action::make('israeliPayoutDetails')->label(__('israeli-payout-history.details'))
            ->visible(fn (): bool => auth()->user()?->canViewSalaryHistory() ?? false)
            ->modalHeading(__('israeli-payout-history.title'))->modalWidth('7xl')
            ->modalSubmitAction(false)->modalCancelActionLabel(__('israeli-payout-history.close'))
            ->modalContent(function (array $arguments) {
                abort_unless(auth()->user()?->canViewSalaryHistory(), 403);
                $entry = app(IsraeliDoctorPayoutHistory::class)->find($this->salaryDoctorId(), (string) ($arguments['key'] ?? ''));

                return view('filament.resources.doctors.israeli-payout-details', compact('entry'));
            });
    }

    public function closeSalaryRoundingAction(): Action
    {
        return Action::make('closeSalaryRounding')->label('ნაშთის დახურვა')->visible(fn () => auth()->user()?->isOwner())
            ->record(function (array $arguments) {
                abort_unless(auth()->user()?->isOwner(), 403);

                return SalarySettlement::where('doctor_id', $this->salaryDoctorId())->findOrFail($arguments['settlement'] ?? 0);
            })
            ->requiresConfirmation()->modalHeading('ნაშთის დახურვა — დამატებითი თანხა არ გაიცემა')->modalSubmitActionLabel('ვადასტურებ ნაშთის დახურვას')
            ->fillForm(fn (SalarySettlement $record) => ['expected_adjustment' => app(IsraeliSalaryPayoutService::class)->remaining($record), 'confirmed' => false, 'large_confirmed' => false])
            ->schema([
                TextEntry::make('amounts')->hiddenLabel()->state(fn (SalarySettlement $record) => 'დარიცხული: '.$record->salary_total.' GEL; ფაქტობრივად გაცემული: '.$record->payouts()->get()->sum(fn ($p) => $p->actual_paid_gel ?? $p->allocations()->sum('gel_equivalent')).' GEL; ნაშთი / კორექტირება: '.app(IsraeliSalaryPayoutService::class)->remaining($record).' GEL. დამატებითი cash/bank გადახდა არ შეიქმნება.'),
                Hidden::make('expected_adjustment'),
                TextInput::make('reason')->label('კორექტირების მიზეზი')->required()->minLength(3)->maxLength(2000),
                Checkbox::make('confirmed')->label(fn (SalarySettlement $record) => 'ვადასტურებ '.app(IsraeliSalaryPayoutService::class)->remaining($record).' GEL კორექტირებას')->default(false)->accepted(),
                Checkbox::make('large_confirmed')->label('ვადასტურებ დიდ სხვაობას და მის ჩამოწერას')->default(false)->visible(fn (SalarySettlement $record) => app(IsraeliSalaryPayoutService::class)->remaining($record) > 10),
            ])->action(function (SalarySettlement $record, array $data) {
                app(SalaryRoundingClosureService::class)->closeOutstanding($record->id, $data, auth()->user());
                $this->refreshDoctorSalaryViews();
                Notification::make()->success()->title('ხელფასი სრულად დახურულია.')->send();
            });
    }

    public function payIsraeliSalaryAction(): Action
    {
        return Action::make('payIsraeliSalary')->label(__('salary-payout.pay_remaining'))
            ->visible(fn () => auth()->user()?->isOwner() || auth()->user()?->isAdministrator())
            ->model(SalarySettlement::class)
            ->record(fn (array $arguments) => SalarySettlement::query()->where('doctor_id', $this->salaryDoctorId())
                ->where('uses_allocations', true)->with('payouts.allocations')->withSum('payouts as paid_gel', 'total_gel')
                ->findOrFail($arguments['settlement'] ?? 0))
            ->modalHeading(fn (SalarySettlement $record) => $record->doctor->full_name.' — '.__('salary-payout.pay_remaining'))
            ->modalWidth('5xl')->modalSubmitActionLabel(__('salary-payout.confirm'))
            ->extraModalWindowAttributes(['class' => 'renome-israeli-salary-modal'])
            ->schema([
                View::make('filament.resources.doctors.salary-payout-history')->viewData(fn (SalarySettlement $record) => ['settlement' => $record, 'showPayButton' => false]),
                ...SalaryAllocationFields::make(fn ($get, SalarySettlement $record) => (float) $record->amount_payable, fn ($record) => $record->paid_gel),
            ])
            ->action(function (SalarySettlement $record, array $data) {
                app(IsraeliSalaryPayoutService::class)->payRemaining($record->id, $data['allocations'] ?? [], $data['payout_request_key'], auth()->user(), (bool) ($data['deduct_external'] ?? false), closure: SalaryAllocationFields::closureApproval($data));
                $this->refreshDoctorSalaryViews();
                Notification::make()->success()->title(__('salary-payout.saved'))->send();
            });
    }

    public ?int $activeSalaryDoctorId = null;

    private function refreshDoctorSalaryViews(): void
    {
        SalaryCalculationPreview::clear();
        if (isset($this->record) && $this->record instanceof Doctor) {
            $this->record->clearCompensationSummaryCache();
        }

        // Filament normally renders action modals only; refresh the page balances too.
        $this->forceRender();
    }

    public ?int $salaryHistoryDoctorId = null;

    public function prepareDoctorSalary(int $doctorId): void
    {
        $this->activeSalaryDoctorId = $doctorId;
        $this->salaryHistoryDoctorId = null;
    }

    public function toggleDoctorSalaryHistory(int $doctorId): void
    {
        abort_unless(auth()->user()?->canViewSalaryHistory(), 403);
        abort_unless($this->activeSalaryDoctorId === $doctorId, 403);
        $this->salaryHistoryDoctorId = $this->salaryHistoryDoctorId === $doctorId ? null : $doctorId;
    }

    public function isDoctorSalaryHistoryVisible(int $doctorId): bool
    {
        return (bool) auth()->user()?->canViewSalaryHistory()
            && $this->salaryHistoryDoctorId === $doctorId;
    }

    /** @return Collection<int, SalarySettlement> */
    public function doctorSalaryHistory(int $doctorId): Collection
    {
        if (! $this->isDoctorSalaryHistoryVisible($doctorId)) {
            return collect();
        }

        return app(DoctorSalaryHistory::class)->forDoctor($doctorId);
    }

    public function undoSettlement(int $settlementId, SalarySettlementService $service): void
    {
        abort_unless(auth()->user()?->isOwner(), 403);
        $doctorId = $this->salaryDoctorId();
        $undone = $service->undo($settlementId, $doctorId);

        if ($undone) {
            Doctor::query()->find($doctorId)?->clearCompensationSummaryCache();
        }

        SalaryCalculationPreview::clear();
        $this->dispatch('$refresh');
        Notification::make()
            ->status($undone ? 'success' : 'warning')
            ->title($undone ? 'ხელფასის დაფიქსირება გაუქმდა.' : 'ჩანაწერი უკვე გაუქმებულია ან აღარ არსებობს.')
            ->send();
    }

    public function saveSalaryExpense(
        int $itemId,
        ?int $expenseId,
        mixed $name,
        mixed $amount,
        DirectExpenseService $service,
    ): bool {
        try {
            $service->save($this->unsettledDoctorItem($itemId), $expenseId, $name, $amount);
            SalaryCalculationPreview::clear();
            Notification::make()->success()->title('შენახულია')->send();

            return true;
        } catch (ValidationException $exception) {
            $this->salaryExpenseError((string) collect($exception->errors())->flatten()->first());
        } catch (Throwable $exception) {
            report($exception);
            $this->salaryExpenseError('დაფიქსირდა ტექნიკური შეცდომა. ძველი მნიშვნელობა შენარჩუნებულია.');
        }

        return false;
    }

    public function deleteSalaryExpense(int $itemId, int $expenseId, DirectExpenseService $service): void
    {
        try {
            $service->delete($this->unsettledDoctorItem($itemId), $expenseId);
            SalaryCalculationPreview::clear();
            Notification::make()->success()->title('შენახულია')->send();
        } catch (Throwable $exception) {
            report($exception);
            $this->salaryExpenseError('ხარჯი ვერ წაიშალა.');
        }
    }

    public function setOwnerSplitOverride(int $visitId, string $mode): void
    {
        $doctor = Doctor::query()->findOrFail($this->salaryDoctorId());
        abort_unless($doctor->isOwnerSplitDoctor(), 403);
        abort_unless(in_array($mode, ['auto', 'on', 'off'], true), 422);

        Visit::query()
            ->whereKey($visitId)
            ->where('doctor_id', $doctor->getKey())
            ->whereHas('treatmentCaseItems', fn (Builder $query): Builder => $query->salaryUnsettled())
            ->firstOrFail()
            ->update(['owner_split_override' => $mode === 'auto' ? null : $mode]);
        SalaryCalculationPreview::clear();
    }

    private function salaryDoctorId(): int
    {
        $doctorId = $this->activeSalaryDoctorId
            ?? (isset($this->record) && $this->record instanceof Doctor ? $this->record->getKey() : null);

        abort_unless($doctorId, 404);

        return (int) $doctorId;
    }

    private function unsettledDoctorItem(int $itemId): VisitTreatmentCase
    {
        return VisitTreatmentCase::query()
            ->salaryUnsettled()
            ->whereHas('visit', fn (Builder $query): Builder => $query->where('doctor_id', $this->salaryDoctorId()))
            ->findOrFail($itemId);
    }

    private function salaryExpenseError(string $message): void
    {
        Notification::make()->danger()->title('ხარჯი ვერ შეინახა')->body($message)->send();
    }
}
