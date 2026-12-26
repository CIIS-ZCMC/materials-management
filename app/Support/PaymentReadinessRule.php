<?php

namespace App\Support;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\PaymentReviewStatus;
use App\Enums\PropertyDecisionStatus;
use App\Enums\PropertyDocumentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PaymentReview;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use App\Models\PurchaseOrder;
use App\Services\ProcurementCheckService;
use Illuminate\Support\Facades\DB;

/**
 * The one place the payment-review rules live (step 7.1, PHASE-7-PLAN D1, D4 to D7). PROVISIONAL: the checks, their
 * severities and the checklist are in config/mms.php ("dv"), and every review stores `rule_provisional`.
 *
 * evaluate() is DERIVED on every read and NEVER STORED (decision 1.4). Each check in config "dv.checks" has a severity:
 *   block     nobody can waive it
 *   waivable  the MMS Head may override it (with a reason)
 *   warn      information only; never changes the result
 * A check that is not listed in the config is not evaluated.
 *
 * Overall state:
 *   ready                 no block or waivable check fails (warnings may)
 *   needs_override        only waivable checks fail and the MMS Head has not (fully) overridden them
 *   ready_with_override   only waivable checks fail and an override covers ALL of them
 *   blocked               a block check fails
 *
 * COVERAGE (decision 62c): an override stores, per waived check, the ids that failed (deliveries, lines or checklist keys).
 * It covers a check only while every CURRENT failing id is inside that stored list. So a delivery reopened after the
 * override, or a check that was not failing then, is NOT covered and the review needs the Head again.
 *
 * Each "...BlockReason" method returns null when allowed, or a plain sentence saying why not. PaymentReviewPolicy and
 * PaymentReviewService (again, under row locks) both use it.
 */
final class PaymentReadinessRule
{
    public const BLOCK = 'block';

    public const WAIVABLE = 'waivable';

    public const WARN = 'warn';

    public const READY = 'ready';

    public const NEEDS_OVERRIDE = 'needs_override';

    public const READY_WITH_OVERRIDE = 'ready_with_override';

    public const BLOCKED = 'blocked';

    public const DELIVERY_DOCUMENTS = 'delivery_documents';

    public const SUPPLIER_CHECKLIST = 'supplier_checklist';

    public const HAS_QUANTITIES = 'has_quantities';

    public const PO_STATE = 'po_state';

    public const NO_VOIDED = 'no_voided';

    public const PROPERTY_DOCS = 'property_docs';

    public const AMOUNT_CHECK = 'amount_check';

    /** Step 4.8f: required papers on the PO's Procurement checklist that are not OK or N/A. Warns only. */
    public const PROCUREMENT_CHECKLIST = 'procurement_checklist';

    /** Step 8.2b (PHASE-8-PLAN R6): a delivered item of the review is still waiting to be replaced by the supplier. */
    public const OPEN_REPLACEMENTS = 'open_replacements';

    /** @var list<string> */
    public const KNOWN_CHECKS = [
        self::DELIVERY_DOCUMENTS,
        self::SUPPLIER_CHECKLIST,
        self::HAS_QUANTITIES,
        self::PO_STATE,
        self::NO_VOIDED,
        self::PROPERTY_DOCS,
        self::OPEN_REPLACEMENTS,
        self::AMOUNT_CHECK,
        self::PROCUREMENT_CHECKLIST,
    ];

    // ---- config ----------------------------------------------------------------------------------

    public static function provisional(): bool
    {
        return (bool) config('mms.dv.provisional', true);
    }

    public static function overridePermission(): string
    {
        return (string) config('mms.dv.override.permission', 'dv.override-incomplete');
    }

    /** The most deliveries one review may hold; null = no limit (D1: "one DV per delivery" is a limit of 1). */
    public static function maxDeliveries(): ?int
    {
        $max = config('mms.dv.max_deliveries');

        return is_numeric($max) && (int) $max > 0 ? (int) $max : null;
    }

    /**
     * The configured checks, in config order. An unknown key is ignored; an unknown severity counts as "block" (the safe side).
     *
     * @return list<array{key: string, label: string, severity: string}>
     */
    public static function checks(): array
    {
        $checks = [];

        foreach ((array) config('mms.dv.checks', []) as $row) {
            $key = is_array($row) ? (string) ($row['key'] ?? '') : '';

            if (! in_array($key, self::KNOWN_CHECKS, true) || isset($checks[$key])) {
                continue;
            }

            $severity = (string) ($row['severity'] ?? self::BLOCK);
            $label = trim((string) ($row['label'] ?? ''));

            $checks[$key] = [
                'key' => $key,
                'label' => $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key)),
                'severity' => in_array($severity, [self::BLOCK, self::WAIVABLE, self::WARN], true) ? $severity : self::BLOCK,
            ];
        }

        return array_values($checks);
    }

    /**
     * The supplier-document checklist of a review: the list COPIED when the review was started (form, revision, items).
     * A review made before the copy existed (no snapshot) gets the list worked out now from the PO's mode of procurement.
     *
     * @return array{form: string, label: string, form_no: string|null, revision: string|null, effectivity: string|null, mode: string|null, fallback: bool, items: list<array{key: string, label: string, required: bool}>}
     */
    public static function checklistFor(PaymentReview $review): array
    {
        $snapshot = $review->checklist_snapshot;

        if (is_array($snapshot) && isset($snapshot['items']) && is_array($snapshot['items'])) {
            return [
                'form' => (string) ($snapshot['form'] ?? ''),
                'label' => (string) ($snapshot['label'] ?? 'Supplier document checklist'),
                'form_no' => $snapshot['form_no'] ?? null,
                'revision' => $snapshot['revision'] ?? null,
                'effectivity' => $snapshot['effectivity'] ?? null,
                'mode' => $snapshot['mode'] ?? null,
                'fallback' => (bool) ($snapshot['fallback'] ?? false),
                'items' => self::normalizeItems($snapshot['items']),
            ];
        }

        $review->loadMissing('purchaseOrder');

        return self::checklistSnapshot($review->purchaseOrder);
    }

    /**
     * Works out the list for a PO from its mode of procurement (config mms.dv.supplier_checklist). This is what a new
     * review stores. An empty mode, or one that is not in `mode_map`, uses `fallback_form` and is marked as a fallback.
     *
     * @return array{form: string, label: string, form_no: string|null, revision: string|null, effectivity: string|null, mode: string|null, fallback: bool, items: list<array{key: string, label: string, required: bool}>}
     */
    public static function checklistSnapshot(PurchaseOrder $po): array
    {
        $forms = (array) config('mms.dv.supplier_checklist.forms', []);
        $mode = trim((string) ($po->mode_of_procurement ?? ''));
        $map = [];

        foreach ((array) config('mms.dv.supplier_checklist.mode_map', []) as $text => $key) {
            $map[mb_strtolower(trim((string) $text))] = (string) $key;
        }

        $key = $mode === '' ? null : ($map[mb_strtolower($mode)] ?? null);
        $fallback = $key === null || ! isset($forms[$key]);

        if ($fallback) {
            $key = (string) config('mms.dv.supplier_checklist.fallback_form', '');
        }

        $form = is_array($forms[$key] ?? null) ? $forms[$key] : [];

        return [
            'form' => (string) $key,
            'label' => (string) ($form['label'] ?? 'Supplier document checklist'),
            'form_no' => isset($form['form_no']) ? (string) $form['form_no'] : null,
            'revision' => isset($form['revision']) ? (string) $form['revision'] : null,
            'effectivity' => isset($form['effectivity']) ? (string) $form['effectivity'] : null,
            'mode' => $mode === '' ? null : $mode,
            'fallback' => $fallback,
            'items' => self::normalizeItems((array) ($form['items'] ?? [])),
        ];
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{key: string, label: string, required: bool}>
     */
    private static function normalizeItems(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $key = is_array($row) ? (string) ($row['key'] ?? '') : '';

            if (preg_match('/^[a-z0-9_]{1,60}$/', $key) !== 1 || isset($items[$key])) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));

            $items[$key] = [
                'key' => $key,
                'label' => $label !== '' ? $label : ucfirst(str_replace('_', ' ', $key)),
                'required' => (bool) ($row['required'] ?? true),
            ];
        }

        return array_values($items);
    }

    public static function checklistIsSample(): bool
    {
        return (bool) config('mms.dv.supplier_checklist.sample', true);
    }

    // ---- which deliveries may be chosen ----------------------------------------------------------

    /**
     * Every delivery of the PO with the reason it cannot be chosen (null = eligible). Eligible = "Documents complete",
     * not voided, at least one ACTIVE delivered-item row, and not on another OPEN review (decision 62a).
     *
     * @return list<array{delivery: Delivery, reason: string|null}>
     */
    public static function eligibility(PurchaseOrder $po): array
    {
        $deliveries = Delivery::query()->where('purchase_order_id', $po->getKey())->orderBy('id')->get();
        $ids = $deliveries->pluck('id')->all();

        $withItems = $ids === [] ? [] : DeliveryItem::query()
            ->whereIn('delivery_id', $ids)
            ->where('status', DeliveryItemStatus::Active->value)
            ->distinct()
            ->pluck('delivery_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $reserved = $ids === [] ? [] : DB::table('payment_review_deliveries')
            ->whereIn('delivery_id', $ids)
            ->whereNotNull('active_delivery_id')
            ->pluck('delivery_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $deliveries->map(fn (Delivery $delivery) => [
            'delivery' => $delivery,
            'reason' => self::ineligibleReason($delivery, in_array($delivery->id, $reserved, true), in_array($delivery->id, $withItems, true)),
        ])->all();
    }

    public static function ineligibleReason(Delivery $delivery, bool $onOpenReview, bool $hasQuantities): ?string
    {
        if ($delivery->status === DeliveryStatus::Voided) {
            return 'This delivery was voided.';
        }

        if ($onOpenReview) {
            return 'This delivery is already on another open payment review.';
        }

        if ($delivery->status !== DeliveryStatus::Complete) {
            return 'Its documents are not complete yet (status "'.$delivery->status->label().'").';
        }

        if (! $hasQuantities) {
            return 'No delivered quantity has been entered for it yet.';
        }

        return null;
    }

    /**
     * Step 8.1b: the PO statuses whose delivered goods may still be paid (config dv.payable_po_statuses; default verified,
     * cancelled, terminated). Unknown values in the config are ignored; an empty list falls back to verified only.
     *
     * @return list<PurchaseOrderStatus>
     */
    public static function payableStatuses(): array
    {
        $statuses = collect((array) config('mms.dv.payable_po_statuses', [PurchaseOrderStatus::Verified->value]))
            ->map(fn ($value) => PurchaseOrderStatus::tryFrom((string) $value))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $statuses === [] ? [PurchaseOrderStatus::Verified] : $statuses;
    }

    /** @return list<string> the same list as stored strings, for queries */
    public static function payableStatusValues(): array
    {
        return array_map(fn (PurchaseOrderStatus $s) => $s->value, self::payableStatuses());
    }

    public static function isPayableStatus(PurchaseOrderStatus $status): bool
    {
        return in_array($status, self::payableStatuses(), true);
    }

    /** A review can be started only for an open PO in a payable status (verified; cancelled or terminated since 8.1b). */
    public static function createBlockReason(PurchaseOrder $po): ?string
    {
        if ($po->isClosed()) {
            return 'This PO is closed, so no payment review can be started.';
        }

        if (! self::isPayableStatus($po->status)) {
            return 'A payment review can be started only for a verified PO (or one that was cancelled or terminated with deliveries left to pay). This PO is "'.$po->status->label().'".';
        }

        return null;
    }

    // ---- actions on a review ---------------------------------------------------------------------

    public static function openBlockReason(PaymentReview $review): ?string
    {
        return $review->status === PaymentReviewStatus::Voided ? 'This payment review was voided and can no longer be changed.' : null;
    }

    /** Step 7.2: while an active DV exists the review is frozen (checklist, override and void are refused); voiding the DV unfreezes it. */
    public static function frozenBlockReason(PaymentReview $review): ?string
    {
        $number = DvRule::activeNumberForReview($review->id);

        return $number === null ? null : "DV {$number} was generated from this review, so it can no longer be changed. Void that DV first.";
    }

    public static function checklistBlockReason(PaymentReview $review): ?string
    {
        return self::openBlockReason($review) ?? self::frozenBlockReason($review);
    }

    public static function voidBlockReason(PaymentReview $review): ?string
    {
        if ($review->status === PaymentReviewStatus::Voided) {
            return 'This payment review is already voided.';
        }

        return self::frozenBlockReason($review);
    }

    /**
     * @param  array<string, mixed>  $evaluation  from evaluate()
     */
    public static function overrideBlockReason(PaymentReview $review, array $evaluation): ?string
    {
        if ($reason = self::openBlockReason($review) ?? self::frozenBlockReason($review)) {
            return $reason;
        }

        if ($evaluation['block_failed'] !== []) {
            return 'These checks cannot be overridden: '.implode(', ', array_map(
                fn (array $check) => $check['label'],
                array_filter($evaluation['checks'], fn (array $check) => in_array($check['key'], $evaluation['block_failed'], true)),
            )).'.';
        }

        if ($evaluation['waivable_failed'] === []) {
            return 'Every check passes, so there is nothing to override.';
        }

        if ($evaluation['covered']) {
            return 'The checks that fail now are already covered by the override recorded on '.($review->override_at?->toDateString() ?? 'an earlier date').'.';
        }

        return null;
    }

    // ---- the checks ------------------------------------------------------------------------------

    /**
     * Works out every configured check for a review. Reads the review's deliveries, lines and checklist fresh.
     *
     * @return array{state: string, checks: list<array{key: string, label: string, severity: string, passed: bool, reason: string|null, subjects: list<int|string>}>, block_failed: list<string>, waivable_failed: list<string>, warnings: list<string>, covered: bool}
     */
    public static function evaluate(PaymentReview $review): array
    {
        $review->load(['purchaseOrder', 'deliveries', 'checklist']);

        $po = $review->purchaseOrder;
        $all = $review->deliveries;
        $live = $all->filter(fn (Delivery $d) => $d->status !== DeliveryStatus::Voided)->values();

        $items = $live->isEmpty() ? collect() : DeliveryItem::query()
            ->with(['poItem:id,description,unit_price', 'propertyDecisions.documents'])
            ->whereIn('delivery_id', $live->pluck('id')->all())
            ->where('status', DeliveryItemStatus::Active->value)
            ->get();

        $results = [];

        foreach (self::checks() as $check) {
            $outcome = match ($check['key']) {
                self::DELIVERY_DOCUMENTS => self::deliveryDocuments($live),
                self::SUPPLIER_CHECKLIST => self::supplierChecklist($review),
                self::HAS_QUANTITIES => self::hasQuantities($live, $items),
                self::PO_STATE => self::poState($po, $review),
                self::NO_VOIDED => self::noVoided($all),
                self::PROPERTY_DOCS => self::propertyDocs($items),
                self::OPEN_REPLACEMENTS => self::openReplacements($live, $items),
                self::AMOUNT_CHECK => self::amountCheck($live),
                self::PROCUREMENT_CHECKLIST => self::procurementChecklist($po),
            };

            $results[] = [
                ...$check,
                'passed' => $outcome['subjects'] === [],
                'reason' => $outcome['subjects'] === [] ? null : $outcome['reason'],
                'subjects' => $outcome['subjects'],
            ];
        }

        $failed = array_filter($results, fn (array $r) => ! $r['passed']);
        $blockFailed = self::keys($failed, self::BLOCK);
        $waivableFailed = self::keys($failed, self::WAIVABLE);
        $warnings = self::keys($failed, self::WARN);
        $covered = $waivableFailed !== [] && self::covers($review->override_snapshot, array_values(array_filter($results, fn (array $r) => in_array($r['key'], $waivableFailed, true))));

        $state = match (true) {
            $blockFailed !== [] => self::BLOCKED,
            $waivableFailed === [] => self::READY,
            $covered => self::READY_WITH_OVERRIDE,
            default => self::NEEDS_OVERRIDE,
        };

        return [
            'state' => $state,
            'checks' => $results,
            'block_failed' => $blockFailed,
            'waivable_failed' => $waivableFailed,
            'warnings' => $warnings,
            'covered' => $covered,
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            self::READY => 'Ready',
            self::READY_WITH_OVERRIDE => 'Ready with override',
            self::NEEDS_OVERRIDE => 'Needs MMS Head override',
            default => 'Blocked',
        };
    }

    /**
     * What an override stores: the waivable failures of the moment, with the ids that failed.
     *
     * @param  array<string, mixed>  $evaluation
     * @return array<string, array{label: string, subjects: list<int|string>, reason: string|null}>
     */
    public static function snapshotFor(array $evaluation): array
    {
        $snapshot = [];

        foreach ($evaluation['checks'] as $check) {
            if (! $check['passed'] && in_array($check['key'], $evaluation['waivable_failed'], true)) {
                $snapshot[$check['key']] = ['label' => $check['label'], 'subjects' => $check['subjects'], 'reason' => $check['reason']];
            }
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @param  list<array<string, mixed>>  $failedWaivable
     */
    private static function covers(?array $snapshot, array $failedWaivable): bool
    {
        if ($snapshot === null || $snapshot === []) {
            return false;
        }

        foreach ($failedWaivable as $check) {
            $waived = $snapshot[$check['key']]['subjects'] ?? null;

            if (! is_array($waived)) {
                return false;
            }

            $waived = array_map('strval', $waived);

            foreach ($check['subjects'] as $subject) {
                if (! in_array((string) $subject, $waived, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<int, array<string, mixed>>  $failed
     * @return list<string>
     */
    private static function keys(array $failed, string $severity): array
    {
        return array_values(array_map(
            fn (array $r) => $r['key'],
            array_filter($failed, fn (array $r) => $r['severity'] === $severity),
        ));
    }

    // ---- one method per check; each returns the failing ids (empty = passes) and the reason ------

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function deliveryDocuments($live): array
    {
        $bad = $live->filter(fn (Delivery $d) => $d->status !== DeliveryStatus::Complete);

        return [
            'subjects' => $bad->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'reason' => 'The documents of these deliveries are not complete (reopened or still for uploading): '
                .$bad->map(fn (Delivery $d) => "IAR {$d->iar_number}")->implode(', ').'.',
        ];
    }

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function supplierChecklist(PaymentReview $review): array
    {
        $states = $review->checklist->pluck('state', 'item_key');
        $unmarked = [];
        $missing = [];

        foreach (self::checklistFor($review)['items'] as $item) {
            if (! $item['required']) {
                continue;
            }

            $state = $states[$item['key']] ?? null;

            if ($state === null) {
                $unmarked[$item['key']] = $item['label'];
            } elseif ($state === 'missing') {
                $missing[$item['key']] = $item['label'];
            }
        }

        $parts = [];

        if ($missing !== []) {
            $parts[] = 'Marked missing: '.implode(', ', $missing).'.';
        }

        if ($unmarked !== []) {
            $parts[] = 'Not marked yet: '.implode(', ', $unmarked).'.';
        }

        return ['subjects' => array_keys($missing + $unmarked), 'reason' => implode(' ', $parts)];
    }

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function hasQuantities($live, $items): array
    {
        $withItems = $items->pluck('delivery_id')->unique()->all();
        $bad = $live->filter(fn (Delivery $d) => ! in_array($d->id, $withItems, true));

        return [
            'subjects' => $bad->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'reason' => 'No active delivered quantity is entered for: '.$bad->map(fn (Delivery $d) => "IAR {$d->iar_number}")->implode(', ').'.',
        ];
    }

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function poState(PurchaseOrder $po, PaymentReview $review): array
    {
        // A PO closes when its last delivery is paid. A review that has its own (not voided) DV is finished, not blocked,
        // so a closed PO only fails this check for a review that never got a DV.
        if ($po->isClosed() && DvRule::activeNumberForReview($review->id) === null) {
            return ['subjects' => [$po->id], 'reason' => 'The PO is closed.'];
        }

        if (! self::isPayableStatus($po->status)) {
            return ['subjects' => [$po->id], 'reason' => 'The PO must be verified (or cancelled or terminated with deliveries left to pay); it is "'.$po->status->label().'".'];
        }

        return ['subjects' => [], 'reason' => null];
    }

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function noVoided($all): array
    {
        $bad = $all->filter(fn (Delivery $d) => $d->status === DeliveryStatus::Voided);

        return [
            'subjects' => $bad->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'reason' => 'These deliveries were voided: '.$bad->map(fn (Delivery $d) => "IAR {$d->iar_number}")->implode(', ').'. Start a new review without them.',
        ];
    }

    /**
     * A delivered line "still pending" in the 6.2 sense: no equipment decision yet, or the decision still calls for a
     * PAR / Sub-PAR / ICS that is not issued. Uses PropertyDocumentRule::state() so the two screens never disagree.
     *
     * @return array{subjects: list<int|string>, reason: string|null}
     */
    private static function propertyDocs($items): array
    {
        $pending = [];

        foreach ($items as $item) {
            /** @var DeliveryItem $item */
            $active = $item->propertyDecisions->first(fn (PropertyDecision $d) => $d->status === PropertyDecisionStatus::Active);
            $issued = $active
                ? $active->documents->filter(fn (PropertyDocument $d) => $d->status === PropertyDocumentStatus::Issued)->pluck('type')->all()
                : [];

            if (PropertyDocumentRule::state($active, $issued) !== PropertyDocumentRule::STATE_DONE) {
                $pending[$item->id] = $item->poItem?->description ?? "line #{$item->id}";
            }
        }

        $names = array_slice(array_values($pending), 0, 3);
        $more = count($pending) - count($names);

        return [
            'subjects' => array_map('intval', array_keys($pending)),
            'reason' => count($pending).' delivered '.(count($pending) === 1 ? 'line still needs' : 'lines still need').' an equipment decision or a PAR / Sub-PAR / ICS: '
                .implode('; ', $names).($more > 0 ? " and {$more} more" : '').'.',
        ];
    }

    /**
     * Step 8.2b (R6): a delivered row of the review that is "For replacement" on a request that is not withdrawn. WAIVABLE, so the MMS
     * Head can still let the payment go (PHASE-8-PLAN M11: whether a rejected item is paid is not decided yet). The subjects are the
     * delivered-row ids, so an override covers only the rows that waited when it was recorded. Replaced or withdrawn items pass.
     *
     * @return array{subjects: list<int|string>, reason: string|null}
     */
    private static function openReplacements($live, $items): array
    {
        $ids = $items->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return ['subjects' => [], 'reason' => null];
        }

        $held = DB::table('replacement_items as ri')
            ->join('replacement_requests as rr', 'rr.id', '=', 'ri.replacement_request_id')
            ->whereIn('ri.delivery_item_id', $ids)
            ->where('ri.status', 'for_replacement')
            ->whereNull('rr.withdrawn_at')
            ->pluck('ri.delivery_item_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $iar = $live->pluck('iar_number', 'id');
        $names = $items->filter(fn (DeliveryItem $item) => in_array((int) $item->id, $held, true))
            ->map(fn (DeliveryItem $item) => ($item->poItem?->description ?? "line #{$item->id}").' (IAR '.($iar[$item->delivery_id] ?? '?').')')
            ->values()
            ->all();

        $shown = array_slice($names, 0, 3);
        $more = count($names) - count($shown);

        return [
            'subjects' => $held,
            'reason' => count($held).' delivered '.(count($held) === 1 ? 'item is' : 'items are').' still waiting to be replaced by the supplier: '
                .implode('; ', $shown).($more > 0 ? " and {$more} more" : '').'.',
        ];
    }

    /** @return array{subjects: list<string>, reason: string} */
    private static function procurementChecklist(PurchaseOrder $po): array
    {
        $open = ProcurementCheckService::openPapers($po);
        $count = count($open) === 1 ? '1 required paper is' : count($open).' required papers are';

        return ['subjects' => $open, 'reason' => "Procurement checklist: {$count} not OK or N/A."];
    }

    /** @return array{subjects: list<int|string>, reason: string|null} */
    private static function amountCheck($live): array
    {
        $bad = [];

        foreach ($live as $delivery) {
            $value = DeliveryAmounts::deliveryValueCents($delivery->id);

            if ($value === null) {
                continue;
            }

            $result = DeliveryAmounts::compare((int) $delivery->amount_cents, $value);

            if ($result['state'] === DeliveryAmounts::DIFFERS) {
                // Step 6.4: the Reviewer's remark on the amount (if any) is shown too; information only.
                $remark = trim((string) $delivery->amount_remark);
                $bad[$delivery->id] = "IAR {$delivery->iar_number} (typed Amount ".Money::format((int) $delivery->amount_cents).' against quantities worth '.Money::format($value)
                    .($remark !== '' ? '; remark: '.mb_strimwidth($remark, 0, 120, '...') : '').')';
            }
        }

        return [
            'subjects' => array_map('intval', array_keys($bad)),
            'reason' => 'The typed Amount differs from quantity x price for: '.implode('; ', $bad).'. Information only.',
        ];
    }
}
