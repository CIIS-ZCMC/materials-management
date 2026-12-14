<?php

namespace App\Support;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\PoDocumentStatus;
use App\Enums\PoDocumentType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\ReplacementStage;
use App\Enums\ReplacementStatus;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\ReplacementRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Flow B (step 8.2a): the ONE place that decides who may do what to a replacement request, and when.
 * Used by ReplacementRequestPolicy (buttons and 403) and by ReplacementRequestService (again, under the PO row lock).
 *
 * PROVISIONAL (PHASE-8-PLAN R1 to R5, config mms.replacement.provisional):
 *   create a request, select lines, withdraw        replacement.initiate
 *   request the advance notice, upload / void the
 *   Advance Notice Letter                            replacement.notify
 *   view the letter                                  replacement.initiate, replacement.notify or documents.view-originals
 *   PO statuses that accept a request                Verified, For termination approval, For termination, Cancelled, Terminated
 *                                                    (the PO has delivered rows; a terminated PO can still hold defective items)
 *   closed PO                                        refused unless mms.replacement.allow_after_closed
 *   order                                            Open -> Notice requested -> (8.2b) Pull-Out -> Retrieved -> Received
 *   quantity                                         at most the delivered quantity of the ROW minus what is already "For replacement"
 *                                                    on it (open, not withdrawn requests); a replaced quantity is free again
 *   withdraw                                         before the supplier retrieves the item (stages Open, Notice requested, Pull-Out)
 *   R3: nothing here changes delivered totals or payment. delivery_items is only READ.
 *   R5: re-inspection is NOT part of the flow (config mms.replacement.reinspection_required, false).
 */
final class ReplacementRule
{
    public const LETTER = 'advance_notice_letter';

    public static function canInitiate(?User $user): bool
    {
        return (bool) $user?->can('replacement.initiate');
    }

    public static function canNotify(?User $user): bool
    {
        return (bool) $user?->can('replacement.notify');
    }

    /** May upload or void the letter. */
    public static function canHandleFiles(?User $user): bool
    {
        return self::canNotify($user);
    }

    /** May open the letter. */
    public static function canViewFiles(?User $user): bool
    {
        return self::canInitiate($user) || self::canNotify($user) || (bool) $user?->can('documents.view-originals');
    }

    /** @return list<PurchaseOrderStatus> */
    public static function poStatuses(): array
    {
        return [
            PurchaseOrderStatus::Verified,
            PurchaseOrderStatus::ForTerminationApproval,
            PurchaseOrderStatus::ForTermination,
            PurchaseOrderStatus::Cancelled,
            PurchaseOrderStatus::Terminated,
        ];
    }

    public static function stage(ReplacementRequest $r): ReplacementStage
    {
        return match (true) {
            $r->withdrawn_at !== null => ReplacementStage::Withdrawn,
            $r->received_on !== null => ReplacementStage::Received,
            $r->supplier_retrieved_on !== null => ReplacementStage::Retrieved,
            $r->pull_out_completed_at !== null => ReplacementStage::PullOut,
            $r->advance_notice_requested_at !== null => ReplacementStage::NoticeRequested,
            default => ReplacementStage::Open,
        };
    }

    /** True when the request has an ACTIVE Advance Notice Letter. */
    public static function hasLetter(ReplacementRequest $r): bool
    {
        return PoDocument::query()
            ->where('replacement_request_id', $r->getKey())
            ->where('type', PoDocumentType::AdvanceNoticeLetter->value)
            ->where('status', PoDocumentStatus::Active->value)
            ->exists();
    }

    // ---- raising a request ------------------------------------------------------------------------

    /** @return string|null why no request can be raised on this PO, or null when one can */
    public static function raiseBlockReason(PurchaseOrder $po): ?string
    {
        if (! in_array($po->status, self::poStatuses(), true)) {
            return "A replacement can only be requested for a PO with delivered items. This PO is {$po->status->label()}.";
        }

        if ($po->isClosed() && ! config('mms.replacement.allow_after_closed', false)) {
            return 'This PO is closed (fully delivered and paid), so a replacement cannot be requested.';
        }

        if (! collect(self::rows((int) $po->id))->contains(fn (array $row) => $row['available'] > 0)) {
            return 'This PO has no delivered quantity left that can be replaced.';
        }

        return null;
    }

    /**
     * The delivered rows of a PO (active rows of deliveries that are not voided) with what is already "For replacement".
     * All quantities are whole thousandths (see Quantity).
     *
     * @return list<array{id: int, iar_number: string, description: string, delivered_on: string, delivered: int, reserved: int, available: int}>
     */
    public static function rows(int $poId): array
    {
        $rows = DB::table('delivery_items as di')
            ->join('deliveries as d', 'd.id', '=', 'di.delivery_id')
            ->join('po_items as pi', 'pi.id', '=', 'di.po_item_id')
            ->where('d.purchase_order_id', $poId)
            ->where('d.status', '!=', DeliveryStatus::Voided->value)
            ->where('di.status', DeliveryItemStatus::Active->value)
            ->orderBy('d.date_received')
            ->orderBy('di.id')
            ->get(['di.id as id', 'di.quantity as quantity', 'di.delivered_on as delivered_on', 'd.iar_number as iar_number', 'pi.description as description']);

        if ($rows->isEmpty()) {
            return [];
        }

        $reserved = self::reservedByRow($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $rows->map(function ($row) use ($reserved): array {
            $delivered = Quantity::thousandths($row->quantity);
            $held = $reserved[(int) $row->id] ?? 0;

            return [
                'id' => (int) $row->id,
                'iar_number' => (string) $row->iar_number,
                'description' => (string) $row->description,
                'delivered_on' => substr((string) $row->delivered_on, 0, 10),
                'delivered' => $delivered,
                'reserved' => $held,
                'available' => max(0, $delivered - $held),
            ];
        })->values()->all();
    }

    /**
     * Quantity already "For replacement" per delivered row: items of requests that are not withdrawn and not yet replaced.
     *
     * @param  list<int>  $deliveryItemIds
     * @return array<int, int> delivery_item_id => thousandths
     */
    public static function reservedByRow(array $deliveryItemIds): array
    {
        if ($deliveryItemIds === []) {
            return [];
        }

        $totals = [];

        $rows = DB::table('replacement_items as ri')
            ->join('replacement_requests as rr', 'rr.id', '=', 'ri.replacement_request_id')
            ->whereIn('ri.delivery_item_id', $deliveryItemIds)
            ->where('ri.status', ReplacementStatus::ForReplacement->value)
            ->whereNull('rr.withdrawn_at')
            ->groupBy('ri.delivery_item_id')
            ->selectRaw('ri.delivery_item_id as id, SUM(ri.quantity) as total')
            ->get();

        foreach ($rows as $row) {
            $totals[(int) $row->id] = Quantity::thousandths($row->total);
        }

        return $totals;
    }

    /**
     * Checks the selected lines against the PO. Keys are the request's input names, so the page shows each message
     * under its own field. An empty array means every line is fine.
     *
     * @param  list<array{delivery_item_id: mixed, quantity: mixed}>  $lines
     * @return array<string, string>
     */
    public static function lineErrors(int $poId, array $lines): array
    {
        $errors = [];
        $byId = collect(self::rows($poId))->keyBy('id');
        $asked = [];

        foreach (array_values($lines) as $i => $line) {
            $id = (int) ($line['delivery_item_id'] ?? 0);
            $row = $byId->get($id);

            if ($row === null) {
                $errors["lines.{$i}.delivery_item_id"] = 'This delivered row does not belong to the PO, or it was voided. Choose it again.';

                continue;
            }

            $text = trim((string) ($line['quantity'] ?? ''));

            if (! Quantity::isValidInput($text)) {
                $errors["lines.{$i}.quantity"] = 'Enter a quantity above zero, with at most 3 decimals.';

                continue;
            }

            $asked[$id] = ($asked[$id] ?? 0) + Quantity::thousandths($text);

            if ($asked[$id] > $row['available']) {
                $errors["lines.{$i}.quantity"] = 'Only '.Quantity::format($row['available']).' can still be replaced on this delivered row (delivered '
                    .Quantity::format($row['delivered']).', already for replacement '.Quantity::format($row['reserved']).').';
            }
        }

        return $errors;
    }

    // ---- actions on one request -------------------------------------------------------------------

    /** The advance notice: only once, on a request that is still Open. */
    public static function noticeBlockReason(ReplacementRequest $r, PurchaseOrder $po): ?string
    {
        if ($reason = self::common($r, $po, 'notified')) {
            return $reason;
        }

        if ($r->advance_notice_requested_at !== null) {
            return 'The advance notice was already requested for this replacement.';
        }

        return null;
    }

    /** Withdraw: before the supplier retrieves the item. */
    public static function withdrawBlockReason(ReplacementRequest $r, PurchaseOrder $po): ?string
    {
        if ($reason = self::common($r, $po, 'withdrawn')) {
            return $reason;
        }

        if (self::stage($r) === ReplacementStage::Retrieved) {
            return 'The supplier already retrieved the item, so the request cannot be withdrawn.';
        }

        return null;
    }

    /**
     * The Advance Notice Letter: only after the advance notice was requested, and one active letter at a time
     * (void the wrong one first).
     *
     * @param  list<string>  $typeKeys
     */
    public static function uploadBlockReason(ReplacementRequest $r, PurchaseOrder $po, array $typeKeys = [self::LETTER]): ?string
    {
        if ($reason = self::common($r, $po, 'changed')) {
            return $reason;
        }

        if (in_array(self::LETTER, $typeKeys, true)) {
            if ($r->advance_notice_requested_at === null) {
                return 'Request the advance notice first, then upload the Advance Notice Letter.';
            }

            if (self::hasLetter($r)) {
                return 'An Advance Notice Letter is already on file. Void it first if you need to upload another one.';
            }
        }

        return null;
    }

    public static function voidDocumentBlockReason(ReplacementRequest $r, PurchaseOrder $po): ?string
    {
        return self::common($r, $po, 'changed');
    }

    /** Shared checks: the request belongs to the PO, is still open, and the PO status still accepts it. */
    private static function common(ReplacementRequest $r, PurchaseOrder $po, string $verb): ?string
    {
        if ((int) $r->purchase_order_id !== (int) $po->id) {
            return 'This replacement request belongs to another PO.';
        }

        $stage = self::stage($r);

        if ($stage === ReplacementStage::Withdrawn) {
            return "This replacement request was withdrawn, so it cannot be {$verb}.";
        }

        if ($stage === ReplacementStage::Received) {
            return "The replacement was already received, so this request cannot be {$verb}.";
        }

        if (! in_array($po->status, self::poStatuses(), true)) {
            return "A replacement cannot be handled while the PO is {$po->status->label()}.";
        }

        return null;
    }
}
