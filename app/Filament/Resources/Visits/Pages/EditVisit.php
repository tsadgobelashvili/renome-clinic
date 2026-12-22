<?php

namespace App\Filament\Resources\Visits\Pages;

use App\Enums\PaymentMethod;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Visits\Schemas\VisitForm;
use App\Filament\Resources\Visits\VisitResource;
use App\Filament\Support\CashboxCorrectionForm;
use App\Models\PartnerPatientPayment;
use App\Models\Payment;
use App\Models\Visit;
use App\Services\PaymentProcessor;
use App\Services\VisitCancellationService;
use App\Services\VisitPaymentRouting;
use App\Services\VisitPaymentSubmission;
use App\Services\VisitWithoutPayment;
use App\Support\Currency;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EditVisit extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = VisitResource::class;

    protected function getRedirectUrl(): string
    {
        return Dashboard::getUrl();
    }

    public function getTitle(): string
    {
        return 'ვიზიტის რედაქტირება';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        if (! $this->record->is_cancelled) {
            return 'ვიზიტის ტიპი: '.$this->record->type_label;
        }

        $details = $this->record->cancelled_at?->timezone(config('app.timezone'))->format('d.m.Y H:i');
        $reason = filled($this->record->cancellation_reason) ? ' — '.$this->record->cancellation_reason : '';

        return 'გაუქმებული ვიზიტი'.($details ? ' · '.$details : '').$reason;
    }

    public function removeConsultationAction(): Action
    {
        return Action::make('removeConsultation')
            ->label(app()->getLocale() === 'en' ? 'Remove consultation' : 'კონსულტაციის მოხსნა')
            ->color('danger')->outlined()->size('sm')
            ->icon('heroicon-o-minus-circle')
            ->visible(fn (): bool => $this->record->visit_type === 'consultation' && Gate::allows('update', $this->record))
            ->requiresConfirmation()
            ->modalHeading(app()->getLocale() === 'en' ? 'Remove consultation' : 'კონსულტაციის მოხსნა')
            ->modalDescription('მოიხსნება მხოლოდ კონსულტაციის კლასიფიკაცია. ვიზიტი, პროცედურები, თანხები და გადახდები უცვლელი დარჩება.')
            ->action(function (): void {
                Gate::authorize('update', $this->record);
                DB::transaction(function (): void {
                    $visit = Visit::query()->lockForUpdate()->findOrFail($this->record->getKey());
                    if ($visit->visit_type !== 'consultation') {
                        return;
                    }

                    $items = $visit->treatmentCaseItems()->with('treatmentCase')->get();
                    $type = $items->isNotEmpty() && $items->every(fn ($item): bool => $item->treatmentCase?->category === 'tomography')
                        ? 'diagnostic'
                        : 'treatment';

                    // Classification correction only: normal saving hooks clear fees and
                    // recalculate discounts. Preserve all financial/history fields here.
                    Visit::query()->whereKey($visit->getKey())->update(['visit_type' => $type]);
                });
                Notification::make()->success()->title('კონსულტაციის კლასიფიკაცია მოხსნილია.')->send();
                $this->redirect(VisitResource::getUrl('edit', ['record' => $this->record]));
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancelVisit')
                ->label('ვიზიტის გაუქმება')
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->visible(fn (): bool => (auth()->user()?->isOwner() ?? false) && ! $this->record->is_cancelled)
                ->requiresConfirmation()
                ->modalHeading('ვიზიტის გაუქმება')
                ->modalDescription(fn (Visit $record): string => 'ვიზიტი დარჩება ისტორიაში, ხოლო მასთან დაკავშირებული გადახდები და აქტიური ფინანსური და სტატისტიკური ეფექტები გაუქმდება.'
                    .(PartnerPatientPayment::query()->where('patient_id', $record->patient_id)->whereNull('visit_id')->exists()
                        ? ' პაციენტის ძველი, ვიზიტთან დაუკავშირებელი ისრაელის გადახდები ავტომატურად არ გაუქმდება — ისინი ცალკე გადაამოწმეთ.' : ''))
                ->modalSubmitActionLabel('ვიზიტის გაუქმება')
                ->schema([
                    Textarea::make('reason')->label('გაუქმების მიზეზი')->maxLength(500)->rows(3),
                ])
                ->action(function (array $data, VisitCancellationService $service): void {
                    abort_unless(auth()->user()?->isOwner(), 403);
                    $this->record = $service->cancel($this->record, auth()->user(), $data['reason'] ?? null);
                    Notification::make()->success()->title('ვიზიტი გაუქმებულია.')->send();
                    $this->redirect(VisitResource::getUrl('edit', ['record' => $this->record]));
                }),
            Action::make('editHistoricalPayment')
                ->label('რედაქტირება')
                ->extraAttributes(['class' => 'hidden'])
                ->visible(fn (): bool => auth()->user()?->isOwner() ?? false)
                ->modalHeading('გადახდის რედაქტირება')
                ->modalSubmitActionLabel('შენახვა')
                ->modalCancelActionLabel('გაუქმება')
                ->fillForm(function (array $arguments): array {
                    abort_unless(auth()->user()?->isOwner(), 403);
                    $payment = $this->paymentForCorrection($arguments);

                    return [
                        'payment_date' => $payment->payment_date?->toDateString(),
                        'splits' => $payment->splits->map->only([
                            'payment_method', 'currency', 'amount', 'exchange_rate',
                        ])->all(),
                    ];
                })
                ->schema(fn (array $arguments): array => [
                    DatePicker::make('payment_date')->label('გადახდის თარიღი')->required(),
                    Repeater::make('splits')->label('გადახდის ნაწილები')->minItems(1)->required()->schema([
                        Select::make('payment_method')->label('მეთოდი')->options(PaymentMethod::options())->required()->native(false),
                        Select::make('currency')->label('ვალუტა')->options(array_combine(
                            array_keys(Currency::OPTIONS),
                            array_keys(Currency::OPTIONS),
                        ))->required()->native(false)->live(),
                        TextInput::make('amount')->label('თანხა')->numeric()->minValue(0.01)->step(0.01)->required(),
                        TextInput::make('exchange_rate')->label('USD კურსი')->numeric()->minValue(0.000001)->step(0.000001)
                            ->visible(fn ($get): bool => $get('currency') === 'USD')
                            ->required(fn ($get): bool => $get('currency') === 'USD'),
                    ])->columns(4)->reorderable(false),
                    ...CashboxCorrectionForm::fields($this->paymentForCorrection($arguments)->payment_date->toDateString()),
                ])
                ->action(function (array $data, array $arguments, PaymentProcessor $processor): void {
                    abort_unless(auth()->user()?->isOwner(), 403);
                    CashboxCorrectionForm::execute($this, fn () => $processor->correct(
                        $this->paymentForCorrection($arguments),
                        ['payment_date' => $data['payment_date'], 'correction_reason' => $data['correction_reason'] ?? null,
                            'review_manual_closing' => $data['review_manual_closing'] ?? false],
                        $data['splits'],
                    ));
                    $this->refreshPaymentHistory();
                    Notification::make()->success()->title('გადახდა განახლდა.')->send();
                }),
            Action::make('voidHistoricalPayment')
                ->label('გაუქმება')
                ->extraAttributes(['class' => 'hidden'])
                ->color('danger')
                ->visible(fn (): bool => auth()->user()?->isOwner() ?? false)
                ->requiresConfirmation()
                ->modalHeading('გადახდის გაუქმება')
                ->modalDescription('გადახდა დარჩება ისტორიაში, მაგრამ აღარ ჩაითვლება ვიზიტის, სალაროსა და ფინანსების აქტიურ თანხებში.')
                ->modalSubmitActionLabel('გადახდის გაუქმება')
                ->schema(fn (array $arguments): array => CashboxCorrectionForm::fields($this->paymentForCorrection($arguments)->payment_date->toDateString()))
                ->action(function (array $data, array $arguments, PaymentProcessor $processor): void {
                    abort_unless(auth()->user()?->isOwner(), 403);
                    CashboxCorrectionForm::execute($this, fn () => $processor->void($this->paymentForCorrection($arguments), $data));
                    $this->refreshPaymentHistory();
                    Notification::make()->success()->title('გადახდა გაუქმებულია.')->send();
                }),
            DeleteAction::make()
                ->disabled(fn (Visit $record): bool => $record->is_cancelled || $record->payments()->exists())
                ->tooltip(fn (Visit $record): ?string => $record->payments()->exists()
                    ? 'ვიზიტის წაშლა შეუძლებელია, რადგან მას გადახდების ისტორია აქვს.'
                    : null),
        ];
    }

    private function paymentForCorrection(array $arguments): Payment
    {
        return $this->record->payments()->with('splits')->findOrFail($arguments['payment'] ?? null);
    }

    private function refreshPaymentHistory(): void
    {
        $this->record->refresh();
        $this->dispatch('$refresh');
    }

    /** @param array{amount: mixed, splits: array<int, array{payment_method: string, amount: mixed}>} $data */
    public function submitPayment(array $data): void
    {
        $this->submitCombinedPayment($data);
    }

    public function submitCombinedPayment(array $data): void
    {
        $this->record = app(VisitPaymentSubmission::class)->run($this->record->patient_id,
            [...$data, 'visit_id' => $this->record->id], function (int $submission) use ($data) {
                $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                app(VisitPaymentRouting::class)->postCombined($this->record->fresh(), $data, $submission);

                return $this->record->fresh();
            });
        $this->dispatch('$refresh');
        Notification::make()->success()->title('გადახდა წარმატებით დაემატა.')->send();
    }

    public function getCurrentRemainingAmount(): ?float
    {
        $state = $this->form->getRawState();
        if ($state['israeli_without_payment'] ?? false) {
            return 0.0;
        }

        if (blank($state['total_price'] ?? null)) {
            return null;
        }

        $totalPrice = (float) $state['total_price'];
        $discountValue = (float) ($state['discount_value'] ?? 0);
        $discountAmount = ($state['discount_type'] ?? 'amount') === 'percent'
            ? round($totalPrice * $discountValue / 100, 2)
            : $discountValue;
        $currency = $state['currency'] ?? $this->record->currency ?? 'GEL';
        $paidAmount = app(VisitPaymentRouting::class)->gross($this->record)['ct'] > 0 ? app(VisitPaymentRouting::class)->paid($this->record) : (float) $this->record->payments()->where('currency', $currency)->sum('amount');

        return app(PaymentProcessor::class)->amountDue($totalPrice - $discountAmount, $paidAmount);
    }

    public function getStagedPaidAmount(): float
    {
        $state = $this->form->getRawState();
        $currency = $state['currency'] ?? $this->record->currency ?? 'GEL';

        return app(VisitPaymentRouting::class)->gross($this->record)['ct'] > 0 ? app(VisitPaymentRouting::class)->paid($this->record) : round((float) $this->record->payments()->where('currency', $currency)->sum('amount'), 2);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $state = $this->form->getRawState();
        app(VisitWithoutPayment::class)->validateForm($state);
        VisitForm::validateVisitTypeItems((string) ($state['visit_type'] ?? 'treatment'), (array) ($state['treatmentCaseItems'] ?? []), 'data.treatmentCaseItems');
        VisitForm::validatePatientTreatmentRequirement(
            $state['patient_id'] ?? null,
            (array) ($state['treatmentCaseItems'] ?? []),
        );
        $data['total_price'] = Visit::totalFromTreatmentItemState(
            $state['treatmentCaseItems'] ?? [],
            $this->record->total_price,
            ($state['visit_type'] ?? 'treatment') === 'consultation'
                ? ($state['consultation_fee'] ?? 0)
                : 0,
            $state['currency'] ?? $this->record->currency ?? 'GEL',
        );

        return $data;
    }

    protected function afterSave(): void
    {
        $this->record->syncTreatmentItemsTotal();
    }
}
