<?php

namespace App\Support;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Enums\PoDocumentStatus;
use App\Enums\PoDocumentType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\TerminationStage;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;

/**
 * Flow A (step 8.1a): the ONE place that decides who may do what to a termination request, and at which stage.
 * Used by TerminationRequestPolicy (buttons and 403) and by TerminationRequestService (again, under the PO row lock).
 *
 * PROVISIONAL (PHASE-8-PLAN T1 to T5, config mms.termination.provisional):
 *   raise / verify / send for approval / withdraw  cancel.initiate
 *   record the approving authority's decision       cancel.finalize (canDecide(): the ONE place to change if the
 *                                                   approving authority ever logs in with its own permission, M2)
 *   order: received -> verified -> for approval -> approved | disapproved; withdraw any time before the decision.
 *   Only a VERIFIED, open PO can get a request, and only one open request per PO.
 *
 * Step 8.1b (PROVISIONAL, T2, T5, T7):
 *   send to Legal       cancel.initiate, stage Approved, PO For termination (event NoticeToTerminateRequested, no email)
 *   upload files        cancel.initiate or cancel.finalize, while the request is open (received .. with Legal);
 *                       the Notice of Termination only once Legal was asked (stage With Legal)
 *   void a file         cancel.initiate or cancel.finalize, while the request is open; finalized files are locked
 *   view a file         cancel.initiate, cancel.finalize or documents.view-originals
 *   finalize            cancel.finalize, stage With Legal, PO For termination, an ACTIVE Notice of Termination on the
 *                       request (config mms.termination.require_notice); outcome Cancelled or Terminated with a reason
 */
final class TerminationRule
{
    public static function canInitiate(?User $user): bool
    {
        return (bool) $user?->can('cancel.initiate');
    }

    public static function canDecide(?User $user): bool
    {
        return (bool) $user?->can('cancel.finalize');
    }

    /** Step 8.1b: may handle the request's files (upload, void): either cancel.* permission. */
    public static function canHandleFiles(?User $user): bool
    {
        return self::canInitiate($user) || self::canDecide($user);
    }

    /** Step 8.1b: may open one original file of a termination request. */
    public static function canViewFiles(?User $user): bool
    {
        return self::canHandleFiles($user) || (bool) $user?->can('documents.view-originals');
    }

    public static function stage(TerminationRequest $r): TerminationStage
    {
        return match (true) {
            $r->finalized_at !== null => TerminationStage::Finalized,
            $r->withdrawn_at !== null => TerminationStage::Withdrawn,
            $r->decision === 'disapproved' => TerminationStage::Disapproved,
            $r->decision === 'approved' && $r->legal_requested_at !== null => TerminationStage::WithLegal,
            $r->decision === 'approved' => TerminationStage::Approved,
            $r->sent_for_approval_at !== null => TerminationStage::ForApproval,
            $r->verified_at !== null => TerminationStage::Verified,
            default => TerminationStage::Received,
        };
    }

    /** @return string|null why no request can be raised on this PO, or null when one can */
    public static function raiseBlockReason(PurchaseOrder $po, ?TerminationRequest $open): ?string
    {
        if ($po->isClosed()) {
            return 'This PO is closed, so it cannot be recommended for termination.';
        }

        if ($open !== null) {
            return 'This PO already has an open termination request. Finish or withdraw it first.';
        }

        if ($po->status !== PurchaseOrderStatus::Verified) {
            return "Only a verified PO can be recommended for termination. This PO is {$po->status->label()}.";
        }

        return null;
    }

    /** Step 8.3c (Flow C): the normal raise rules, plus the PO must be late (past grace unless the switch is off). */
    public static function delayBlockReason(PurchaseOrder $po, ?TerminationRequest $open): ?string
    {
        if ($reason = self::raiseBlockReason($po, $open)) {
            return $reason;
        }

        $progress = DeliveryTotals::progressFor([(int) $po->id])[(int) $po->id] ?? DeliveryProgress::NotDelivered;
        $badge = PoTiming::badge(PoTiming::compute($po->due_date?->toDateString(), $progress, PoTiming::today(), PoTiming::graceDays()));

        if ($badge === null) {
            return 'This PO is not overdue.';
        }

        if (config('mms.termination.request_after_grace', true) && $badge['value'] !== DeliveryTiming::PastGrace->value) {
            return 'The grace period of this PO has not ended yet.';
        }

        return null;
    }

    /** Step 8.3c: a request from a delay skips the approval when the config switch says so. */
    public static function skipsApproval(TerminationRequest $r): bool
    {
        return $r->origin === 'delay' && ! config('mms.termination.delay_needs_approval', true);
    }

    public static function verifyBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        return self::common($r, $po, [TerminationStage::Received], PurchaseOrderStatus::Verified, 'verified');
    }

    public static function sendBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        return self::common($r, $po, [TerminationStage::Verified], PurchaseOrderStatus::Verified, 'sent for approval');
    }

    public static function decideBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        return self::common($r, $po, [TerminationStage::ForApproval], PurchaseOrderStatus::ForTerminationApproval, 'decided');
    }

    public static function withdrawBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        $stage = self::stage($r);
        $expected = $stage === TerminationStage::ForApproval ? PurchaseOrderStatus::ForTerminationApproval : PurchaseOrderStatus::Verified;

        return self::common($r, $po, [TerminationStage::Received, TerminationStage::Verified, TerminationStage::ForApproval], $expected, 'withdrawn');
    }

    // ---- step 8.1b ----------------------------------------------------------------------------------

    public static function sendToLegalBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        return self::common($r, $po, [TerminationStage::Approved], PurchaseOrderStatus::ForTermination, 'sent to Legal');
    }

    /**
     * Adding files to a request: while it is open. The Notice of Termination only after "Send to Legal" (T7).
     *
     * @param  list<string>  $typeKeys  the types of the files being added
     */
    public static function uploadBlockReason(TerminationRequest $r, PurchaseOrder $po, array $typeKeys = []): ?string
    {
        if ($reason = self::openForFiles($r, $po)) {
            return $reason;
        }

        if (in_array(PoDocumentType::NoticeOfTermination->value, $typeKeys, true) && self::stage($r) !== TerminationStage::WithLegal) {
            return 'The Notice of Termination can be uploaded only after the request was sent to Legal.';
        }

        return null;
    }

    public static function voidDocumentBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        return self::openForFiles($r, $po);
    }

    public static function finalizeBlockReason(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        if ($reason = self::common($r, $po, [TerminationStage::WithLegal], PurchaseOrderStatus::ForTermination, 'finalized')) {
            return $reason;
        }

        if (self::requireNotice() && ! self::hasNotice($r)) {
            return 'Upload the Notice of Termination first.';
        }

        return null;
    }

    public static function requireNotice(): bool
    {
        return (bool) config('mms.termination.require_notice', true);
    }

    /** True when the request has at least one ACTIVE Notice of Termination file. */
    public static function hasNotice(TerminationRequest $r): bool
    {
        return PoDocument::query()
            ->where('termination_request_id', $r->getKey())
            ->where('type', PoDocumentType::NoticeOfTermination->value)
            ->where('status', PoDocumentStatus::Active->value)
            ->exists();
    }

    private static function openForFiles(TerminationRequest $r, PurchaseOrder $po): ?string
    {
        if ((int) $r->purchase_order_id !== (int) $po->id) {
            return 'This termination request belongs to another PO.';
        }

        $stage = self::stage($r);

        if (! $stage->isOpen()) {
            return "This termination request is {$stage->label()}, so its documents can no longer be changed.";
        }

        return null;
    }

    /** @param  list<TerminationStage>  $stages */
    private static function common(TerminationRequest $r, PurchaseOrder $po, array $stages, PurchaseOrderStatus $poStatus, string $verb): ?string
    {
        if ((int) $r->purchase_order_id !== (int) $po->id) {
            return 'This termination request belongs to another PO.';
        }

        if ($po->isClosed()) {
            return 'This PO is closed.';
        }

        $stage = self::stage($r);

        if (! in_array($stage, $stages, true)) {
            return "This termination request is {$stage->label()}, so it cannot be {$verb} now.";
        }

        if ($po->status !== $poStatus) {
            return "This PO is {$po->status->label()}, so the termination request cannot be {$verb} now.";
        }

        return null;
    }
}
