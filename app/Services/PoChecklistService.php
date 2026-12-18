<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\PaymentReviewChecklistItem;
use App\Models\PoChecklistItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\PaymentReadinessRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 4.8b: the supplier papers checklist of a PO. The items come from the SAME list as the payment review
 * (PaymentReadinessRule::checklistSnapshot, chosen by the PO's mode of procurement). The latest change counts.
 * Nothing here ever blocks another action.
 */
class PoChecklistService
{
    public const PROCUREMENT = 'procurement';

    public const REVIEWER = 'reviewer';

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

    /** After the PO is verified (or later) every change needs a reason. */
    public function needsReason(PurchaseOrder $po): bool
    {
        return ! in_array($po->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Uploaded, PurchaseOrderStatus::Escalated], true);
    }

    /** @return array<string, mixed> */
    public function panel(PurchaseOrder $po, ?User $user): array
    {
        $form = PaymentReadinessRule::checklistSnapshot($po);
        $rows = $this->rows($po);

        $items = array_map(function (array $item) use ($rows): array {
            $row = $rows->get($item['key']);
            $state = $row?->finalState();

            return [
                'key' => $item['key'],
                'label' => $item['label'],
                'required' => (bool) $item['required'],
                'state' => $state,
                'note' => $row?->finalNote(),
                'by' => $state === null ? null : $row->finalUser()?->name,
                'changed_by_reviewer' => $row?->review_state !== null,
                'updated_since_review' => $row !== null && $row->reviewed_at !== null && $row->review_state === null,
                // Why it changed, when the change was made after the PO was verified.
                'reason' => $row?->last_reason,
            ];
        }, $form['items']);

        $required = array_filter($items, fn (array $i) => $i['required']);
        $side = $this->side($po, $user);

        return [
            'form' => ['label' => $form['label'], 'mode' => $form['mode'], 'fallback' => $form['fallback']],
            'sample' => PaymentReadinessRule::checklistIsSample(),
            'items' => array_values($items),
            'can_edit' => $side !== null,
            'side' => $side,
            'needs_reason' => $this->needsReason($po),
            'required_total' => count($required),
            'required_marked' => count(array_filter($required, fn (array $i) => $i['state'] !== null)),
            'missing' => count(array_filter($items, fn (array $i) => $i['state'] === PaymentReviewChecklistItem::MISSING)),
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

            $items = collect(PaymentReadinessRule::checklistSnapshot($po)['items'])->keyBy('key');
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

                $after[$label] = $this->describe($state, $note);

                $row ??= (new PoChecklistItem)->forceFill(['purchase_order_id' => $po->id, 'item_key' => $key]);
                $row->forceFill(['label' => mb_substr($label, 0, 200)]);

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
     * The marks a new payment review starts from.
     *
     * @param  list<array{key: string, label: string}>  $items
     * @return array<string, array{label: string, state: string, note: string|null, set_by: int|null, by: string|null}>
     */
    public function finalMarks(PurchaseOrder $po, array $items): array
    {
        $rows = $this->rows($po);
        $marks = [];

        foreach ($items as $item) {
            $row = $rows->get($item['key']);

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

    /** @return Collection<string, PoChecklistItem> */
    private function rows(PurchaseOrder $po): Collection
    {
        return PoChecklistItem::query()->where('purchase_order_id', $po->id)->with(['setter', 'reviewer'])->get()->keyBy('item_key');
    }

    private function describe(string $state, ?string $note): string
    {
        $text = ['ok' => 'OK', 'missing' => 'Missing', 'na' => 'N/A'][$state] ?? $state;

        return $note === null ? $text : "{$text} ({$note})";
    }

    /** @param  array<string, string>  $map */
    private function flat(array $map): string
    {
        return implode('; ', array_map(fn (string $label, string $value) => "{$label}: {$value}", array_keys($map), $map));
    }
}
