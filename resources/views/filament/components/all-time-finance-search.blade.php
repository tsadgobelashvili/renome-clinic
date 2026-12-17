@if(trim($term) !== '')
    <div role="status" class="text-xs text-gray-500 dark:text-gray-400">
        <span>{{ __('search.all_dates') }}</span>
        <span> · {{ __('search.period_totals') }}</span>
    </div>
@endif
