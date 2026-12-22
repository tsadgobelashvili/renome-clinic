<?php

namespace App\Filament\Support;

use App\Models\CashboxDay;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\View;
use Illuminate\Validation\ValidationException;

final class CashboxCorrectionForm
{
    public static function fields(?string $from = null): array
    {
        return [
            View::make('filament.pages.cashbox-correction-review')->viewData(fn () => [
                'manualDays' => $from ? CashboxDay::whereDate('date', '>=', $from)->where('status', 'closed')
                    ->where(fn ($query) => $query->where('automatically_closed', false)
                        ->orWhereDate('date', '<', \App\Services\AutomaticCashboxClosing::START))->orderBy('date')->get() : collect(),
            ]),
            Textarea::make('correction_reason')->label(__('cashbox.correction_reason'))->rows(2)->maxLength(2000)
                ->required($from && CashboxDay::whereDate('date', '>=', $from)->where('status', 'closed')->exists()),
            Checkbox::make('review_manual_closing')->label(__('cashbox.review_manual_closing'))
                ->helperText(__('cashbox.review_help'))->default(false),
        ];
    }

    public static function execute($livewire, callable $change): mixed
    {
        try {
            return $change();
        } catch (ValidationException $exception) {
            $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn ($messages, $field) => [$path.'.'.$field => $messages])->all());
        }
    }
}
