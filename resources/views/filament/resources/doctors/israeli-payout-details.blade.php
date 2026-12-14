<div class="space-y-4 text-sm" data-israeli-payout-detail="{{ $entry['key'] }}">
    <div class="grid gap-3 rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5 sm:grid-cols-3">
        <div>{{ __('israeli-payout-history.date') }}<strong class="block">{{ $entry['date']->format('d.m.Y H:i') }}</strong></div>
        <div>{{ __('israeli-payout-history.source') }}<strong class="block">Israeli</strong></div>
        <div>{{ __('israeli-payout-history.status') }}<strong class="block">{{ !empty($entry['fully_closed']) ? 'სრულად დახურული' : __('israeli-payout-history.'.($entry['status'] === 'paid' ? 'complete' : $entry['status'])) }}</strong></div>
        @if(!empty($entry['settlement_rounding_adjustment_gel']))<div>არაფულადი დამრგვალების კორექტირება: {{ \App\Support\Currency::format($entry['settlement_rounding_adjustment_gel'],'GEL') }}</div>@endif
        @if(!empty($entry['fully_closed']))<p class="text-xs">სტრიქონებში შენარჩუნებულია რეალური გაცემის snapshot. ნაშთი დაიხურა ცალკე არაფულადი კორექტირებით.</p>@endif
        @foreach(['accrued', 'covered', 'remaining'] as $field)
            @if($entry[$field] !== null)<div>{{ __('israeli-payout-history.'.$field) }}<strong class="block tabular-nums">{{ \App\Support\Currency::format($entry[$field], $entry['basis_currency']) }}</strong></div>@endif
        @endforeach
    </div>
    <div class="space-y-2 rounded-lg border border-gray-200 p-3 text-xs dark:border-white/10">
        <h4 class="font-semibold">{{ __('israeli-payout-history.total_paid') }}:
            @foreach(collect($entry['payments'])->groupBy('currency') as $currency => $payments)<span class="tabular-nums">{{ \App\Support\Currency::format($payments->sum('amount'), $currency) }}</span>@endforeach
            @if($entry['payments'] === [])0.00 ₾@endif
        </h4>
        @foreach($entry['payments'] as $payment)
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                <span>{{ __('israeli-payout-history.currency') }}: {{ $payment['currency'] }}</span>
                <span>{{ __('israeli-payout-history.method') }}: {{ $payment['method'] ? __('israeli-payout-history.'.($payment['method'] === 'bank_transfer' ? 'bank' : $payment['method'])) : __('israeli-payout-history.unknown') }}</span>
                <strong class="tabular-nums">{{ \App\Support\Currency::format($payment['amount'], $payment['currency']) }}</strong>
                @if($payment['funding'])<span>{{ __('israeli-payout-history.funding') }}: {{ $payment['funding'] === 'withdrawn_cash' ? \App\Models\FinanceTransaction::CASH_SOURCES['withdrawn_cash'] : __('israeli-payout-history.'.$payment['funding']) }}</span>@endif
                @if($payment['rate'] !== null)<span>{{ __('israeli-payout-history.rate') }}: {{ rtrim(rtrim((string) $payment['rate'], '0'), '.') }}</span>@endif
                @if(isset($payment['equivalent']))<span>{{ __('israeli-payout-history.equivalent') }}: {{ \App\Support\Currency::format($payment['equivalent'], 'GEL') }}</span>@endif
            </div>
        @endforeach
        @if($entry['deducted'] > 0)<div>{{ __('israeli-payout-history.deducted') }}: {{ \App\Support\Currency::format($entry['deducted'], 'GEL') }}</div>@endif
        @if(!empty($entry['rounding']))
            @if($entry['rounding']['advance_applied_gel'] > 0)<div>{{ __('salary-payout.advance_applied') }}: {{ \App\Support\Currency::format($entry['rounding']['advance_applied_gel'], 'GEL') }}</div>@endif
            @foreach($entry['rounding']['credits'] as $currency => $amount)
                @if($amount > 0)<div>{{ __('salary-payout.new_advance') }}: {{ \App\Support\Currency::format($amount, $currency) }}</div>@endif
            @endforeach
        @endif
        @foreach($entry['carry'] as $field => $amount)<div>{{ __('israeli-payout-history.'.$field) }}: {{ number_format($amount, 2) }} USD</div>@endforeach
    </div>
    @if($entry['composition'] === 'unavailable')
        <p class="rounded-lg bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">{{ __('israeli-payout-history.unavailable') }}</p>
    @else
        @php($settlementOnly = $entry['composition'] === 'settlement')
        @if($settlementOnly)
            <h4 class="font-semibold">{{ __('israeli-payout-history.settlement_work') }}</h4>
            <p class="text-xs text-gray-500">{{ __('israeli-payout-history.settlement_allocation_note') }}</p>
        @endif
        @if(in_array($entry['composition'], ['settlement', 'linked'], true))<p class="text-xs text-gray-500">{{ __('israeli-payout-history.related_metadata_note') }}</p>@endif
        @if($entry['composition'] === 'linked')<p class="text-xs text-gray-500">{{ __('israeli-payout-history.linked') }}</p>@endif
        <p class="text-xs text-gray-500">{{ __('israeli-payout-history.basis_note') }} ({{ $entry['basis_currency'] }})</p>
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
            <table class="w-full min-w-[1050px] text-left text-xs">
                <thead class="bg-gray-50 text-gray-500 dark:bg-white/5"><tr>
                    @foreach(array_merge(['patient', 'work_date', 'service', 'quantity', 'base', 'percentage', 'salary'], $settlementOnly ? [] : ['paid', 'deducted', 'row_remaining']) as $field)<th class="px-2 py-2">{{ __('israeli-payout-history.'.$field) }}</th>@endforeach
                </tr></thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach($entry['items'] as $item)
                        <tr class="align-top even:bg-gray-50 dark:even:bg-white/5">
                            <td class="px-2 py-2">{{ $item['patient'] }}</td>
                            <td class="whitespace-nowrap px-2 py-2">{{ $item['work_date'] ? \Carbon\Carbon::parse($item['work_date'])->format('d.m.Y') : '—' }}</td>
                            <td class="px-2 py-2">{{ $item['service'] }}@if($item['unit_rate'] !== null)<div class="text-gray-500">{{ __('israeli-payout-history.unit_rate') }}: {{ \App\Support\Currency::format($item['unit_rate'], $entry['basis_currency']) }}</div>@endif
                                @if(($item['advance_applied'] ?? 0) > 0)<div>ხელფასის ავანსი: {{ \App\Support\Currency::format($item['advance_applied'], 'GEL') }}</div>@endif
                                @if(($item['rounding_advance_applied'] ?? 0) > 0)<div>{{ __('salary-payout.advance_applied') }}: {{ \App\Support\Currency::format($item['rounding_advance_applied'], 'GEL') }}</div>@endif
                                @if(isset($item['works']))
                                    <ul class="mt-1 text-xs text-gray-500">
                                        @foreach($item['works'] as $work)
                                            <li>Lab #{{ $work['lab_case_id'] }} · {{ strtoupper($work['material']) }} ×{{ $work['quantity'] }} · {{ $work['work_date'] }} @if($work['shade']) · {{ $work['shade'] }} @endif</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                            <td class="px-2 py-2 tabular-nums">{{ $item['quantity'] ?? '—' }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $item['base'] !== null ? \App\Support\Currency::format($item['base'], $entry['basis_currency']) : '—' }}</td>
                            <td class="px-2 py-2 tabular-nums">{{ $item['percentage'] !== null ? number_format($item['percentage'], 2).'%' : '—' }}</td>
                            @foreach($settlementOnly ? ['accrued'] : ['accrued', 'paid', 'deducted', 'remaining'] as $field)<td class="whitespace-nowrap px-2 py-2 tabular-nums">{{ \App\Support\Currency::format($item[$field], $entry['basis_currency']) }}</td>@endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if($settlementOnly)
                    <tfoot class="bg-gray-50 font-semibold dark:bg-white/5"><tr><td colspan="6" class="px-2 py-2">{{ __('israeli-payout-history.saved_item_total') }}</td><td class="px-2 py-2 tabular-nums">{{ \App\Support\Currency::format(collect($entry['items'])->sum('accrued'), $entry['basis_currency']) }}</td></tr></tfoot>
                @else
                <tfoot class="bg-gray-50 font-semibold dark:bg-white/5"><tr><td colspan="7" class="px-2 py-2">{{ __('israeli-payout-history.total_paid') }}</td><td class="px-2 py-2 tabular-nums">{{ \App\Support\Currency::format(collect($entry['items'])->sum('paid'), $entry['basis_currency']) }}</td><td class="px-2 py-2 tabular-nums">{{ \App\Support\Currency::format(collect($entry['items'])->sum('deducted'), $entry['basis_currency']) }}</td><td></td></tr></tfoot>
                @endif
            </table>
        </div>
    @endif
</div>
