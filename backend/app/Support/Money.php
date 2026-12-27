<?php

namespace App\Support;

/** Money as whole numbers of the smallest coin, so nothing is lost to floating point. */
class Money
{
    /** round(a * b / c), halves upwards, for amounts that are not negative. The till rounds the same way (cart.ts). */
    public static function mulDiv(int|string $a, int|string $b, int|string $c): int
    {
        return (int) bcdiv(bcadd(bcmul(bcmul((string) $a, (string) $b, 12), '2', 12), (string) $c, 12), bcmul('2', (string) $c, 12), 0);
    }

    public static function toMinor(string|int $value, int $places): int
    {
        return self::mulDiv((string) $value, bcpow('10', (string) $places), 1);
    }

    /** Like toMinor, for stored amounts that may be negative. */
    public static function signed(string|int|float|null $value, int $places): int
    {
        return (int) bcmul((string) ($value ?? '0'), bcpow('10', (string) $places), 0);
    }

    public static function fromMinor(int $minor, int $places): string
    {
        return bcdiv((string) $minor, bcpow('10', (string) $places), 3);
    }

    /** The share of $total that belongs to units $from..$to out of $of. The shares of all the parts add up exactly. */
    public static function share(int $total, string|int $from, string|int $to, string|int $of): int
    {
        return self::mulDiv($total, $to, $of) - self::mulDiv($total, $from, $of);
    }

    /** Like share(), when $done of the total is gone already and not only by quantity: the rest is spread over the units that are left. */
    public static function shareOfRest(int $total, int $done, string $from, string $to, string $of): int
    {
        return self::mulDiv($total - $done, bcsub($to, $from, 3), bcsub($of, $from, 3));
    }
}
