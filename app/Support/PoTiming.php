<?php

namespace App\Support;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use Illuminate\Support\Carbon;

/**
 * Step 8.3a: the ONE place that says how late a PO is (Flow C indicator). The dashboard (overdue widget, supplier
 * ranking), the PO list badge, the PO page badge and the Delays page all call it, so they can never disagree.
 *
 * DERIVED, never stored (decision 1.4). Pure: no database read here; the caller passes the delivery progress it already has
 * (DeliveryTotals::progressFor() for a whole page at once).
 *
 * PROVISIONAL (PHASE-8-PLAN C4, open question M9):
 *   - only a VERIFIED, OPEN PO can be late (appliesTo());
 *   - "late" counts from the stored due date (approved extensions are already inside it), not the last scheduled date;
 *   - a fully delivered PO is never late;
 *   - days are CALENDAR days in the display timezone (the grace period is in calendar days in the flowchart); this is
 *     separate from mms.delivery.term_counting, which only builds the due date (App\Support\DueDate);
 *   - "past grace" = more days late than mms.delivery.grace_period_days (DeliveryTiming::fromDaysLate()).
 */
final class PoTiming
{
    /** Midnight today in the display timezone (the same "today" the dashboard uses). */
    public static function today(): Carbon
    {
        return Carbon::now((string) config('mms.display_timezone', 'Asia/Manila'))->startOfDay();
    }

    /** The grace value in calendar days, or null when not set (then nothing is ever "past grace"). */
    public static function graceDays(): ?int
    {
        $grace = config('mms.delivery.grace_period_days');

        return $grace === null || $grace === '' ? null : (int) $grace;
    }

    /** Only a verified PO that is not closed can be late. */
    public static function appliesTo(PurchaseOrderStatus $status, bool $closed): bool
    {
        return $status === PurchaseOrderStatus::Verified && ! $closed;
    }

    /**
     * The timing of one PO from plain values.
     *
     * Returns null when there is nothing to show at all: no due date, or the PO is fully delivered. Otherwise:
     *   days_late       days after the due date (0 or less = not late; 0 on the due date itself)
     *   days_until_due  days left until the due date (0 on the due date, negative once late)
     *   timing          OnTime, Overdue or PastGrace
     *
     * @param  string|null  $dueDate  'Y-m-d' (a DATE column)
     * @param  DeliveryProgress|null  $progress  null = not known (treated as not fully delivered)
     * @return array{days_late: int, days_until_due: int, timing: DeliveryTiming}|null
     */
    public static function compute(?string $dueDate, ?DeliveryProgress $progress, Carbon $today, ?int $graceDays): ?array
    {
        if ($dueDate === null || $dueDate === '' || $progress === DeliveryProgress::Full) {
            return null;
        }

        $timezone = $today->getTimezone();
        $due = Carbon::parse(substr($dueDate, 0, 10), $timezone)->startOfDay();
        $start = $today->copy()->setTimezone($timezone)->startOfDay();

        // Whole days: both dates are midnight in the same timezone. Rounded so a daylight-saving hour can never shift a day.
        $daysLate = (int) round(($start->getTimestamp() - $due->getTimestamp()) / 86400);

        return [
            'days_late' => $daysLate,
            'days_until_due' => -$daysLate,
            'timing' => DeliveryTiming::fromDaysLate($daysLate, $graceDays),
        ];
    }

    /**
     * The timing of one PO model (grace value from config), or null when it cannot be late (not verified, closed, no due date, fully delivered).
     *
     * @return array{days_late: int, days_until_due: int, timing: DeliveryTiming}|null
     */
    public static function forPurchaseOrder(PurchaseOrder $po, ?DeliveryProgress $progress, ?Carbon $today = null): ?array
    {
        if (! self::appliesTo($po->status, $po->closed_at !== null)) {
            return null;
        }

        return self::compute(
            $po->due_date?->toDateString(),
            $progress,
            $today ?? self::today(),
            self::graceDays(),
        );
    }

    /**
     * What a page needs for the badge: null while on time (no badge), otherwise the case, its label and the days late.
     *
     * @param  array{days_late: int, days_until_due: int, timing: DeliveryTiming}|null  $result
     * @return array{value: string, label: string, days_late: int}|null
     */
    public static function badge(?array $result): ?array
    {
        if ($result === null || $result['timing'] === DeliveryTiming::OnTime) {
            return null;
        }

        return [
            'value' => $result['timing']->value,
            'label' => $result['timing']->label(),
            'days_late' => $result['days_late'],
        ];
    }
}
