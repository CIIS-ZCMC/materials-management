<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Step 4.8d: page ranges typed by a person ("4-6", "2, 9-10"). Pure functions, no database.
 * A range is a pair [from, to] (both included). The browser has a small copy of parse() for the live
 * "pages not marked yet" line (resources/js/components/purchase-orders/po-page-ranges.ts); this class is the authority.
 */
final class PageRanges
{
    /**
     * "4-6", "2, 9-10", "4 - 6", "4–6" (en dash), "4 to 6", "p. 3", "pages 1-2; 8" -> sorted, merged ranges.
     * An empty text gives no ranges.
     *
     * @return list<array{0: int, 1: int}>
     *
     * @throws InvalidArgumentException with a plain message
     */
    public static function parse(string $text): array
    {
        $clean = mb_strtolower(trim($text));
        $clean = str_replace(['–', '—', '‑', '−'], '-', $clean);
        $clean = (string) preg_replace('/\bpages?\b|\bpp?\.?(?=\s*\d)/u', ' ', $clean);
        $clean = (string) preg_replace('/\s+to\s+/u', '-', $clean);
        $clean = (string) preg_replace('/\s*-\s*/u', '-', $clean);

        if (trim($clean) === '') {
            return [];
        }

        $ranges = [];

        foreach (preg_split('/[\s,;]+/u', trim($clean)) ?: [] as $token) {
            if ($token === '') {
                continue;
            }

            if (! preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $token, $m)) {
                throw new InvalidArgumentException("\"{$token}\" is not a page or a range like 4-6.");
            }

            $from = (int) $m[1];
            $to = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : $from;

            if ($from < 1 || $to < 1) {
                throw new InvalidArgumentException('Page numbers start at 1.');
            }

            if ($to < $from) {
                throw new InvalidArgumentException("{$from}-{$to} goes backwards. Write it as {$to}-{$from}.");
            }

            $ranges[] = [$from, $to];
        }

        return self::normalize($ranges);
    }

    /**
     * Sorts the ranges and merges the ones that overlap or touch ("1-3, 4" becomes "1-4").
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    public static function normalize(array $ranges): array
    {
        usort($ranges, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $merged = [];

        foreach ($ranges as [$from, $to]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $from <= $merged[$last][1] + 1) {
                $merged[$last][1] = max($merged[$last][1], $to);

                continue;
            }

            $merged[] = [$from, $to];
        }

        return $merged;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    public static function format(array $ranges): string
    {
        return implode(', ', array_map(fn (array $r) => $r[0] === $r[1] ? (string) $r[0] : "{$r[0]}-{$r[1]}", $ranges));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<int>
     */
    public static function pages(array $ranges): array
    {
        $pages = [];

        foreach ($ranges as [$from, $to]) {
            for ($page = $from; $page <= $to; $page++) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /**
     * The pages from 1 to $total that are not in $covered, as ranges.
     *
     * @param  list<int>  $covered
     * @return list<array{0: int, 1: int}>
     */
    public static function gaps(array $covered, int $total): array
    {
        $taken = array_flip($covered);
        $missing = [];

        for ($page = 1; $page <= $total; $page++) {
            if (! isset($taken[$page])) {
                $missing[] = [$page, $page];
            }
        }

        return self::normalize($missing);
    }
}
