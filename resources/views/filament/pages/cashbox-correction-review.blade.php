<div class="space-y-2 text-xs">
    <p>{{ __('cashbox.review_help') }}</p>
    @foreach ($manualDays as $manualDay)
        <div class="rounded border border-gray-200 p-2 dark:border-white/10">
            <strong>{{ $manualDay->date->format('d.m.Y') }}</strong>
            @foreach (['GEL' => '', 'USD' => '_usd'] as $currency => $suffix)
                <div>{{ $currency }} · {{ __('cashbox.expected') }}: {{ $manualDay->{'expected_closing_balance'.$suffix} }}
                    · {{ __('cashbox.counted') }}: {{ $manualDay->{'actual_closing_balance'.$suffix} ?? '—' }}
                    · {{ __('cashbox.difference') }}: {{ $manualDay->{'actual_closing_balance'.$suffix} === null ? '—' : number_format((float) $manualDay->{'actual_closing_balance'.$suffix} - (float) $manualDay->{'expected_closing_balance'.$suffix}, 2) }}
                    · {{ __('cashbox.carry') }}: {{ $manualDay->{'carry_forward_balance'.$suffix} }}</div>
            @endforeach
        </div>
    @endforeach
</div>
