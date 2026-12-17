<?php

namespace App\Support;

final class AllTimeSearch
{
    public static function active(mixed $component, array $data = []): bool
    {
        foreach ([$component->tableSearch ?? '', ...array_values($component->tableColumnSearches ?? []), $data['patient'] ?? '', $data['doctor'] ?? ''] as $value) {
            if (is_string($value) && trim($value) !== '') return true;
        }
        return false;
    }

    public static function date(array $data, string $key, mixed $component): mixed
    {
        return self::active($component, $data) ? null : ($data[$key] ?? null);
    }

    public static function indicator(mixed $component): ?string
    {
        $data = $component->tableFilters['review'] ?? [];
        return self::active($component, $data) ? __('search.all_dates') : null;
    }
}
