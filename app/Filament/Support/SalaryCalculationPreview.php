<?php

namespace App\Filament\Support;

use Closure;

/** Reuse identical UI reads within this request only; payout services always calculate afresh. */
final class SalaryCalculationPreview
{
    public static function remember(string $key, Closure $callback): mixed
    {
        $request = request();
        $values = $request->attributes->get(self::class, []);
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }

        $value = $callback();
        $values = $request->attributes->get(self::class, []);
        $values[$key] = $value;
        $request->attributes->set(self::class, $values);

        return $value;
    }

    public static function clear(): void
    {
        request()->attributes->remove(self::class);
    }
}
