<x-filament::section>
        <x-slot name="heading">{{ __('employees.salary.history') }}</x-slot>
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
            <table class="w-full text-xs"><thead class="bg-gray-50 dark:bg-white/5"><tr><th>{{ __('employees.salary.date') }}</th><th>{{ __('employees.salary.period') }}</th><th class="text-right">{{ __('employees.salary.total') }}</th><th>{{ __('employees.salary.work_quantities') }}</th><th>{{ __('employees.salary.status') }}</th><th></th></tr></thead>
                <tbody>@forelse ($record->salarySettlements()->with(['items', 'financeExpense'])->latest('settled_at')->get() as $settlement)
                    <tr>
                        <td>{{ $settlement->settled_at->format('d.m.Y H:i') }}</td>
                        <td>{{ $settlement->salary_month ?? (($settlement->period_from?->format('d.m.Y') ?? '—').' – '.($settlement->period_until?->format('d.m.Y') ?? '—')) }}</td>
                        <td class="text-right font-semibold tabular-nums">{{ number_format($settlement->total_gel, 2) }} ₾
                            @if ((float) $settlement->opening_carry_gel > 0)
                                <div class="text-xs font-normal text-gray-500">{{ __('employees.salary.previous_unpaid') }}: {{ number_format($settlement->opening_carry_gel, 2) }} ₾<br>{{ __('employees.salary.current_salary') }}: {{ number_format($settlement->current_salary_gel, 2) }} ₾</div>
                            @endif
                        </td>
                        <td class="align-top">
                            @php($workQuantities = \App\Support\TechnicianSalaryHistoryQuantities::present($settlement))
                            @if($workQuantities['fixed'])
                                {{ __('employees.salary.fixed_payment_label') }}
                            @elseif(empty($workQuantities['groups']))
                                {{ __('employees.salary.quantities_unavailable') }}
                            @else
                                @foreach($workQuantities['groups'] as $group)
                                    <div>{{ $group['label'] }} — {{ $group['quantity'] === null ? __('employees.salary.quantities_unavailable') : number_format($group['quantity'], 0).' '.__('employees.salary.quantity_unit') }}</div>
                                @endforeach
                                @if($workQuantities['qualified'])<div class="mt-1 text-gray-500" style="max-width:240px">{{ __('employees.salary.included_quantities_note') }}</div>@endif
                            @endif
                        </td>
                        <td>{{ __('employees.salary.'.$settlement->status) }}
                            @if ($settlement->salary_type === 'fixed' && $settlement->status === 'confirmed'
                                && $settlement->created_at !== null
                                && $settlement->created_at->greaterThanOrEqualTo(\Illuminate\Support\Carbon::parse(config('technician_salary.finance_warning_from')))
                                && $settlement->financeExpense === null)
                                <div class="text-xs text-warning-600">{{ __('employees.salary.finance_unlinked_review') }}</div>
                            @endif
                            @if ($settlement->actual_paid_gel !== null)
                                <div class="text-xs text-gray-500">{{ __('employees.salary.actual_paid') }}: {{ number_format($settlement->actual_paid_gel, 2) }} GEL<br>
                                    {{ __('employees.salary.clinic_cash') }}: {{ number_format($settlement->clinic_cash_gel, 2) }} / {{ __('employees.salary.israeli_cash') }}: {{ number_format($settlement->israeli_cash_gel, 2) }}
                                    @if ((float) $settlement->closing_carry_gel > 0)<br><span class="text-danger-600">{{ __('employees.salary.remaining') }}: {{ number_format($settlement->closing_carry_gel, 2) }} GEL</span>@endif
                                </div>
                            @endif
                        </td>
                        <td>@if ($settlement->status === 'confirmed')<x-filament::button size="xs" color="gray" wire:click="mountAction('undoSalary', { settlement: {{ $settlement->id }} })">{{ __('employees.salary.undo') }}</x-filament::button>@endif</td>
                    </tr>
                    @if ($settlement->items->isNotEmpty())
                        <tr><td colspan="6"><details><summary class="cursor-pointer text-gray-500">{{ __('employees.salary.details') }}</summary>
                            @php($materialCredits = collect($settlement->settings_snapshot['modeling_credits'] ?? []))
                            @if(($credited = $materialCredits->sum('material_credit_gel')) > 0)
                                <p class="text-gray-500">{{ __('employees.salary.material_credit') }}: {{ number_format($credited, 2) }} GEL</p>
                            @endif
                            @if(($reducedCarry = array_sum($settlement->settings_snapshot['modeling_carry_reductions'] ?? [])) > 0)
                                <p class="text-gray-500">{{ __('employees.salary.material_carry_reduction', ['amount' => number_format($reducedCarry, 2)]) }}</p>
                            @endif
                            @if(($overpaid = $materialCredits->sum('overpayment_gel')) > 0)
                                <p class="text-danger-600">{{ __('employees.salary.material_overpayment', ['amount' => number_format($overpaid, 2)]) }}</p>
                            @endif
                            @foreach ($settlement->items as $item)
                                <div class="flex justify-between gap-3 py-1"><span>{{ $item->work_date->format('d.m.Y') }} · {{ $item->patient_name }} · {{ \App\Models\EmployeeSalaryRate::workTypes()[$item->work_type] ?? $item->work_type }} × {{ $item->quantity }}</span><span class="whitespace-nowrap tabular-nums">{{ number_format($item->amount_gel, 2) }} ₾</span></div>
                            @endforeach
                        </details></td></tr>
                    @endif
                @empty<tr><td colspan="6" class="text-center text-gray-500">{{ __('employees.salary.no_history') }}</td></tr>@endforelse</tbody>
            </table>
        </div>
    </x-filament::section>
