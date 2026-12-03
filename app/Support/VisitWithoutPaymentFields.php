<?php

namespace App\Support;

use App\Services\VisitWithoutPayment;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

final class VisitWithoutPaymentFields
{
    public static function make(): array
    {
        return [
            Toggle::make('israeli_without_payment')->label(__('visit-without-payment.label'))
                ->helperText(__('visit-without-payment.help'))->default(false)->live()->columnSpanFull()
                ->visible(fn (Get $get) => $get('israeli_without_payment') || app(VisitWithoutPayment::class)->eligible([
                    'patient_id' => $get('patient_id'), 'visit_type' => $get('visit_type'), 'treatmentCaseItems' => $get('treatmentCaseItems'),
                ]))
                ->afterStateUpdated(function ($state, Set $set): void {
                    $set('confirm_clear_without_payment', false);
                    if ($state) {
                        $set('dashboard_payment_auto_sync', false);
                    }
                }),
            Checkbox::make('confirm_clear_without_payment')->label(__('visit-without-payment.confirm'))
                ->dehydrated(false)->live()->columnSpanFull()
                ->visible(fn (Get $get, $livewire) => $get('israeli_without_payment') && ($get('confirm_clear_without_payment')
                    || collect($get('paymentSplits') ?? [])->contains(fn ($row) => (float) ($row['amount'] ?? 0) > 0)
                    || (method_exists($livewire, 'hasPendingPayment') && $livewire->hasPendingPayment())))
                ->accepted()
                ->afterStateUpdated(function ($state, Get $get, Set $set, $livewire): void {
                    if (! $state || ! $get('israeli_without_payment')) {
                        return;
                    }
                    $set('paymentSplits', []);
                    $set('dashboard_payment_auto_sync', false);
                    if (method_exists($livewire, 'clearPendingPaymentForWithoutPayment')) {
                        $livewire->clearPendingPaymentForWithoutPayment();
                    }
                }),
        ];
    }
}
