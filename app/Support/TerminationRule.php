<?php

namespace App\Support;

use App\Enums\PurchaseOrderStatus;
use App\Enums\TerminationStage;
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
