<?php

namespace App\Support;

use App\Enums\DvStatus;
use App\Models\DisbursementVoucher;

/**
 * Which DVs may be printed (step 7.2b), in the same style as PropertyPrintRule and PoPrintRule: a plain sentence when blocked, null
 * when allowed. DisbursementVoucherPolicy and DvPrintService both call it.
 *
 *   - A voided DV is never printed.
 *   - While the DV is a DRAFT it must still have a passing readiness result (ready, or ready with a valid override), checked again
 *     at print time with the same PaymentReadinessRule as 7.1 and 7.2 (decision 62).
 *   - A DV that already left draft may be printed again (a copy for the files): its review is frozen and Finance already has it,
 *     so the readiness check is not repeated.
 */
final class DvPrintRule
{
    /** @param  array<string, mixed>|null  $evaluation  from PaymentReadinessRule::evaluate() (worked out here when null and needed) */
    public static function blockReason(DisbursementVoucher $dv, ?array $evaluation = null): ?string
    {
        if ($dv->status === DvStatus::Voided) {
            return 'This DV was voided and can no longer be printed.';
        }

        if ($dv->status === DvStatus::Draft) {
            return self::readinessReason($dv, $evaluation);
        }

        return null;
    }

    /** @param  array<string, mixed>|null  $evaluation */
    public static function readinessReason(DisbursementVoucher $dv, ?array $evaluation = null): ?string
    {
        $dv->loadMissing('paymentReview');
        $evaluation ??= PaymentReadinessRule::evaluate($dv->paymentReview);

        if (in_array($evaluation['state'], ['ready', 'ready_with_override'], true)) {
            return null;
        }

        return 'The payment review of this DV is now "'.PaymentReadinessRule::stateLabel($evaluation['state']).'", so the DV cannot be printed or sent. Open the payment review to see which check fails.';
    }
}
