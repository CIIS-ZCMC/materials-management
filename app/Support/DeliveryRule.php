<?php

namespace App\Support;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTiming;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\PoAccessReopen;
use App\Models\PurchaseOrder;

/**
 * The one place the delivery rules live (step 5.2), like PoEditRule and PoDocumentRule.
 * Each method returns null when the action is allowed, or a plain sentence saying why not.
 * DeliveryPolicy and DeliveryService (again, under the row locks) both use it.
 *
 *   add   a PO accepts a new delivery only while its status is in PO_STATUSES and it is not closed.
 *         Step 6.1e: and, only when config mms.delivery.allow_after_full is false, only while the PO is not
 *         fully delivered (DeliveryProgress::Full, derived by DeliveryTotals, never stored). Default true = nothing blocked.
 *   edit  a delivery is edited only while For uploading, and only while its PO still accepts deliveries
 *   void  a delivery is voided unless it is already voided or its PO is closed
 *
 * Step 8.3b (Flow C): add, edit and the delivered-quantity rule (DeliveryItemRule) also refuse while the PO is "locked after the
 * grace period" (graceLockReason). Documents, void, property papers, DV and payment are never looked at by that lock.
 */
final class DeliveryRule
{
    /**
     * PO statuses that accept a delivery (open question Q2, default: verified only).
     * To allow another status later, add it here; nothing else needs to change.
     *
     * @var list<PurchaseOrderStatus>
     */
    public const PO_STATUSES = [PurchaseOrderStatus::Verified];

    /**
     * Edit is allowed only in these delivery statuses.
     *
     * @var list<DeliveryStatus>
     */
    public const EDIT_STATUSES = [DeliveryStatus::ForUploading];

    /** Step 6.1e: the sentence when the switch is off and the PO is already fully delivered. */
    public const AFTER_FULL_BLOCKED = 'This PO is already fully delivered, so no new delivery can be recorded.';

    /**
     * Step 6.1e: may a delivery still be recorded after the PO is fully delivered? Config mms.delivery.allow_after_full
     * (env MMS_DELIVERY_AFTER_FULL), default true. A missing key counts as true.
     */
    public static function allowAfterFull(): bool
    {
        return (bool) config('mms.delivery.allow_after_full', true);
    }

    /**
     * Only the ADD rule looks at "fully delivered": edit and void of an existing delivery, and item entry, are never
     * affected. With the switch on (default) the totals are not even read, so this costs no query.
     */
    public static function addBlockReason(PurchaseOrder $po): ?string
    {
        $reason = self::poBlockReason($po);

        if ($reason !== null) {
            return $reason;
        }

        if (! self::allowAfterFull() && DeliveryTotals::progress($po->id) === DeliveryProgress::Full) {
            return self::AFTER_FULL_BLOCKED;
        }

        return null;
    }

    public static function editBlockReason(Delivery $delivery): ?string
    {
        if ($delivery->status === DeliveryStatus::Voided) {
            return 'This delivery was voided and can no longer be changed.';
        }

        if (! in_array($delivery->status, self::EDIT_STATUSES, true)) {
            return 'Only a delivery that is still "For uploading" can be edited.';
        }

        return self::poBlockReason($delivery->purchaseOrder);
    }

    public static function voidBlockReason(Delivery $delivery): ?string
    {
        if ($delivery->status === DeliveryStatus::Voided) {
            return 'This delivery is already voided.';
        }

        if ($delivery->purchaseOrder->isClosed()) {
            return 'This PO is closed, so its deliveries can no longer be voided.';
        }

        // Step 7.2: a delivery on an active DV stays as it is; void the DV first.
        if ($number = DvRule::activeNumberForDelivery($delivery->id)) {
            return "This delivery is on DV {$number}. Void that DV first.";
        }

        return null;
    }

    /** Step 8.3b: the sentence when the PO is locked after the grace period. */
    public const GRACE_LOCKED = 'This PO is past its grace period and not fully delivered, so no new delivery or delivered quantity can be recorded. Ask the Head of MMS to reopen it.';

    /** Step 8.3b: the sentence when someone tries to reopen a PO that is not locked. */
    public const NOT_LOCKED = 'This PO is not locked, so there is nothing to reopen.';

    /** Step 8.3b: config mms.delivery.lock_after_grace (default true). false = nothing is ever locked. */
    public static function lockAfterGrace(): bool
    {
        return (bool) config('mms.delivery.lock_after_grace', true);
    }

    /**
     * Step 8.3b: THE ONE lock rule, from plain facts. Locked = the switch is on AND the PO is past grace (and so not fully delivered,
     * PoTiming already says so) AND no reopen still counts. The Delays page and the dashboard call this with the facts they already
     * have, so they cannot disagree with graceLockReason().
     */
    public static function isLocked(bool $pastGrace, bool $hasActiveReopen): bool
    {
        return self::lockAfterGrace() && $pastGrace && ! $hasActiveReopen;
    }

    /**
     * Step 8.3b: null when the PO may take deliveries and delivered quantities as far as the grace lock is concerned, or the sentence
     * GRACE_LOCKED. Derived, never stored. Only a verified, open PO with a due date past the grace period and not fully delivered
     * can be locked. Cheap path: with the switch off, or a PO not yet past grace, nothing but PoTiming runs (no query).
     */
    public static function graceLockReason(PurchaseOrder $po): ?string
    {
        if (! self::lockAfterGrace()) {
            return null;
        }

        // null progress = "not known": PoTiming then treats the PO as not fully delivered, so the totals are read only when it is past grace.
        $timing = PoTiming::forPurchaseOrder($po, null);

        if ($timing === null || $timing['timing'] !== DeliveryTiming::PastGrace) {
            return null;
        }

        if (DeliveryTotals::progress($po->id) === DeliveryProgress::Full) {
            return null;
        }

        return self::isLocked(true, PoAccessReopen::activeFor($po->id) !== null) ? self::GRACE_LOCKED : null;
    }

    /** Step 8.3b: may the Head of MMS reopen this PO now? null = yes. Only a locked PO can be reopened. */
    public static function reopenBlockReason(PurchaseOrder $po): ?string
    {
        // A PO that already has a reopen counting is not locked (graceLockReason returns null), so it cannot be reopened twice at once.
        return self::graceLockReason($po) === null ? self::NOT_LOCKED : null;
    }

    private static function poBlockReason(PurchaseOrder $po): ?string
    {
        if ($po->isClosed()) {
            return 'This PO is closed, so no delivery can be recorded or changed.';
        }

        if (! in_array($po->status, self::PO_STATUSES, true)) {
            return 'Deliveries can be recorded only for a verified PO. This PO is "'.$po->status->label().'".';
        }

        return self::graceLockReason($po);
    }
}