<?php

namespace App\Services;

use App\Enums\DvStatus;
use App\Enums\DeliveryStatus;
use App\Enums\PaymentReviewStatus;
use App\Contracts\PropertyRepositoryInterface;
use App\Exceptions\InvalidStatusTransition;
use App\Models\Delivery;
use App\Models\PaymentReview;
use App\Models\PaymentReviewChecklistItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Policies\PaymentReviewPolicy;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\Money;
use App\Support\PaymentReadinessRule;
use App\Support\StatusTransition;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Payment reviews (step 7.1, Part 4 step 1). Reads, and four writes: create, saveChecklist, recordOverride, void.
 * No DV, no number and no PO or delivery status change exists in this step.
 *
 * Lock order everywhere: the PO row, then the review row, then the delivery rows (lowest id first). Every write checks the
 * rule again under those locks (PaymentReadinessRule), the second line of defence behind the Policy.
 * Errors that belong to a field use that field's key; a rule that blocks the whole action uses "form".
 * The audit log is "dv". Permissions are checked by PaymentReviewPolicy, not here.
 */
class PaymentReviewService
{
    public const PER_PAGE = 15;

    public const TAB_READY = 'ready';

    public const TAB_OPEN = 'open';

    // ---- reading ---------------------------------------------------------------------------------

    /** Step 9.1c: what waits for the DV Processor. Open = no active DV yet. Ready = eligible AND no pending property line. */
    public function waitingCounts(): array
    {
        $eligibleIds = array_keys($this->eligiblePoCounts());
        $readyIds = PurchaseOrder::query()->open()->whereIn('status', PaymentReadinessRule::payableStatusValues())->whereIn('id', $eligibleIds)->pluck('id')->all();
        $blocked = $readyIds === [] ? 0 : count(app(PropertyRepositoryInterface::class)->purchaseOrdersWithPending($readyIds));

        $open = PaymentReview::query()
            ->where('status', PaymentReviewStatus::Open->value)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('disbursement_vouchers')
                ->whereColumn('disbursement_vouchers.payment_review_id', 'payment_reviews.id')
                ->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value))
            ->count();

        return ['open' => $open, 'ready' => count($readyIds) - $blocked, 'blocked' => $blocked];
    }

    /**
     * The queue page: "Ready for DV review" (verified, open POs that have at least one eligible delivery) and
     * "Open reviews". Two tabs, one paginator at a time.
     *
     * @return array<string, mixed>
     */
    public function queue(?string $tab): array
    {
        $tab = $tab === self::TAB_OPEN ? self::TAB_OPEN : self::TAB_READY;
        $eligible = $this->eligiblePoCounts();

        $readyQuery = PurchaseOrder::query()
            ->open()
            ->whereIn('status', PaymentReadinessRule::payableStatusValues())
            ->whereIn('id', array_keys($eligible))
            ->with('supplier:id,name')
            ->orderBy('po_number');

        $openQuery = PaymentReview::query()
            ->where('status', PaymentReviewStatus::Open->value)
            ->with(['purchaseOrder.supplier:id,name', 'creator:id,name'])
            ->withCount('deliveries')
            ->orderByDesc('id');

        $paginator = $tab === self::TAB_OPEN ? $openQuery->paginate(self::PER_PAGE) : $readyQuery->paginate(self::PER_PAGE);

        $rows = $paginator->getCollection()->map(function ($row) use ($tab, $eligible): array {
            if ($tab === self::TAB_READY) {
                /** @var PurchaseOrder $row */
                return [
                    'po_id' => $row->id,
                    'po_number' => $row->po_number,
                    'supplier' => $row->supplier?->name,
                    'eligible' => (int) ($eligible[$row->id] ?? 0),
                ];
            }

            /** @var PaymentReview $row */
            return [
                'id' => $row->id,
                'po_id' => $row->purchase_order_id,
                'po_number' => $row->purchaseOrder->po_number,
                'supplier' => $row->purchaseOrder->supplier?->name,
                'deliveries' => (int) $row->deliveries_count,
                'state' => $this->stateOf($row),
                'created_by' => $row->creator?->name,
                'created_at' => DisplayTime::format($row->created_at),
            ];
        })->values()->all();

        return [
            'tab' => $tab,
            'counts' => [
                'ready' => PurchaseOrder::query()->open()->whereIn('status', PaymentReadinessRule::payableStatusValues())->whereIn('id', array_keys($eligible))->count(),
                'open' => PaymentReview::query()->where('status', PaymentReviewStatus::Open->value)->count(),
            ],
            'rows' => $rows,
            'page' => $this->pageInfo($paginator),
            'provisional' => PaymentReadinessRule::provisional(),
        ];
    }

    /**
     * PO id => number of eligible deliveries (Documents complete, not voided, an active quantity row, not on an open review).
     *
     * @return array<int, int>
     */
    private function eligiblePoCounts(): array
    {
        return DB::table('deliveries')
            ->where('status', DeliveryStatus::Complete->value)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('delivery_items')
                ->whereColumn('delivery_items.delivery_id', 'deliveries.id')
                ->where('delivery_items.status', 'active'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payment_review_deliveries')
                ->whereColumn('payment_review_deliveries.delivery_id', 'deliveries.id')
                ->whereNotNull('payment_review_deliveries.active_delivery_id'))
            ->groupBy('purchase_order_id')
            ->selectRaw('purchase_order_id, count(*) as eligible')
            ->pluck('eligible', 'purchase_order_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The "start a review" page: every delivery of the PO, the eligible ones to tick, the others with their reason.
     *
     * @return array<string, mixed>
     */
    public function startForm(PurchaseOrder $po): array
    {
        $po->loadMissing('supplier:id,name');

        return [
            'purchase_order' => ['id' => $po->id, 'po_number' => $po->po_number, 'supplier' => $po->supplier?->name],
            'deliveries' => collect(PaymentReadinessRule::eligibility($po))->map(fn (array $row): array => [
                ...$this->deliveryRow($row['delivery']),
                'eligible' => $row['reason'] === null,
                'reason' => $row['reason'],
            ])->values()->all(),
            'max_deliveries' => PaymentReadinessRule::maxDeliveries(),
            'provisional' => PaymentReadinessRule::provisional(),
        ];
    }

    /**
     * The review page: the checks with their reasons, the deliveries, the checklist, the override and what the viewer may do.
     * Reasons are shown only to people who hold the permission of the action (the others just see no button).
     *
     * @return array<string, mixed>
     */
    public function detail(PaymentReview $review, User $user): array
    {
        $review->load(['purchaseOrder.supplier', 'creator', 'overrider', 'voider']);
        $evaluation = PaymentReadinessRule::evaluate($review);
        $gate = Gate::forUser($user);

        $edit = $gate->inspect('updateChecklist', $review);
        $override = $gate->inspect('override', $review);
        $void = $gate->inspect('void', $review);
        $reviews = $user->can(PaymentReviewPolicy::REVIEW);
        $head = $user->can(PaymentReadinessRule::overridePermission());

        $saved = $review->checklist->keyBy('item_key');
        $checklist = PaymentReadinessRule::checklistFor($review);

        return [
            'id' => $review->id,
            'status' => ['value' => $review->status->value, 'label' => $review->status->label()],
            'state' => $this->stateInfo($evaluation['state']),
            'provisional' => PaymentReadinessRule::provisional(),
            'rule_provisional' => $review->rule_provisional,
            'purchase_order' => [
                'id' => $review->purchase_order_id,
                'po_number' => $review->purchaseOrder->po_number,
                'supplier' => $review->purchaseOrder->supplier?->name,
                'status' => $review->purchaseOrder->status->label(),
            ],
            'created_by' => $review->creator?->name,
            'created_at' => DisplayTime::format($review->created_at),
            'deliveries' => $review->deliveries->map(fn (Delivery $d) => $this->deliveryRow($d))->values()->all(),
            'checks' => array_map(fn (array $check): array => [
                'key' => $check['key'],
                'label' => $check['label'],
                'severity' => $check['severity'],
                'passed' => $check['passed'],
                'reason' => $check['reason'],
            ], $evaluation['checks']),
            'checklist' => [
                'sample' => PaymentReadinessRule::checklistIsSample(),
                'form' => collect($checklist)->only(['label', 'form_no', 'revision', 'effectivity', 'mode', 'fallback'])->all(),
                'items' => array_map(fn (array $item): array => [
                    ...$item,
                    'state' => ($saved[$item['key']] ?? null)?->state,
                    'note' => ($saved[$item['key']] ?? null)?->note,
                    // Step 4.8b: what the PO checklist said when this review started (null = not marked there).
                    'from_po' => $review->checklist_snapshot['po_marks'][$item['key']] ?? null,
                ], $checklist['items']),
            ],
            // Step 4.8f: null for a review started before the block existed.
            'procurement' => app(ProcurementCheckService::class)->view($review, $user),
            'override' => $review->override_at === null ? null : [
                'reason' => $review->override_reason,
                'by' => $review->overrider?->name,
                'at' => DisplayTime::format($review->override_at),
                'waived' => collect($review->override_snapshot ?? [])->map(fn (array $w) => $w['label'])->values()->all(),
                'covers_now' => $evaluation['covered'],
            ],
            'void' => $review->status === PaymentReviewStatus::Voided ? [
                'reason' => $review->void_reason,
                'by' => $review->voider?->name,
                'at' => $review->voided_at ? DisplayTime::format($review->voided_at) : null,
            ] : null,
            'can' => [
                'edit_checklist' => $edit->allowed(),
                'override' => $override->allowed(),
                'void' => $void->allowed(),
            ],
            'reasons' => [
                'edit_checklist' => ! $edit->allowed() && $reviews ? $edit->message() : null,
                'override' => ! $override->allowed() && $head ? $override->message() : null,
                'void' => ! $void->allowed() && $reviews ? $void->message() : null,
            ],
        ];
    }

    /**
     * Drives the PO page (header button and the list of open reviews). No query for people who may not read reviews.
     *
     * @return array<string, mixed>
     */
    public function panel(PurchaseOrder $po, ?User $user): array
    {
        $canView = $user?->hasAnyPermission(PaymentReviewPolicy::READ_PERMISSIONS) ?? false;
        $create = $user !== null && $canView ? Gate::forUser($user)->inspect('create', [PaymentReview::class, $po]) : null;
        $starts = $user?->can(PaymentReviewPolicy::REVIEW) ?? false;

        return [
            'can_start' => $create?->allowed() ?? false,
            'blocked_reason' => $create !== null && ! $create->allowed() && $starts ? $create->message() : null,
            'can_view' => $canView,
            'provisional' => PaymentReadinessRule::provisional(),
            // Step 7.2: the DVs of this PO (read by dv.prepare or dv.override-incomplete).
            'vouchers' => $user?->hasAnyPermission(['dv.prepare', 'dv.override-incomplete'])
                ? app(DisbursementVoucherService::class)->forPo($po)
                : [],
            'reviews' => ! $canView ? [] : PaymentReview::query()
                ->where('purchase_order_id', $po->id)
                ->where('status', PaymentReviewStatus::Open->value)
                ->withCount('deliveries')
                ->orderByDesc('id')
                ->get()
                ->map(fn (PaymentReview $r): array => [
                    'id' => $r->id,
                    'state' => $this->stateOf($r),
                    'deliveries' => (int) $r->deliveries_count,
                    'created_at' => DisplayTime::format($r->created_at),
                ])->values()->all(),
        ];
    }

    // ---- writing ---------------------------------------------------------------------------------

    /**
     * Starts a review for a PO and a set of its deliveries (decision 62a: only eligible deliveries).
     *
     * @param  list<int|string>  $deliveryIds
     *
     * @throws ValidationException
     */
    public function create(PurchaseOrder $purchaseOrder, array $deliveryIds, User $actor): PaymentReview
    {
        $ids = array_values(array_unique(array_map('intval', $deliveryIds)));
        sort($ids);

        if ($ids === []) {
            throw ValidationException::withMessages(['delivery_ids' => 'Choose at least one delivery.']);
        }

        $max = PaymentReadinessRule::maxDeliveries();

        if ($max !== null && count($ids) > $max) {
            throw ValidationException::withMessages(['delivery_ids' => "A payment review can hold at most {$max} ".($max === 1 ? 'delivery' : 'deliveries').'.']);
        }

        try {
            return DB::transaction(function () use ($purchaseOrder, $ids, $actor): PaymentReview {
                $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();

                if ($reason = PaymentReadinessRule::createBlockReason($po)) {
                    throw ValidationException::withMessages(['form' => $reason]);
                }

                // Lowest id first (the lock order). The eligibility is worked out after the PO lock.
                $rows = Delivery::query()->whereIn('id', $ids)->where('purchase_order_id', $po->id)->orderBy('id')->lockForUpdate()->get();
                $eligibility = collect(PaymentReadinessRule::eligibility($po))->keyBy(fn (array $row) => $row['delivery']->id);

                $errors = [];

                foreach ($ids as $index => $id) {
                    if (! $rows->contains('id', $id)) {
                        $errors["delivery_ids.{$index}"] = 'This delivery does not belong to this PO.';
                    } else {
                        $why = $eligibility->has($id) ? $eligibility[$id]['reason'] : 'This delivery cannot be chosen.';

                        if ($why !== null) {
                            $errors["delivery_ids.{$index}"] = $why;
                        }
                    }
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }

                $snapshot = PaymentReadinessRule::checklistSnapshot($po);
                // Step 4.8c: the PO's Procurement checklist fills the payment lines it maps to (maps_to).
                $poMarks = app(PoChecklistService::class)->finalMarks($po, $snapshot['items']);

                $review = new PaymentReview;
                $review->fill(['purchase_order_id' => $po->id, 'rule_provisional' => PaymentReadinessRule::provisional()]);
                $review->forceFill([
                    'created_by' => $actor->getKey(),
                    // The checklist is copied now, so a later change in config never alters this review.
                    // Step 4.8f: the whole Procurement checklist as it is now, for the block on the review page.
                    'checklist_snapshot' => $snapshot + ['procurement' => app(ProcurementCheckService::class)->snapshot($po)] + ($poMarks === [] ? [] : [
                        'po_marks' => array_map(fn (array $m) => ['state' => $m['state'], 'by' => $m['by']], $poMarks),
                    ]),
                ])->save();

                // Step 4.8b: the review starts from the PO's checklist. A later change on the PO does not touch it.
                foreach ($poMarks as $key => $mark) {
                    (new PaymentReviewChecklistItem)->forceFill([
                        'payment_review_id' => $review->id,
                        'item_key' => $key,
                        'label' => mb_substr($mark['label'], 0, 150),
                        'state' => $mark['state'],
                        'note' => $mark['note'],
                        'set_by' => $mark['set_by'],
                    ])->save();
                }

                foreach ($rows as $delivery) {
                    $review->deliveries()->attach($delivery->id, ['active_delivery_id' => $delivery->id]);
                }

                $review->setRelation('purchaseOrder', $po);

                Audit::log(
                    event: 'dv_review_created',
                    subject: $review,
                    description: "Started payment review #{$review->id} for PO {$po->po_number}",
                    new: [
                        'purchase_order' => $po->po_number,
                        'deliveries' => $rows->map(fn (Delivery $d) => "IAR {$d->iar_number}")->implode(', '),
                        'checklist_form' => $review->checklist_snapshot['label'].' (Rev. '.($review->checklist_snapshot['revision'] ?? '?').')',
                    ],
                    extra: ['purchase_order_id' => $po->id, 'rule_provisional' => $review->rule_provisional],
                    causer: $actor,
                    log: 'dv',
                );

                return $review;
            });
        } catch (UniqueConstraintViolationException) {
            // The database backstop: another request put one of these deliveries on a review a moment ago.
            throw ValidationException::withMessages(['delivery_ids' => 'One of these deliveries was just put on another payment review. Reload the page.']);
        }
    }

    /**
     * Saves the marks of the supplier checklist. Only the keys sent are changed; a key that is not in the configured
     * list is refused. A change is audited with the old and new marks.
     *
     * @param  list<array{key: string, state: string, note?: string|null}>  $marks
     *
     * @throws ValidationException
     */
    public function saveChecklist(PaymentReview $review, array $marks, User $actor, ?string $reason = null): PaymentReview
    {
        $items = collect(PaymentReadinessRule::checklistFor($review)['items'])->keyBy('key');
        $errors = [];

        foreach (array_values($marks) as $index => $mark) {
            $state = (string) ($mark['state'] ?? '');
            $note = trim((string) ($mark['note'] ?? ''));

            if (! $items->has((string) ($mark['key'] ?? ''))) {
                $errors["items.{$index}.key"] = 'This item is not in the checklist.';
            }

            if (! in_array($state, PaymentReviewChecklistItem::STATES, true)) {
                $errors["items.{$index}.state"] = 'Choose OK, Missing or N/A.';
            }

            if (mb_strlen($note) > 500) {
                $errors["items.{$index}.note"] = 'The note can be at most 500 characters.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $reason = trim((string) $reason);

        return DB::transaction(function () use ($review, $marks, $actor, $items, $reason): PaymentReview {
            [$po, $row] = $this->lock($review);

            if ($blocked = PaymentReadinessRule::checklistBlockReason($row)) {
                throw ValidationException::withMessages(['form' => $blocked]);
            }

            $before = [];
            $after = [];
            $saved = $row->checklist()->get()->keyBy('item_key');

            foreach ($marks as $mark) {
                $key = (string) $mark['key'];
                $state = (string) $mark['state'];
                $note = trim((string) ($mark['note'] ?? ''));
                $note = $note === '' ? null : $note;
                $existing = $saved[$key] ?? null;

                if ($existing !== null && $existing->state === $state && $existing->note === $note) {
                    continue;
                }

                // Step 4.8b: changing an item that came from the PO checklist needs a reason.
                if ($existing !== null && $existing->state !== $state && isset($row->checklist_snapshot['po_marks'][$key])
                    && mb_strlen($reason) < (int) config('mms.review.checklist_reason_min', 5)) {
                    throw ValidationException::withMessages(['reason' => 'Say why you are changing what the PO checklist said.']);
                }

                $label = $items[$key]['label'];
                $describe = fn (string $s, ?string $n) => $s.($n !== null ? " ({$n})" : '');

                if ($existing !== null) {
                    $before[$label] = $describe($existing->state, $existing->note);
                }

                $after[$label] = $describe($state, $note);

                $item = $existing ?? new PaymentReviewChecklistItem;
                $item->forceFill([
                    'payment_review_id' => $row->id,
                    'item_key' => $key,
                    'label' => $label,
                    'state' => $state,
                    'note' => $note,
                    'set_by' => $actor->getKey(),
                ])->save();
            }

            if ($after !== []) {
                Audit::log(
                    event: 'dv_review_saved',
                    subject: $row,
                    description: "Saved the supplier checklist of payment review #{$row->id} (PO {$po->po_number})",
                    old: $before === [] ? [] : ['checklist' => $this->flat($before)],
                    new: ['checklist' => $this->flat($after)],
                    reason: $reason === '' ? null : $reason,
                    extra: ['purchase_order_id' => $po->id],
                    causer: $actor,
                    log: 'dv',
                );
            }

            return $row;
        });
    }

    /**
     * Step 4.8f: the DV Team confirms the papers against the Procurement checklist, or writes what differs
     * (paper key => short note). No exceptions = "All papers match". It never blocks anything.
     *
     * @param  array<string, string>  $exceptions
     *
     * @throws ValidationException
     */
    public function saveProcurementMatch(PaymentReview $review, array $exceptions, User $actor): PaymentReview
    {
        return DB::transaction(function () use ($review, $exceptions, $actor): PaymentReview {
            [$po, $row] = $this->lock($review);

            if ($blocked = PaymentReadinessRule::checklistBlockReason($row)) {
                throw ValidationException::withMessages(['form' => $blocked]);
            }

            $saved = $row->checklist_snapshot['procurement'] ?? null;

            if (! is_array($saved) || ! $saved['filled']) {
                throw ValidationException::withMessages(['form' => 'This review has no Procurement checklist to compare with.']);
            }

            $labels = array_column($saved['items'], 'label', 'key');
            $clean = [];
            $texts = [];

            foreach ($exceptions as $key => $note) {
                $note = trim((string) $note);

                if (! isset($labels[$key]) || $note === '') {
                    throw ValidationException::withMessages(['form' => 'Each exception needs a paper from the list and a short note.']);
                }

                $clean[$key] = $note;
                $texts[] = "{$labels[$key]}: {$note}";
            }

            $row->forceFill(['procurement_match' => [
                'matched' => $clean === [],
                'exceptions' => $clean,
                'by' => $actor->name,
                'at' => DisplayTime::format(now()),
            ]])->save();

            Audit::log(
                event: 'dv_review_saved',
                subject: $row,
                description: "Checked the papers against the Procurement checklist on payment review #{$row->id} (PO {$po->po_number})",
                new: ['checklist' => $clean === [] ? 'All papers match' : implode('; ', $texts)],
                extra: ['purchase_order_id' => $po->id],
                causer: $actor,
                log: 'dv',
            );

            return $row;
        });
    }

    /**
     * The MMS Head's override (decision 62c): a reason of 5 to 500 characters and a snapshot of the waivable failures of this
     * moment. Never covers a block check. Recording again replaces the snapshot (the old one stays in the audit entry).
     *
     * @throws ValidationException
     */
    public function recordOverride(PaymentReview $review, string $reason, User $actor): PaymentReview
    {
        $reason = $this->cleanReason($reason);

        return DB::transaction(function () use ($review, $reason, $actor): PaymentReview {
            [$po, $row] = $this->lock($review);

            $evaluation = PaymentReadinessRule::evaluate($row);

            if ($message = PaymentReadinessRule::overrideBlockReason($row, $evaluation)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            $snapshot = PaymentReadinessRule::snapshotFor($evaluation);
            $oldWaived = collect($row->override_snapshot ?? [])->map(fn (array $w) => $w['label'])->implode(', ');

            $row->forceFill([
                'override_reason' => $reason,
                'override_by' => $actor->getKey(),
                'override_at' => now(),
                'override_snapshot' => $snapshot,
            ])->save();

            Audit::log(
                event: 'dv_override_recorded',
                subject: $row,
                description: "Override recorded on payment review #{$row->id} (PO {$po->po_number})",
                old: $oldWaived === '' ? [] : ['override_failures' => $oldWaived],
                new: ['override_failures' => collect($snapshot)->map(fn (array $w) => $w['label'])->implode(', ')],
                reason: $reason,
                extra: ['purchase_order_id' => $po->id, 'snapshot' => $snapshot],
                causer: $actor,
                log: 'dv',
            );

            return $row;
        });
    }

    /**
     * Voids a wrong review with a reason. Its deliveries are free again (the unique column is cleared). The review stays on
     * record. The status change is written by StatusTransition::apply() (log "dv").
     *
     * @throws ValidationException
     */
    public function void(PaymentReview $review, string $reason, User $actor): PaymentReview
    {
        $reason = $this->cleanReason($reason);

        return DB::transaction(function () use ($review, $reason, $actor): PaymentReview {
            [$po, $row] = $this->lock($review);

            if ($message = PaymentReadinessRule::voidBlockReason($row)) {
                throw ValidationException::withMessages(['form' => $message]);
            }

            try {
                StatusTransition::apply(
                    $row,
                    'status',
                    PaymentReviewStatus::Voided,
                    reason: $reason,
                    extra: ['purchase_order_id' => $po->id, 'review_id' => $row->id],
                    log: 'dv',
                );
            } catch (InvalidStatusTransition $e) {
                throw ValidationException::withMessages(['form' => $e->getMessage()]);
            }

            $row->forceFill([
                'void_reason' => $reason,
                'voided_by' => $actor->getKey(),
                'voided_at' => now(),
            ])->save();

            DB::table('payment_review_deliveries')->where('payment_review_id', $row->id)->update(['active_delivery_id' => null]);

            return $row;
        });
    }

    // ---- internals -------------------------------------------------------------------------------

    /**
     * PO row first, then the review row, then the review's delivery rows (lowest id first), all locked.
     *
     * @return array{0: PurchaseOrder, 1: PaymentReview}
     */
    private function lock(PaymentReview $review): array
    {
        $poId = PaymentReview::query()->whereKey($review->getKey())->value('purchase_order_id');
        $po = PurchaseOrder::query()->whereKey($poId)->lockForUpdate()->firstOrFail();
        $row = PaymentReview::query()->whereKey($review->getKey())->lockForUpdate()->firstOrFail();

        $deliveryIds = DB::table('payment_review_deliveries')->where('payment_review_id', $row->id)->orderBy('delivery_id')->pluck('delivery_id')->all();

        if ($deliveryIds !== []) {
            Delivery::query()->whereIn('id', $deliveryIds)->orderBy('id')->lockForUpdate()->get();
        }

        $row->setRelation('purchaseOrder', $po);

        return [$po, $row];
    }

    /** @throws ValidationException */
    private function cleanReason(string $reason): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of 5 to 500 characters.']);
        }

        return $reason;
    }

    /** @param  array<string, string>  $map */
    private function flat(array $map): string
    {
        return collect($map)->map(fn (string $value, string $label) => "{$label}: {$value}")->implode('; ');
    }

    /** @return array{value: string, label: string} */
    private function stateOf(PaymentReview $review): array
    {
        return $this->stateInfo(PaymentReadinessRule::evaluate($review)['state']);
    }

    /** @return array{value: string, label: string} */
    private function stateInfo(string $state): array
    {
        return ['value' => $state, 'label' => PaymentReadinessRule::stateLabel($state)];
    }

    /** @return array<string, mixed> */
    private function deliveryRow(Delivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'iar_number' => $delivery->iar_number,
            'invoice_no' => $delivery->invoice_no,
            'status' => ['value' => $delivery->status->value, 'label' => $delivery->status->label()],
            'amount' => Money::format((int) $delivery->amount_cents),
            'date_received' => $delivery->date_received->toDateString(),
            'fund_cluster' => $delivery->fund_cluster,
        ];
    }

    /** @return array<string, mixed> */
    private function pageInfo($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'prev_url' => $paginator->previousPageUrl(),
            'next_url' => $paginator->nextPageUrl(),
        ];
    }
}
