<?php

namespace App\Support;

/**
 * Step 7.2, PHASE-7-PLAN D8 / question M8. PROVISIONAL: who signs "C. Certified" (the Head of the Accounting Unit) depends on
 * the amount (the workbook: above 500,000 one accountant, otherwise another) and "D. Approved for Payment" is the Medical
 * Center Chief (the newest entry of print.signatories). Config dv.accountant_rules; the amount counted is the AMOUNT DUE
 * (basis "amount_due", as the workbook does) or the gross (basis "gross"). The result is saved on the DV as a snapshot.
 */
final class DvSignatoryRule
{
    /** @return array{name: string|null, position: string|null} */
    public static function accountant(int $grossCents, int $dueCents): array
    {
        $rules = (array) config('mms.dv.accountant_rules', []);
        $amount = ($rules['basis'] ?? 'amount_due') === 'gross' ? $grossCents : $dueCents;
        $line = (int) ($rules['line_cents'] ?? 50000000);
        $pick = $amount > $line ? ($rules['above'] ?? []) : ($rules['at_or_below'] ?? []);

        return ['name' => $pick['name'] ?? null, 'position' => $pick['position'] ?? null];
    }

    /** @return array{name: string|null, position: string|null} */
    public static function approver(): array
    {
        $list = (array) config('mms.print.signatories', []);
        $last = $list === [] ? [] : (array) end($list);

        return ['name' => $last['name'] ?? null, 'position' => $last['title'] ?? null];
    }
}
