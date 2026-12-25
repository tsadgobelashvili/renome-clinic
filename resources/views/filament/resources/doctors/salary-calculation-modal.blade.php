<div class="space-y-4">
    @foreach($report['details'] ?? [] as $reviewRow)
        @if(!empty($reviewRow['historical_rounding_information']))
            <p class="text-sm text-gray-500">{{ __('clinic-compensation.historical_rounding') }} — Visit #{{ $reviewRow['visit_id'] }}</p>
        @endif
        @if(!empty($reviewRow['owner_review_reasons']))
            <p role="alert" class="text-danger-600">{{ __('clinic-compensation.review') }} — Visit #{{ $reviewRow['visit_id'] }}</p>
            @if(!empty($reviewRow['expense_evidence']))
                <p role="alert" class="text-sm text-danger-600">{{ __('clinic-compensation.expense_conflict') }}</p>
            @endif
        @endif
    @endforeach
    @error('payroll')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
    @if ($lastSettled['last_settled_at'] ?? null)
        <div class="rounded-lg border border-primary-200 bg-primary-50 px-3 py-2 text-xs text-primary-800 dark:border-primary-500/30 dark:bg-primary-500/10 dark:text-primary-200">
            ბოლო დაფიქსირებული ხელფასი: {{ $lastSettled['last_settled_at']->format('d.m.Y H:i') }}
            — ჩათვლილი იყო: {{ $lastSettled['last_patient'] ?? '—' }}
            @if (filled($lastSettled['last_visit_id'] ?? null))
                (Visit #{{ $lastSettled['last_visit_id'] }})
            @endif
        </div>
    @endif

    @if (! empty($report['owner_split_preview']))
        <div class="space-y-2 rounded-lg border border-primary-200 bg-primary-50/60 px-3 py-2.5 dark:border-primary-500/30 dark:bg-primary-500/10">
            <div class="flex items-center gap-2">
                <span class="rounded-full bg-primary-100 px-2 py-0.5 text-[10px] font-semibold text-primary-700 dark:bg-primary-500/20 dark:text-primary-300">OWNER SPLIT</span>
                <span class="text-xs font-medium text-gray-700 dark:text-gray-200">Counterpart preview · not finalized yet</span>
            </div>
            @foreach ($report['owner_split_preview'] as $preview)
                <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs">
                    <span>{{ $preview['source_doctor'] }} share: <strong>{{ \App\Support\Currency::format($preview['source_share'], $preview['currency']) }}</strong></span>
                    <span class="text-primary-700 dark:text-primary-300">{{ $preview['counterpart_doctor'] }} receives: <strong>{{ \App\Support\Currency::format($preview['counterpart_share'], $preview['currency']) }}</strong></span>
                    <span class="text-gray-500">Net basis after expenses: {{ \App\Support\Currency::format($preview['net_basis'], $preview['currency']) }}</span>
                </div>
            @endforeach
        </div>
    @endif

    @forelse ($report['totals'] as $currency => $totals)
        @if (($totals['owner_split_received'] ?? 0) > 0)
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-primary-200 bg-primary-50 px-3 py-2 text-xs dark:border-primary-500/30 dark:bg-primary-500/10">
                <span>ექიმის ხელფასი: <strong>{{ \App\Support\Currency::format($totals['normal_doctor_share'] ?? 0, $currency) }}</strong></span>
                <span class="text-success-600">Owner Split მიღებული: <strong>+{{ \App\Support\Currency::format($totals['owner_split_received'], $currency) }}</strong></span>
                <span>სულ: <strong>{{ \App\Support\Currency::format($totals['doctor_share'], $currency) }}</strong></span>
            </div>
        @endif
        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
            @foreach ([
                ['სრული ღირებულება', $totals['total_value']],
                ['გადახდილი', $totals['paid_total']],
                ['დარჩენილი', $totals['outstanding_total']],
                ['პირდაპირი ხარჯები', $totals['expense_total']],
                ['საბაზო თანხა', $totals['base_total']],
                ['ექიმის %', $report['percentage'], true],
                ['საბოლოო ხელფასი', $totals['doctor_share']],
            ] as $summary)
                <div class="rounded-lg border border-gray-200 px-3 py-2 dark:border-white/10">
                    <div class="text-[11px] text-gray-500">{{ $summary[0] }}</div>
                    <div class="mt-0.5 whitespace-nowrap text-sm font-semibold text-gray-950 dark:text-white">
                        {{ ($summary[2] ?? false) ? number_format((float) $summary[1], 2).'%' : \App\Support\Currency::format((float) $summary[1], $currency) }}
                    </div>
                </div>
            @endforeach
        </div>
    @empty
        <div class="rounded-lg border border-gray-200 px-3 py-4 text-sm text-gray-500 dark:border-white/10">
            არჩეულ პერიოდში დაუხურავი სამუშაო არ მოიძებნა.
        </div>
    @endforelse

    @if (($report['patient_group'] ?? null) === \App\Models\PatientGroup::ISRAEL_PARTNER_SLUG && isset($report['totals']['GEL']))
        @php
            $gelSalaryBasis = (float) $report['totals']['GEL']['doctor_share'];
            $previewPayment = ($paymentCurrency ?? 'GEL') === 'USD' && (float) ($exchangeRate ?? 0) > 0
                ? round($gelSalaryBasis / (float) $exchangeRate, 2)
                : $gelSalaryBasis;
        @endphp
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-info-200 bg-info-50 px-3 py-2 text-xs dark:border-info-500/30 dark:bg-info-500/10">
            <span>GEL საფუძველი: <strong>{{ \App\Support\Currency::format($gelSalaryBasis, 'GEL') }}</strong></span>
            @if (($paymentCurrency ?? 'GEL') === 'USD')
                <span>კურსი: <strong>{{ (float) ($exchangeRate ?? 0) > 0 ? number_format((float) $exchangeRate, 6) : '—' }}</strong></span>
                @if ((float) ($exchangeRate ?? 0) > 0)
                    <span>Converted salary: {{ \App\Support\Currency::format($previewPayment, 'USD') }}</span>
                    @include('filament.resources.doctors.israeli-salary-payout')
                @endif
            @else
                <span class="text-info-700 dark:text-info-300">გასაცემი GEL: <strong>{{ \App\Support\Currency::format($previewPayment, 'GEL') }}</strong></span>
            @endif
        </div>
    @endif

    @if ($visitRows ?? $report['details'])
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
            <table class="w-full min-w-[1180px] text-xs">
                <thead class="bg-gray-50 text-[11px] font-medium text-gray-500 dark:bg-white/5">
                    <tr>
                        @if(isset($visitRows))<th class="w-10 px-2.5 py-2 text-center">@include('filament.resources.doctors.visit-salary-select-all')</th>@endif
                        <th class="px-2.5 py-2 text-left">თარიღი</th>
                        <th class="px-2.5 py-2 text-left">პაციენტი</th>
                        <th class="px-2.5 py-2 text-left">მანიპულაციები</th>
                        <th class="px-2.5 py-2 text-right">სრული ღირებულება</th>
                        <th class="px-2.5 py-2 text-right">გადახდილი</th>
                        <th class="px-2.5 py-2 text-right">დარჩენილი</th>
                        <th class="px-2.5 py-2 text-right">პირდაპირი ხარჯი</th>
                        <th class="px-2.5 py-2 text-right">საბაზო თანხა</th>
                        <th class="px-2.5 py-2 text-right">ექიმის წილი</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach (($visitRows ?? $report['details']) as $row)
                        <tr
                            @class([
                                'align-top',
                                'bg-success-50 ring-1 ring-inset ring-success-300 dark:bg-success-500/10 dark:ring-success-500/40' => filled($row['visit_id']) && filled($cutoffVisitId) && (int) $row['visit_id'] === (int) $cutoffVisitId,
                            ])
                            wire:key="salary-row-{{ $row['source_key'] }}"
                        >
                            @if(isset($visitRows))<td class="px-2.5 py-2 text-center">@include('filament.resources.doctors.visit-salary-checkbox')</td>@endif
                            <td class="whitespace-nowrap px-2.5 py-2">
                                <div>{{ $row['visit_date'] }}</div>
                                @if(!empty($row['receipt_based']))
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.receipts') }}: {{ implode(', ', $row['receipt_dates']) }}</div>
                                @endif
                                <div class="text-[10px] text-gray-500">
                                    {{ ($row['source_type'] ?? 'visit') === 'lab' ? 'Lab #'.$row['lab_case_id'] : 'Visit #'.$row['visit_id'] }}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 font-medium text-gray-950 dark:text-white">
                                <div>{{ $row['patient'] }}</div>
                                <div class="text-[10px] font-normal text-gray-500">{{ $row['patient_group_name'] }}</div>
                                @if ($row['salary_from_original_value'] ?? false)
                                    <div class="text-[10px] font-normal text-gray-500" title="ხელფასი საწყისი ღირებულებიდან{{ filled($row['discount_reason'] ?? null) ? ' — '.$row['discount_reason'] : '' }}">100% ფასდაკლება</div>
                                @endif
                                @if ($ownerSplitEligible && filled($row['visit_id']))
                                    <div class="mt-1 flex items-center gap-1">
                                        @if ($row['owner_split'])
                                            <span class="rounded bg-primary-50 px-1.5 py-0.5 text-[10px] font-medium text-primary-700 dark:bg-primary-500/10 dark:text-primary-300">Owner Split 50/50</span>
                                        @endif
                                        <select
                                            class="h-6 rounded-md border-gray-300 py-0 pl-1.5 pr-6 text-[10px] dark:border-white/10 dark:bg-gray-900"
                                            wire:change="setOwnerSplitOverride({{ $row['visit_id'] }}, $event.target.value)"
                                            aria-label="Owner Split რეჟიმი"
                                        >
                                            <option value="auto" @selected($row['owner_split_override'] === null)>Auto</option>
                                            <option value="on" @selected($row['owner_split_override'] === 'on')>On</option>
                                            <option value="off" @selected($row['owner_split_override'] === 'off')>Off</option>
                                        </select>
                                    </div>
                                @endif
                            </td>
                            <td class="max-w-xs px-2.5 py-2">
                                <div x-data="{ expanded: false }" class="space-y-0.5">
                                    @foreach ($row['items'] as $index => $item)
                                        <div x-show="expanded || {{ $index }} < 2" @if ($index >= 2) x-cloak @endif>
                                            {{ $item['name'] }} <span class="text-gray-500">×{{ $item['quantity'] }}</span>
                                            <span class="ml-1 inline-flex rounded-md bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                                {{ number_format($item['applied_percentage'], 2) + 0 }}%
                                            </span>
                                        </div>
                                    @endforeach
                                    @if (count($row['items']) > 2)
                                        <button type="button" class="text-[11px] font-medium text-primary-600"
                                            x-on:click="expanded = ! expanded"
                                            x-text="expanded ? 'დაკეცვა ⌃' : '+ {{ count($row['items']) - 2 }} სხვა ⌄'">
                                        </button>
                                    @endif
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-2.5 py-2 text-right">
                                <div>{{ \App\Support\Currency::format($row['total_value'], $row['currency']) }}</div>
                                @if ($row['discount_total'] > 0)
                                    <div class="text-[10px] text-gray-500">
                                        გადასახდელი: {{ \App\Support\Currency::format($row['final_payable'], $row['currency']) }}
                                    </div>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-2.5 py-2 text-right font-medium text-success-600 dark:text-success-400">
                                @if (($row['cumulative_paid_total'] ?? $row['paid_total']) > 0 && $row['outstanding_total'] <= 0)
                                    <span class="block text-[10px]">გადახდილია სრულად</span>
                                @elseif (($row['cumulative_paid_total'] ?? $row['paid_total']) > 0)
                                    <span class="block text-[10px]">გადახდილი</span>
                                @endif
                                {{ \App\Support\Currency::format($row['cumulative_paid_total'] ?? $row['paid_total'], $row['currency']) }}
                            </td>
                            <td @class([
                                'whitespace-nowrap px-2.5 py-2 text-right font-medium',
                                'text-danger-600 dark:text-danger-400' => $row['outstanding_total'] > 0,
                                'text-gray-500' => $row['outstanding_total'] <= 0,
                            ])>
                                @if ($row['outstanding_total'] > 0)
                                    <span class="block text-[10px]">დარჩენილი</span>
                                @endif
                                {{ \App\Support\Currency::format($row['outstanding_total'], $row['currency']) }}
                            </td>
                            <td class="px-2.5 py-2 text-right" wire:key="salary-expenses-{{ $row['source_key'] }}">
                                <div class="min-w-48 space-y-1">
                                    <div class="whitespace-nowrap font-medium">{{ \App\Support\Currency::format($row['expense_total'], $row['currency']) }}</div>
                                    @if(!empty($row['receipt_based']))
                                        <div class="text-xs text-gray-500">{{ __('clinic-compensation.expense_basis') }}: {{ \App\Support\Currency::format($row['cumulative_expense_total'] ?? $row['expense_total'],$row['currency']) }}</div>
                                    @endif
                                    <details class="text-left">
                                        <summary class="cursor-pointer text-[11px] font-medium text-primary-600">ხარჯების რედაქტირება</summary>
                                        <div class="mt-1.5 space-y-2">
                                            @foreach ($row['items'] as $item)
                                                <div class="space-y-1 rounded-md border border-gray-100 p-1.5 dark:border-white/10">
                                                    <div class="truncate text-[10px] text-gray-500" title="{{ $item['name'] }}">{{ $item['name'] }}</div>
                                                    @foreach ($item['expenses'] as $expense)
                                                        <div class="grid grid-cols-[minmax(0,1fr)_6.5rem_1.5rem] gap-1"
                                                            x-data="{
                                                                name: @js($expense['name']),
                                                                amount: @js(number_format($expense['amount'], 2, '.', '')),
                                                                savedName: @js($expense['name']),
                                                                savedAmount: @js(number_format($expense['amount'], 2, '.', '')),
                                                                save() {
                                                                    $wire.saveSalaryExpense({{ $item['id'] }}, {{ $expense['id'] }}, this.name, this.amount)
                                                                        .then((saved) => {
                                                                            if (saved) {
                                                                                this.savedName = this.name
                                                                                this.savedAmount = this.amount
                                                                            } else {
                                                                                this.name = this.savedName
                                                                                this.amount = this.savedAmount
                                                                            }
                                                                        })
                                                                },
                                                            }">
                                                            <input type="text" x-model="name" placeholder="წყარო"
                                                                class="min-w-0 rounded-md border-gray-300 px-1.5 py-1 text-[11px] dark:border-white/10 dark:bg-gray-900"
                                                                x-on:keydown.enter.prevent="save()" x-on:change="save()" />
                                                            <div class="flex min-w-0 items-center overflow-hidden rounded-md border border-gray-300 dark:border-white/10">
                                                                <input type="number" min="0.01" step="0.01" x-model="amount"
                                                                    class="min-w-0 flex-1 border-0 bg-transparent px-1.5 py-1 text-right text-[11px] focus:ring-0"
                                                                    x-on:keydown.enter.prevent="save()" x-on:change="save()" />
                                                                <span class="border-s border-gray-200 px-1 text-[10px] text-gray-500 dark:border-white/10">{{ \App\Support\Currency::symbol($row['currency']) }}</span>
                                                            </div>
                                                            <button type="button" title="წაშლა" class="text-danger-600"
                                                                wire:click="deleteSalaryExpense({{ $item['id'] }}, {{ $expense['id'] }})">×</button>
                                                        </div>
                                                    @endforeach

                                                    <div x-data="{ open: false, name: '', amount: '' }">
                                                        <button x-show="! open" type="button" class="text-[10px] font-medium text-primary-600"
                                                            x-on:click="open = true">+ ხარჯი</button>
                                                        <div x-show="open" x-cloak class="grid grid-cols-[minmax(0,1fr)_6.5rem_3rem] gap-1">
                                                            <input type="text" x-model="name" placeholder="წყარო"
                                                                class="min-w-0 rounded-md border-gray-300 px-1.5 py-1 text-[11px] dark:border-white/10 dark:bg-gray-900" />
                                                            <input type="number" min="0.01" step="0.01" x-model="amount" placeholder="0.00"
                                                                class="min-w-0 rounded-md border-gray-300 px-1.5 py-1 text-right text-[11px] dark:border-white/10 dark:bg-gray-900" />
                                                            <div class="flex">
                                                                <button type="button" title="შენახვა" class="size-6 text-primary-600"
                                                                    x-on:click="$wire.saveSalaryExpense({{ $item['id'] }}, null, name, amount).then((saved) => { if (saved) { open = false; name = ''; amount = '' } })">✓</button>
                                                                <button type="button" title="გაუქმება" class="size-6 text-gray-500" x-on:click="open = false">×</button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </details>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-2.5 py-2 text-right">{{ \App\Support\Currency::format($row['base_total'], $row['currency']) }}</td>
                            <td class="whitespace-nowrap px-2.5 py-2 text-right font-semibold">
                                {{ \App\Support\Currency::format($row['doctor_share'], $row['currency']) }}
                                @if(!empty($row['receipt_based']))
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.allocated') }}: {{ \App\Support\Currency::format(array_sum(array_column($row['items'],'previous_compensation')),$row['currency']) }}</div>
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.cumulative') }}: {{ \App\Support\Currency::format($row['cumulative_paid_total'],$row['currency']) }}</div>
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.carry') }}: {{ \App\Support\Currency::format($row['carry_forward_compensation'],$row['currency']) }}</div>
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.period') }}: {{ \App\Support\Currency::format($row['period_compensation'],$row['currency']) }}</div>
                                    <div class="text-xs text-gray-500">{{ __('clinic-compensation.period_math') }}: {{ \App\Support\Currency::format($row['period_mathematical_doctor_entitlement'] ?? $row['period_compensation'],$row['currency']) }}</div>
                                @endif
                                @foreach ($row['items'] as $item)
                                    @if ($item['requires_salary_approval'] ?? false)
                                        <div class="flex items-center justify-end gap-2 text-[10px] font-normal" wire:key="discount-salary-approval-{{ $item['id'] }}">
                                            <span title="{{ __('discount-salary.potential') }}">{{ \App\Support\Currency::format($item['potential_doctor_share'], $row['currency']) }}</span>
                                            <label class="inline-flex cursor-pointer items-center gap-1 whitespace-nowrap">
                                                {{ __('discount-salary.pay') }}
                                                <x-filament::input.checkbox
                                                    :value="(string) $item['id']"
                                                    :attributes="new \Illuminate\View\ComponentAttributeBag([
                                                        'wire:model.live' => $approvalStatePath,
                                                        'aria-label' => __('discount-salary.pay').' — '.$item['name'],
                                                    ])"
                                                />
                                            </label>
                                        </div>
                                    @endif
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($report['owner_split_income']))
        <div class="rounded-lg border border-gray-200 dark:border-white/10">
            <div class="border-b border-gray-100 px-3 py-2 text-xs font-semibold dark:border-white/10">Owner Split შემოსავალი</div>
            <div class="divide-y divide-gray-100 text-xs dark:divide-white/10">
                @foreach ($report['owner_split_income'] as $share)
                    <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                        <span>{{ $share['visit_date'] }} · Visit #{{ $share['visit_id'] }} · {{ $share['patient'] }} · {{ $share['source_doctor'] }}</span>
                        <strong class="whitespace-nowrap text-success-600">+{{ \App\Support\Currency::format($share['amount'], $share['currency']) }}</strong>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
