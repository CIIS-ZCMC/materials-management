<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\PaymentReviewChecklistItem;
use App\Models\PoChecklistItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\PoChecklistForm;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 4.8b: the supplier papers checklist of a PO. The latest change counts. Nothing here ever blocks another action.
 * Step 4.8c: the items are the Procurement checklist (the LEFT half of the office form, PoChecklistForm), no longer the
 * list of the payment review. A payment review is pre-filled from it through each item's `maps_to`.
 * Step 4.8e: a paper that has page marks and no mark is marked OK automatically (state_source = 'pages'); that OK is taken
 * back when its pages go away. A mark a person saves (state_source = null) is never changed by page marks.
 */
class PoChecklistService
{
    public const PROCUREMENT = 'procurement';

    public const REVIEWER = 'reviewer';

    /** po_checklist_items.state_source of a mark that came from page marks. */
    public const FROM_PAGES = 'pages';

    /**
     * Which mark this person writes, or null when they may only read.
     * Procurement: po.upload-files. Reviewer: po.review, once the PO has been submitted. A closed PO is locked.
     */
    public function side(PurchaseOrder $po, ?User $user): ?string
    {
        if ($user === null || $po->isClosed()) {
            return null;
        }

        $withProcurement = in_array($po->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Escalated], true);

        if (! $withProcurement && $user->can('po.review')) {
            return self::REVIEWER;
        }

        return $user->can('po.upload-files') ? self::PROCUREMENT : null;
    }

    /**
     * Step 4.8e (PROVISIONAL, ask the MMS Head): a paper is identified when it is N/A (exempt), or has pages or its own file
     * and is not marked Missing. A tick by hand with no file does not count. Step 5 (the Submit gate) will use this too.
     */
    private function identified(?string $state, bool $hasPages): bool
    {
        return $state === PaymentReviewChecklistItem::NA || ($hasPages && $state !== PaymentReviewChecklistItem::MISSING);
    }

    /** Step 4.8e part 5: the config switch. */
    public function gateOn(): bool
    {
        return (bool) config('mms.review.require_papers_to_submit', false);
    }

    /** Why this PO may not be submitted yet because of its papers, or null. The server side of the gate. */
    public function papersBlockReason(PurchaseOrder $po): ?string
    {
        if (! $this->gateOn()) {
            return null;
        }

        $papers = $this->panel($po, null)['not_identified'];

        if ($papers === []) {
            return null;
        }

        $count = count($papers) === 1 ? '1 required paper is' : count($papers).' required papers are';

        return "Not submitted. {$count} not identified yet: ".implode('; ', $papers)
            .'. Upload the file or mark its pages with "Mark what is inside". A paper marked '.$this->label(PaymentReviewChecklistItem::MISSING).' needs its mark changed. Mark N/A only if it does not apply.';
    }

    /**
     * The one place that says whether a paper is required. A later "required_when" rule (for example the OSS
     * only above a PO amount, threshold not known yet) goes here and may use the PO.
     *
     * @param  array<string, mixed>  $item
     */
    private function isRequired(array $item, PurchaseOrder $po): bool
    {
        return (bool) $item['required'];
    }

    /** After the PO is verified (or later) every change needs a reason. */
    public function needsReason(PurchaseOrder $po): bool
    {
        return ! in_array($po->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Uploaded, PurchaseOrderStatus::Escalated], true);
    }

    /** @return array<string, mixed> */
    public function panel(PurchaseOrder $po, ?User $user): array
    {
        $form = PoChecklistForm::resolve($po);
        $rows = $this->rows($po);
        $shown = array_column($form['items'], 'key');

        // Step 4.8e: the red "not identified yet" mark, only while the PO is still being prepared and reviewed (not after Verified).
        $flag = ! $po->isClosed() && ! $this->needsReason($po);
        $withPages = PoDocumentSectionService::papersWithPages($po);

        $items = array_map(function (array $item) use ($po, $rows, $flag, $withPages): array {
            $row = $rows->get($item['key']);
            $state = $row?->finalState();

            return [
                'key' => $item['key'],
                'label' => $item['label'],
                'required' => $this->isRequired($item, $po),
                'not_identified' => $flag && $this->isRequired($item, $po) && ! $this->identified($state, in_array($item['key'], $withPages, true)),
                'state' => $state,
                'note' => $row?->finalNote(),
                'by' => $state === null ? null : $row->finalUser()?->name,
                'changed_by_reviewer' => $row?->review_state !== null && $row->state_source !== self::FROM_PAGES,
                'from_pages' => $state !== null && $row->state_source === self::FROM_PAGES,
                'updated_since_review' => $row !== null && $row->reviewed_at !== null && $row->review_state === null,
                // Why it changed, when the change was made after the PO was verified.
                'reason' => $row?->last_reason,
            ];
        }, $form['items']);

        $required = array_filter($items, fn (array $i) => $i['required']);
        $side = $this->side($po, $user);

        return [
            'form' => [
                'key' => $form['key'],
                'label' => $form['label'],
                'title' => $form['title'],
                'form_no' => $form['form_no'],
                'footnote' => $form['footnote'],
                'mode' => $form['mode'],
                'fallback' => $form['fallback'],
                'chosen' => $form['chosen'],
                'why' => $form['why'],
                'options' => PoChecklistForm::options(),
            ],
            'remarks' => $po->checklist_remarks,
            // Marks saved under a paper that the chosen form does not list (hidden, kept, shown again if the form changes back).
            'hidden_marks' => $rows->filter(fn (PoChecklistItem $row) => $row->finalState() !== null && ! in_array($row->item_key, $shown, true))->count(),
            'sample' => PoChecklistForm::isSample(),
            'items' => array_values($items),
            'can_edit' => $side !== null,
            'side' => $side,
            'needs_reason' => $this->needsReason($po),
            // Step 4.8e part 5: true = the red papers also stop Submit (the screen disables the button).
            'gate' => $this->gateOn(),
            // Step 4.8i: the words for the three buttons.
            'labels' => ['ok' => $this->label('ok'), 'missing' => $this->label('missing'), 'na' => $this->label('na')],
            'required_total' => count($required),
            'required_marked' => count(array_filter($required, fn (array $i) => $i['state'] !== null)),
            'missing' => count(array_filter($items, fn (array $i) => $i['state'] === PaymentReviewChecklistItem::MISSING)),
            'not_identified' => array_values(array_column(array_filter($items, fn (array $i) => $i['not_identified']), 'label')),
            'updated' => count(array_filter($items, fn (array $i) => $i['updated_since_review'])),
        ];
    }

    /**
     * @param  list<array{key: string, state: string, note?: string|null}>  $marks
     *
     * @throws ValidationException
     */
    public function save(PurchaseOrder $purchaseOrder, array $marks, ?string $reason, User $actor): void
    {
        DB::transaction(function () use ($purchaseOrder, $marks, $reason, $actor): void {
            $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();
            $side = $this->side($po, $actor);

            abort_if($side === null, 403);

            $reason = trim((string) $reason);
            $min = (int) config('mms.review.checklist_reason_min', 5);

            if ($this->needsReason($po) && mb_strlen($reason) < $min) {
                throw ValidationException::withMessages(['reason' => "This PO is already verified. Say why the checklist changes (at least {$min} characters)."]);
            }

            $items = collect(PoChecklistForm::resolve($po)['items'])->keyBy('key');
            $rows = $this->rows($po);
            $before = [];
            $after = [];

            foreach ($marks as $index => $mark) {
                $key = (string) $mark['key'];

                if (! $items->has($key)) {
                    throw ValidationException::withMessages(["items.{$index}.key" => 'This item is not in the checklist.']);
                }

                $state = (string) $mark['state'];
                $note = trim((string) ($mark['note'] ?? '')) ?: null;
                $row = $rows->get($key);

                if ($row !== null && $row->finalState() === $state && $row->finalNote() === $note) {
                    continue;
                }

                $label = $items[$key]['label'];

                if ($row !== null && $row->finalState() !== null) {
                    $before[$label] = $this->describe($row->finalState(), $row->finalNote());
                }

                // Step 4.8i: "With Comments" means "see the comment", so there must be one.
                if ($state === PaymentReviewChecklistItem::MISSING && $note === null) {
                    throw ValidationException::withMessages(["items.{$index}.note" => "Write the comment for \"{$label}\" (it is marked {$this->label($state)})."]);
                }

                $after[$label] = $this->describe($state, $note);

                $row ??= (new PoChecklistItem)->forceFill(['purchase_order_id' => $po->id, 'item_key' => $key]);
                // A person decided this mark, so page marks may not change it any more.
                $row->forceFill(['label' => mb_substr($label, 0, 200), 'state_source' => null]);

                if ($this->needsReason($po)) {
                    $row->forceFill(['last_reason' => mb_substr($reason, 0, 500)]);
                }

                $row->forceFill($side === self::REVIEWER
                    ? ['review_state' => $state, 'review_note' => $note, 'reviewed_by' => $actor->getKey(), 'reviewed_at' => now()]
                    // Latest change counts: the Reviewer's correction is cleared (History keeps it).
                    : ['state' => $state, 'note' => $note, 'set_by' => $actor->getKey(), 'set_at' => now(), 'review_state' => null, 'review_note' => null])->save();
            }

            if ($after !== []) {
                Audit::log(
                    event: 'po_checklist_saved',
                    subject: $po,
                    description: "Saved the supplier papers checklist of PO {$po->po_number}",
                    old: $before === [] ? [] : ['checklist' => $this->flat($before)],
                    new: ['checklist' => $this->flat($after)],
                    reason: $reason === '' ? null : $reason,
                    causer: $actor,
                    log: 'po',
                );
            }
        });
    }

    /**
     * "Mark the papers found in the bundle as OK" (for pages marked before this step, or after picking another form):
     * papers of $paperKeys that have pages and no mark yet. Returns how many were marked.
     *
     * @param  list<string>  $paperKeys
     *
     * @throws ValidationException
     */
    public function markFromPages(PurchaseOrder $purchaseOrder, array $paperKeys, ?string $reason, User $actor): int
    {
        return DB::transaction(function () use ($purchaseOrder, $paperKeys, $reason, $actor): int {
            $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();
            abort_if($this->side($po, $actor) === null, 403);

            $reason = $this->requireReason($po, $reason);
            $changes = $this->syncFromPages($po, $paperKeys, $actor, $reason);

            if ($changes['marked'] > 0) {
                Audit::log(
                    event: 'po_checklist_saved',
                    subject: $po,
                    description: "Saved the supplier papers checklist of PO {$po->po_number}",
                    old: $changes['old'],
                    new: $changes['new'],
                    reason: $reason,
                    causer: $actor,
                    log: 'po',
                );
            }

            return $changes['marked'];
        });
    }

    /**
     * Step 4.8e: brings the marks that come from page marks in line with the page marks as they are now, for $paperKeys only.
     *   - a paper of the form with pages and NO mark is marked OK on the actor's side ($mayMark = true only);
     *   - an OK that came from page marks is taken back when the paper has no pages any more.
     * A mark a person saved is never touched. The caller holds the PO lock and writes the audit entry with old/new.
     *
     * @param  list<string>  $paperKeys
     * @return array{marked: int, cleared: int, old: array<string, string>, new: array<string, string>}
     */
    public function syncFromPages(PurchaseOrder $po, array $paperKeys, User $actor, ?string $reason = null, bool $mayMark = true): array
    {
        $items = collect(PoChecklistForm::resolve($po)['items'])->keyBy('key');
        $rows = $this->rows($po);
        $present = PoDocumentSectionService::papersWithPages($po);
        $side = $mayMark ? $this->side($po, $actor) : null;
        $reason = trim((string) $reason);
        $before = [];
        $after = [];
        $marked = 0;
        $cleared = 0;

        foreach (array_unique($paperKeys) as $key) {
            $row = $rows->get($key);
            $hasPages = in_array($key, $present, true);

            if ($hasPages && $side !== null && $items->has($key) && $row?->finalState() === null) {
                $label = $items[$key]['label'];
                $row ??= (new PoChecklistItem)->forceFill(['purchase_order_id' => $po->id, 'item_key' => $key]);
                $row->forceFill(['label' => mb_substr($label, 0, 200), 'state_source' => self::FROM_PAGES]);
                $row->forceFill($side === self::REVIEWER
                    ? ['review_state' => PaymentReviewChecklistItem::OK, 'review_note' => null, 'reviewed_by' => $actor->getKey(), 'reviewed_at' => now()]
                    : ['state' => PaymentReviewChecklistItem::OK, 'note' => null, 'set_by' => $actor->getKey(), 'set_at' => now(), 'review_state' => null, 'review_note' => null]);
                $after[$label] = 'OK (from page marks)';
                $marked++;
            } elseif (! $hasPages && $row !== null && $row->state_source === self::FROM_PAGES && $row->finalState() !== null) {
                $before[$row->label] = $this->describe($row->finalState(), $row->finalNote());
                $after[$row->label] = 'not marked';
                $row->forceFill($row->review_state !== null
                    ? ['review_state' => null, 'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null]
                    : ['state' => null, 'note' => null, 'set_by' => null, 'set_at' => null]);
                $row->forceFill(['state_source' => null]);
                $cleared++;
            } else {
                continue;
            }

            if ($this->needsReason($po) && $reason !== '') {
                $row->forceFill(['last_reason' => mb_substr($reason, 0, 500)]);
            }

            $row->save();
        }

        return [
            'marked' => $marked,
            'cleared' => $cleared,
            'old' => $before === [] ? [] : ['checklist' => $this->flat($before)],
            'new' => $after === [] ? [] : ['checklist' => $this->flat($after)],
        ];
    }

    /**
     * The marks a new payment review starts from. A payment line is filled from the Procurement line whose `maps_to`
     * names it (step 4.8c); a payment line that no Procurement line maps to is not pre-filled.
     *
     * @param  list<array{key: string, label: string}>  $paymentItems
     * @return array<string, array{label: string, state: string, note: string|null, set_by: int|null, by: string|null}>
     */
    public function finalMarks(PurchaseOrder $po, array $paymentItems): array
    {
        $rows = $this->rows($po);
        $source = [];

        foreach (PoChecklistForm::resolve($po)['items'] as $item) {
            if ($item['maps_to'] !== null) {
                $source[$item['maps_to']] ??= $item['key'];
            }
        }

        $marks = [];

        foreach ($paymentItems as $item) {
            $row = isset($source[$item['key']]) ? $rows->get($source[$item['key']]) : null;

            if ($row?->finalState() !== null) {
                $marks[$item['key']] = [
                    'label' => $item['label'],
                    'state' => $row->finalState(),
                    'note' => $row->finalNote(),
                    'set_by' => $row->finalUser()?->getKey(),
                    'by' => $row->finalUser()?->name,
                ];
            }
        }

        return $marks;
    }

    /**
     * Pick another form for this PO, or null for automatic. Marks of papers that exist in both forms (same key) stay;
     * the others are kept but hidden. Allowed for whoever may mark (side()), until the PO is closed; after Verified a reason is needed.
     *
     * @return int how many marked papers the new form does not list
     *
     * @throws ValidationException
     */
    public function chooseForm(PurchaseOrder $purchaseOrder, ?string $formKey, ?string $reason, User $actor): int
    {
        return DB::transaction(function () use ($purchaseOrder, $formKey, $reason, $actor): int {
            $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();
            abort_if($this->side($po, $actor) === null, 403);

            $formKey = trim((string) $formKey);
            $formKey = $formKey === '' || $formKey === 'auto' ? null : $formKey;

            if ($formKey !== null && ! PoChecklistForm::exists($formKey)) {
                throw ValidationException::withMessages(['form' => 'This form is not in the list.']);
            }

            if (($po->procurement_form ?: null) === $formKey) {
                return 0;
            }

            $reason = $this->requireReason($po, $reason);
            $before = PoChecklistForm::resolve($po);

            $po->forceFill(['procurement_form' => $formKey])->save();
            $after = PoChecklistForm::resolve($po);
            $shown = array_column($after['items'], 'key');
            $hidden = $this->rows($po)
                ->filter(fn (PoChecklistItem $row) => $row->finalState() !== null && ! in_array($row->item_key, $shown, true))
                ->count();

            Audit::log(
                event: 'po_checklist_form_changed',
                subject: $po,
                description: "Changed the checklist form of PO {$po->po_number}",
                old: ['checklist_form' => PoChecklistForm::name($before['key'])],
                new: ['checklist_form' => PoChecklistForm::name($after['key']).($formKey === null ? ' (automatic)' : ''), 'hidden_marks' => $hidden],
                reason: $reason,
                causer: $actor,
                log: 'po',
            );

            return $hidden;
        });
    }

    /**
     * The one "Remarks" box of the paper form (optional, up to 1000 characters). Same who/when/reason rules as the marks.
     *
     * @throws ValidationException
     */
    public function saveRemarks(PurchaseOrder $purchaseOrder, ?string $remarks, ?string $reason, User $actor): void
    {
        DB::transaction(function () use ($purchaseOrder, $remarks, $reason, $actor): void {
            $po = PurchaseOrder::query()->whereKey($purchaseOrder->getKey())->lockForUpdate()->firstOrFail();
            abort_if($this->side($po, $actor) === null, 403);

            $remarks = trim((string) $remarks);
            $remarks = $remarks === '' ? null : mb_substr($remarks, 0, 1000);

            if (($po->checklist_remarks ?: null) === $remarks) {
                return;
            }

            $reason = $this->requireReason($po, $reason);
            $old = $po->checklist_remarks;
            $po->forceFill(['checklist_remarks' => $remarks])->save();

            Audit::log(
                event: 'po_checklist_remarks_saved',
                subject: $po,
                description: "Saved the checklist remarks of PO {$po->po_number}",
                old: $old === null ? [] : ['checklist_remarks' => $old],
                new: ['checklist_remarks' => $remarks ?? '(cleared)'],
                reason: $reason,
                causer: $actor,
                log: 'po',
            );
        });
    }

    /** After Verified every change needs a reason; returns the trimmed reason or null. */
    private function requireReason(PurchaseOrder $po, ?string $reason): ?string
    {
        $reason = trim((string) $reason);
        $min = (int) config('mms.review.checklist_reason_min', 5);

        if ($this->needsReason($po) && mb_strlen($reason) < $min) {
            throw ValidationException::withMessages(['reason' => "This PO is already verified. Say why the checklist changes (at least {$min} characters)."]);
        }

        return $reason === '' ? null : $reason;
    }

    /** @return Collection<string, PoChecklistItem> */
    private function rows(PurchaseOrder $po): Collection
    {
        return PoChecklistItem::query()->where('purchase_order_id', $po->id)->with(['setter', 'reviewer'])->get()->keyBy('item_key');
    }

    /** The word shown for a stored mark (step 4.8i, config mms.checklist_labels). */
    public function label(string $state): string
    {
        return (string) config("mms.checklist_labels.{$state}", $state);
    }

    private function describe(string $state, ?string $note): string
    {
        $text = $this->label($state);

        return $note === null ? $text : "{$text} ({$note})";
    }

    /** @param  array<string, string>  $map */
    private function flat(array $map): string
    {
        return implode('; ', array_map(fn (string $label, string $value) => "{$label}: {$value}", array_keys($map), $map));
    }
}
