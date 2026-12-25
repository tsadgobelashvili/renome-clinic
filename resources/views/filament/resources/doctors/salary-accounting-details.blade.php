@if(collect($accountingRows)->contains(fn($row)=>!empty($row['receipt_based']) || !empty($row['owner_review_reasons'])))
    <details class="rounded-lg border border-gray-200 text-xs dark:border-white/10" data-salary-accounting-details>
        <summary class="cursor-pointer px-3 py-2 font-medium text-gray-600 dark:text-gray-300">{{ __('clinic-compensation.details') }}</summary>
        <div class="divide-y divide-gray-100 px-3 dark:divide-white/10">
            @foreach($accountingRows as $detailRow)
                @if(!empty($detailRow['receipt_based']) || !empty($detailRow['owner_review_reasons']))
                    <section class="py-2" aria-label="Visit #{{ $detailRow['visit_id'] }}">
                        <div class="font-semibold">Visit #{{ $detailRow['visit_id'] }} · {{ $detailRow['visit_date'] }}</div>
                        @if(!empty($detailRow['owner_review_reasons']))
                            <p class="mt-1 text-warning-700">{{ __('clinic-compensation.review') }}</p>
                        @endif
                        @if(!empty($detailRow['expense_evidence']))
                            <p class="mt-1 text-warning-700">{{ __('clinic-compensation.expense_conflict') }}</p>
                            @foreach($detailRow['expense_evidence'] as $evidence)
                                <p>{{ __('clinic-compensation.current_expenses') }}: {{ \App\Support\Currency::format($evidence['current_minor']/100, $detailRow['currency']) }}
                                    · {{ __('clinic-compensation.historical_expenses') }}: {{ \App\Support\Currency::format($evidence['historical_minor']/100, $detailRow['currency']) }}</p>
                            @endforeach
                        @endif
                        @if(!empty($detailRow['historical_rounding_information']))
                            <p class="mt-1 text-gray-500">{{ __('clinic-compensation.historical_rounding') }}</p>
                            <p>{{ __('clinic-compensation.rounding_doctor') }}: {{ \App\Support\Currency::format($detailRow['historical_rounding_information']['doctor_difference_minor']/100,$detailRow['currency']) }}
                                · {{ __('clinic-compensation.rounding_counterpart') }}: {{ \App\Support\Currency::format($detailRow['historical_rounding_information']['counterpart_difference_minor']/100,$detailRow['currency']) }}</p>
                        @endif
                        @if(!empty($detailRow['legacy_owner_evidence']['rounding_difference_minor']))
                            <p class="mt-1 text-gray-500">{{ __('clinic-compensation.historical_rounding_total') }}:
                                {{ \App\Support\Currency::format($detailRow['legacy_owner_evidence']['rounding_difference_minor']/100,$detailRow['currency']) }}</p>
                        @endif
                        @if(!empty($detailRow['receipt_based']))
                            <dl class="mt-1 grid gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                                @if(!empty($detailRow['receipt_dates']))<div><dt class="inline text-gray-500">{{ __('clinic-compensation.receipts') }}:</dt> <dd class="inline">{{ implode(', ', $detailRow['receipt_dates']) }}</dd></div>@endif
                                @foreach([
                                    'allocated' => array_sum(array_column($detailRow['items'],'previous_compensation')),
                                    'allocated_counterpart' => $detailRow['previous_counterpart_compensation'] ?? 0,
                                    'cumulative' => $detailRow['cumulative_paid_total'] ?? 0,
                                    'carry' => $detailRow['carry_forward_compensation'] ?? 0,
                                    'period' => $detailRow['period_compensation'] ?? 0,
                                    'period_math' => $detailRow['period_mathematical_doctor_entitlement'] ?? 0,
                                    'expense_basis' => $detailRow['cumulative_expense_total'] ?? 0,
                                ] as $label => $value)
                                    @if($value != 0)<div><dt class="inline text-gray-500">{{ __('clinic-compensation.'.$label) }}:</dt> <dd class="inline">{{ \App\Support\Currency::format($value,$detailRow['currency']) }}</dd></div>@endif
                                @endforeach
                                @foreach($detailRow['accepted_expense_evidence'] ?? [] as $evidence)
                                    <div><dt class="inline text-gray-500">{{ __('clinic-compensation.accepted_expense') }}:</dt> <dd class="inline">{{ \App\Support\Currency::format($evidence['amount_minor']/100,$detailRow['currency']) }}</dd></div>
                                @endforeach
                            </dl>
                        @endif
                    </section>
                @endif
            @endforeach
        </div>
    </details>
@endif
