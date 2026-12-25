@if($settlement->uses_allocations)
    @php
        $paid = (float) ($settlement->paid_gel ?? $settlement->payouts->sum('total_gel'));
        $closure = $settlement->roundingClosure;
        $remaining = $closure ? 0.0 : max(0, round((float) $settlement->amount_payable - $paid, 2));
    @endphp
    <div class="space-y-2 rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10" data-salary-settlement="{{ $settlement->id }}">
        <div class="flex flex-wrap justify-between gap-2">
            <span>{{ $settlement->period_start->format('d.m.Y') }} — {{ $settlement->period_end->format('d.m.Y') }}</span>
            <strong>{{ __('salary-payout.salary') }}: {{ \App\Support\Currency::format($settlement->salary_total, 'GEL') }}</strong>
        </div>
        @if($settlement->salary_advance_applied > 0)<p>ხელფასის ავანსი: {{ \App\Support\Currency::format($settlement->salary_advance_applied, 'GEL') }} · დარჩენილი გასაცემი: {{ \App\Support\Currency::format($settlement->amount_payable, 'GEL') }}</p>@endif
        <div class="flex flex-wrap justify-between gap-2 text-xs"><span>{{ $settlement->payouts->sum('external_deduction_gel') > 0 ? 'დაფარული (გაცემა + დაქვითვა)' : __('salary-payout.paid') }}: {{ \App\Support\Currency::format($paid, 'GEL') }}</span><strong>{{ __('salary-payout.remaining') }}: {{ \App\Support\Currency::format($remaining, 'GEL') }}</strong></div>
        @if($closure)
            <div>ფაქტობრივად გაცემული: {{ \App\Support\Currency::format($settlement->payouts->sum(fn($p) => $p->actual_paid_gel ?? $p->allocations->sum('gel_equivalent')), 'GEL') }}</div>
            <div>დამრგვალების კორექტირება: {{ \App\Support\Currency::format($closure->adjustment_gel,'GEL') }} · სრულად დახურული</div>
            <div class="text-xs">{{ $closure->reason }} · {{ $closure->approved_at->format('d.m.Y H:i') }} · #{{ $closure->approved_by }}</div>
        @endif
        <p>{{ __('israeli-compensation.method') }}: {{ __('employees.payroll.'.(($settlement->israeli_payment_method ?? 'cash') === 'bank_transfer' ? 'bank' : 'cash')) }}</p>
        <details class="text-xs"><summary class="cursor-pointer">{{ __('salary-payout.payments') }}</summary>
            @foreach($settlement->payouts as $payout)
                <div class="mt-2 text-gray-500">{{ $payout->created_at->format('d.m.Y H:i') }}</div>
                @if($showPaymentDetails ?? false)
                    <x-filament::button size="xs" color="gray" wire:click="mountAction('israeliPayoutDetails', { key: 'payout:{{ $payout->id }}' })">{{ __('israeli-payout-history.details') }}</x-filament::button>
                @endif
                @if($payout->rounding_snapshot !== null)
                    <div>{{ __('salary-payout.actual_paid') }}: {{ \App\Support\Currency::format($payout->actual_paid_gel, 'GEL') }}</div>
                    @if($payout->advance_applied_gel > 0)<div>{{ __('salary-payout.advance_applied') }}: {{ \App\Support\Currency::format($payout->advance_applied_gel, 'GEL') }}</div>@endif
                    @foreach($payout->rounding_snapshot['credits'] as $currency => $amount)
                        @if($amount > 0)<div>{{ __('salary-payout.new_advance') }}: {{ \App\Support\Currency::format($amount, $currency) }}</div>@endif
                    @endforeach
                @endif
                @if($payout->external_deduction_gel > 0)
                    <div>გარე სამუშაოების დაქვითვა: {{ \App\Support\Currency::format($payout->external_deduction_gel, 'GEL') }}</div>
                    <div>რეალურად გაცემული: {{ \App\Support\Currency::format($payout->actual_paid_gel ?? ($payout->total_gel - $payout->external_deduction_gel), 'GEL') }}</div>
                    @foreach($payout->externalDeductions()->with('charge.work.labCase')->get() as $deduction)
                        <div>#{{ $deduction->charge->work->lab_case_id }} · {{ $deduction->charge->work->labCase->patient_display }} · {{ strtoupper($deduction->charge->work->material) }} — {{ \App\Support\Currency::format($deduction->amount, 'GEL') }}</div>
                    @endforeach
                @endif
                @foreach($payout->allocations as $allocation)
                    <div class="mt-1">{{ \App\Support\Currency::format($allocation->amount, $allocation->currency) }} · {{ $allocation->source === 'withdrawn_cash' ? \App\Models\FinanceTransaction::CASH_SOURCES['withdrawn_cash'] : __('salaries.'.$allocation->source) }} @if($allocation->currency === 'USD') · {{ __('salary-payout.rate') }} {{ rtrim(rtrim($allocation->exchange_rate, '0'), '.') }} @endif · {{ \App\Support\Currency::format($allocation->gel_equivalent, 'GEL') }}</div>
                @endforeach
            @endforeach
        </details>
        @if($settlement->relationLoaded('items'))
            <details class="text-xs"><summary class="cursor-pointer">{{ __('salary-payout.work') }}</summary>
                @foreach($settlement->items as $item)
                    <div class="mt-2 flex flex-wrap justify-between gap-2">
                        @if($item->visit_id)
                            <span>{{ $item->visit?->visit_date?->format('d.m.Y') }} · {{ $item->visit?->patient?->full_name }} · {{ ($item->visitTreatmentCase ?? $item->incrementalProcedure)?->display_name }} ×{{ $item->quantity_snapshot }}</span>
                        @else
                            <span>{{ $item->labMainWork?->labCase?->case_date?->format('d.m.Y') }} · {{ $item->labMainWork?->labCase?->patient?->lab_name }} · {{ strtoupper($item->labMainWork?->material ?? '') }} ×{{ $item->quantity_snapshot }}</span>
                        @endif
                        <strong>{{ \App\Support\Currency::format($item->doctor_share_snapshot, 'GEL') }}</strong>
                    </div>
                @endforeach
            </details>
        @endif
        @if(($showPayButton ?? true) && $remaining > 0)
            <x-filament::button size="xs" wire:click="mountAction('payIsraeliSalary', { settlement: {{ $settlement->id }} })">{{ __('salary-payout.pay_remaining') }}</x-filament::button>
            @if(auth()->user()?->isOwner())<x-filament::button size="xs" color="gray" wire:click="mountAction('closeSalaryRounding', { settlement: {{ $settlement->id }} })">ნაშთის დახურვა</x-filament::button>@endif
        @endif
    </div>
@endif
