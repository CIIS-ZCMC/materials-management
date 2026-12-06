<?php

namespace App\Support;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryProgress;
use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

/**
 * "Is this PO closed?" (decision 20, PHASE-7-PLAN D13) and the ONLY writer of purchase_orders.closed_at.
 *
 * A PO is closed when BOTH hold:
 *   1. it is fully delivered (DeliveryTotals), or its status is Cancelled or Terminated, and
 *   2. every delivery that is not voided and has delivered quantity is on a DV that is not voided and is in payment_disbursed.
 * A Cancelled or Terminated PO with nothing delivered therefore closes at once.
 *
 * Callers run it INSIDE the transaction that changes the answer, with the PO already locked: a DV disbursed, returned or voided,
 * a delivery voided or reopened (and, in step 8.1, a PO cancelled or terminated). closed_at is set and also CLEARED here when the
 * rule stops holding. PROVISIONAL: M1 of PHASE-7-PLAN (one DV per delivery set is how payment is tracked).
 */
final class PoClosingRule
{
    /** The answer, without writing anything. */
    public static function shouldBeClosed(int $poId): bool
    {
        $status = DB::table('purchase_orders')->where('id', $poId)->value('status');

        $endedEarly = in_array($status, [PurchaseOrderStatus::Cancelled->value, PurchaseOrderStatus::Terminated->value], true);

        if (! $endedEarly && DeliveryTotals::progress($poId) !== DeliveryProgress::Full) {
            return false;
        }

        // Deliveries with delivered quantity that are not paid yet.
        $unpaid = DB::table('deliveries')
            ->where('deliveries.purchase_order_id', $poId)
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('delivery_items')
                ->whereColumn('delivery_items.delivery_id', 'deliveries.id')
                ->where('delivery_items.status', DeliveryItemStatus::Active->value)
                ->where('delivery_items.quantity', '>', 0))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('dv_deliveries')
                ->join('disbursement_vouchers', 'disbursement_vouchers.id', '=', 'dv_deliveries.disbursement_voucher_id')
                ->whereColumn('dv_deliveries.delivery_id', 'deliveries.id')
                ->where('disbursement_vouchers.status', DvStatus::PaymentDisbursed->value))
            ->exists();

        return ! $unpaid;
    }

    /** Sets or clears closed_at so it matches the rule. Returns true when the PO is closed afterwards. */
    public static function sync(PurchaseOrder $po): bool
    {
        $row = PurchaseOrder::query()->whereKey($po->getKey())->lockForUpdate()->firstOrFail();
        $closed = self::shouldBeClosed($row->id);

        if ($closed && $row->closed_at === null) {
            $row->forceFill(['closed_at' => now()])->save();
            Audit::log('po_closed', $row, "PO {$row->auditLabel()} closed: fully delivered and fully paid (or ended with nothing left to pay)", log: 'po');
        } elseif (! $closed && $row->closed_at !== null) {
            $row->forceFill(['closed_at' => null])->save();
            Audit::log('po_reopened', $row, "PO {$row->auditLabel()} is open again: the closing rule no longer holds", log: 'po');
        }

        $po->setRawAttributes($row->getAttributes(), true);

        return $closed;
    }
}
