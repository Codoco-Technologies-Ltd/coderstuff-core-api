<?php

namespace App\Modules\Core\Billing;

/** Money is whole minor units (cents, poisha) in code and `numeric(12,2)` in the database, never a float. */
final class Money
{
    public static function minor(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-')), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$minor : $minor;
    }

    public static function format(int $minor): string
    {
        return sprintf('%s%d.%02d', $minor < 0 ? '-' : '', intdiv(abs($minor), 100), abs($minor) % 100);
    }

    /** The part of an amount for `$left` of `$total` seconds, to the nearest cent, halves up. Prices stay below 10 million. */
    public static function share(int $minor, int $left, int $total): int
    {
        $left = max(0, min($left, $total));

        return intdiv($minor * $left * 2 + $total, 2 * $total);
    }
}
