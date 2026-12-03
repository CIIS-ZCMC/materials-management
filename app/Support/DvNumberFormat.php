<?php

namespace App\Support;

/** Step 7.2: how a DV number is written. Config dv.numbering (prefix, year digits, padding). Default V-26-0001. */
final class DvNumberFormat
{
    public static function prefix(): string
    {
        return (string) config('mms.dv.numbering.prefix', 'V-');
    }

    public static function yearDigits(): int
    {
        return in_array((int) config('mms.dv.numbering.year_digits', 2), [2, 4], true) ? (int) config('mms.dv.numbering.year_digits', 2) : 2;
    }

    public static function padding(): int
    {
        return max(1, min(6, (int) config('mms.dv.numbering.padding', 4)));
    }

    public static function format(int $year, int $sequence): string
    {
        $y = self::yearDigits() === 4 ? (string) $year : sprintf('%02d', $year % 100);

        return self::prefix().$y.'-'.str_pad((string) $sequence, self::padding(), '0', STR_PAD_LEFT);
    }

    /** The sequence of a well-formed number of that year in its one canonical spelling, or null. */
    public static function parse(int $year, string $number): ?int
    {
        $pattern = '/^'.preg_quote(self::prefix(), '/').'(\d{'.self::yearDigits().'})-(\d{'.self::padding().',6})$/';

        if (! preg_match($pattern, $number, $m)) {
            return null;
        }

        $expectedYear = self::yearDigits() === 4 ? $year : $year % 100;
        $sequence = (int) $m[2];

        if ((int) $m[1] !== $expectedYear || $sequence < 1 || self::format($year, $sequence) !== $number) {
            return null;
        }

        return $sequence;
    }
}
