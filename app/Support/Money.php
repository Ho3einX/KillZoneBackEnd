<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Integer-only money arithmetic. Amounts are integers in the smallest
 * configured unit (default: Toman). Percentages are basis points (1% = 100 bps).
 * Rounding rule: always floor (round toward zero for non-negative values);
 * remainders are returned explicitly so that nothing is lost or created.
 */
final class Money
{
    public static function bps(int $amount, int $bps): int
    {
        if ($amount < 0 || $bps < 0) {
            throw new \InvalidArgumentException('negative money input');
        }
        return intdiv($amount * $bps, 10000);
    }

    /** Split $amount into $n equal integer parts. @return array{0:int,1:int} [share, remainder] */
    public static function split(int $amount, int $n): array
    {
        if ($n <= 0) {
            return [0, $amount];
        }
        $share = intdiv($amount, $n);
        return [$share, $amount - $share * $n];
    }

    /** Proportional integer scale: floor(value * num / den). */
    public static function scale(int $value, int $num, int $den): int
    {
        if ($den <= 0) {
            return 0;
        }
        return intdiv($value * $num, $den);
    }
}
