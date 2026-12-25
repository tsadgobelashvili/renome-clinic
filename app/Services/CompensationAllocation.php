<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use LogicException;

/** Exact fractional tetri; only the aggregate is rounded, never each service's salary. */
final class CompensationAllocation
{
    public static function minor(mixed $amount): int
    {
        return BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    /** Immutable owner keys, independent of the performing owner or database IDs: levan, then nodar. */
    public static function ownerTarget(int $base, string $ownerKey): int
    {
        return intdiv($base, 2) + ($ownerKey === 'levan' ? $base % 2 : 0);
    }

    public static function scaled(int $total, int $numerator, int $denominator): int
    {
        return $denominator > 0 ? BigRational::of($total)->multipliedBy($numerator)->dividedBy($denominator)
            ->toScale(0,RoundingMode::HalfUp)->toInt() : 0;
    }

    /** API/presentation boundary only; arithmetic above it uses integer minor units. */
    public static function add(mixed ...$amounts): float
    {
        return array_sum(array_map(fn ($amount)=>self::minor($amount),$amounts))/100.0;
    }

    /** Exact distribution of an already authoritative minor-unit total. */
    public static function proportional(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $exact = [];
        foreach ($weights as $id=>$weight) $exact[$id] = $sum > 0
            ? BigRational::of($total)->multipliedBy($weight)->dividedBy($sum)
            : BigRational::of(0);
        return self::allocate($exact,$sum > 0 ? $total : 0);
    }

    /**
     * Largest fractional remainder first; equal remainders use ascending service-item ID.
     *
     * @param  array<int, BigRational>  $exact  Fractional compensation in minor units.
     * @return array<int, int>
     */
    public static function allocate(array $exact, ?int $target = null): array
    {
        $total = BigRational::of(0);
        $result = $remainders = [];
        foreach ($exact as $id => $amount) {
            $total = $total->plus($amount);
            $result[$id] = $amount->toScale(0, RoundingMode::Floor)->toInt();
            $remainders[$id] = $amount->minus($result[$id]);
        }
        $target ??= $total->toScale(0, RoundingMode::HalfUp)->toInt();
        $left = $target - array_sum($result);
        if ($left < 0 || $left > count($result)) {
            throw new LogicException('Compensation target is outside its exact remainder allocation.');
        }
        $ids = array_keys($result);
        usort($ids, fn ($a, $b) => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);
        foreach (array_slice($ids, 0, $left) as $id) {
            $result[$id]++;
        }

        return $result;
    }
}
