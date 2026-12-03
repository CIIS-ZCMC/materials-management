<?php

namespace App\Support;

use App\Models\DvDeduction;

/**
 * Step 7.2, PHASE-7-PLAN D8: the money maths of a DV. PROVISIONAL: the rates, the type lists and the retention rules come from
 * config dv.tax (read from the office workbook; Accounting must confirm them, question M7). The system only SUGGESTS the
 * deduction rows; staff accept or change each one. All whole centavos, each row rounded half up, nothing stored but the rows.
 *
 *   VAT-registered   the base is gross / 1.12 (dv.tax.vat_divisor_bp); withholding tax and VAT are taken on that base
 *   Non-VAT          the base is the gross
 *   Tax-exempt       no tax rows
 *   Retention        a percentage of the GROSS (5% equipment types, 1% others), only when the Processor chooses it
 *
 * amount due = gross - sum of the deduction rows (derived each time, never stored).
 */
final class DvAmountRule
{
    /** Order of the rows on the form: retention first, then the taxes. */
    private const SORT = ['retention' => 1, 'withholding_tax' => 2, 'vat' => 3];

    /** @return array<string, string> key => label */
    public static function taxTypes(): array
    {
        return collect((array) config('mms.dv.tax.types', []))->map(fn (array $t) => (string) ($t['label'] ?? ''))->all();
    }

    /** @return array<string, array{label: string, group: string, retention_bp: int, retention_default: bool}> */
    public static function supplyTypes(): array
    {
        return collect((array) config('mms.dv.tax.supply_types', []))->map(fn (array $t) => [
            'label' => (string) ($t['label'] ?? ''),
            'group' => (string) ($t['group'] ?? 'goods'),
            'retention_bp' => (int) ($t['retention_bp'] ?? 0),
            'retention_default' => (bool) ($t['retention_default'] ?? false),
        ])->all();
    }

    public static function retentionDefault(string $supplyType): bool
    {
        return self::supplyTypes()[$supplyType]['retention_default'] ?? false;
    }

    /** Whole centavos of $base x $bp / 10,000, rounded half up (non-negative numbers only). */
    public static function percent(int $base, int $bp): int
    {
        return intdiv($base * $bp * 2 + 10000, 20000);
    }

    /** "1", "5", "10", "2.5": a rate in basis points as printed on the form. */
    public static function rateText(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * The suggested deduction rows for a gross amount.
     *
     * @return list<array{kind: string, label: string, amount_cents: int, rate_bp: int}>
     */
    public static function suggest(int $grossCents, string $taxType, string $supplyType, bool $withRetention): array
    {
        $rows = [];
        $supply = self::supplyTypes()[$supplyType] ?? null;
        $tax = config("mms.dv.tax.types.{$taxType}");

        if ($grossCents <= 0 || $supply === null || ! is_array($tax)) {
            return [];
        }

        if ($withRetention && $supply['retention_bp'] > 0) {
            $rows[] = [
                'kind' => 'retention',
                'label' => 'Retention ('.self::rateText($supply['retention_bp']).'%)',
                'amount_cents' => self::percent($grossCents, $supply['retention_bp']),
                'rate_bp' => $supply['retention_bp'],
            ];
        }

        $base = ($tax['base'] ?? 'gross') === 'net_of_vat'
            ? intdiv($grossCents * 20000 + (int) config('mms.dv.tax.vat_divisor_bp', 11200), 2 * (int) config('mms.dv.tax.vat_divisor_bp', 11200))
            : $grossCents;

        foreach ((array) ($tax['rows'] ?? []) as $row) {
            $rate = $row['rate_bp'] ?? 0;
            $bp = (int) (is_array($rate) ? ($rate[$supply['group']] ?? 0) : $rate);

            if ($bp <= 0) {
                continue;
            }

            $kind = (string) $row['kind'];
            $rows[] = [
                'kind' => $kind,
                'label' => (string) $row['label'].' ('.self::rateText($bp).'%)',
                'amount_cents' => self::percent($base, $bp),
                'rate_bp' => $bp,
            ];
        }

        usort($rows, fn (array $a, array $b) => (self::SORT[$a['kind']] ?? 9) <=> (self::SORT[$b['kind']] ?? 9));

        return $rows;
    }

    /** What is saved on the DV so a later change in config never rewrites it. */
    public static function snapshot(string $taxType, string $supplyType, bool $withRetention): array
    {
        return [
            'tax_type' => $taxType,
            'supply_type' => $supplyType,
            'with_retention' => $withRetention,
            'vat_divisor_bp' => (int) config('mms.dv.tax.vat_divisor_bp', 11200),
            'tax_rows' => config("mms.dv.tax.types.{$taxType}.rows", []),
            'retention_bp' => self::supplyTypes()[$supplyType]['retention_bp'] ?? 0,
        ];
    }

    /** @param  iterable<DvDeduction|array{amount_cents: int}>  $rows */
    public static function deductionsCents(iterable $rows): int
    {
        $total = 0;

        foreach ($rows as $row) {
            $total += (int) (is_array($row) ? $row['amount_cents'] : $row->amount_cents);
        }

        return $total;
    }

    public static function dueCents(int $grossCents, int $deductionsCents): int
    {
        return $grossCents - $deductionsCents;
    }
}
