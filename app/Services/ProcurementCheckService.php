<?php

namespace App\Services;

use App\Enums\PoDocumentStatus;
use App\Models\PaymentReview;
use App\Models\PoChecklistItem;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\PoChecklistForm;
use Illuminate\Support\Facades\Gate;

/**
 * Step 4.8f: what the payment review shows of the PO's Procurement checklist. The marks are COPIED when the review
 * starts, so a later change on the PO never rewrites a review. The page numbers are worked out on every visit,
 * because files may have been replaced since. Nothing here blocks anything.
 */
class ProcurementCheckService
{
    public function __construct(private readonly PoChecklistService $checklists) {}

    /**
     * The copy kept on a new review.
     *
     * @return array{filled: bool, form: string, remarks: string|null, items: list<array{key: string, label: string, required: bool, state: string|null, note: string|null}>}
     */
    public function snapshot(PurchaseOrder $po): array
    {
        $panel = $this->checklists->panel($po, null);
        $items = array_map(fn (array $i): array => [
            'key' => $i['key'], 'label' => $i['label'], 'required' => $i['required'], 'state' => $i['state'], 'note' => $i['note'],
        ], $panel['items']);

        return [
            'filled' => array_filter($items, fn (array $i) => $i['state'] !== null) !== [],
            'form' => (string) $panel['form']['title'],
            'remarks' => $panel['remarks'],
            'items' => $items,
        ];
    }

    /**
     * Required papers that are With Comments or not marked, as marked NOW. Empty when the checklist was never filled
     * (old POs), so those get no warning.
     *
     * @return list<string> paper keys
     */
    public static function openPapers(PurchaseOrder $po): array
    {
        $states = PoChecklistItem::query()->where('purchase_order_id', $po->getKey())->get()
            ->mapWithKeys(fn (PoChecklistItem $row) => [$row->item_key => $row->finalState()])
            ->filter();

        if ($states->isEmpty()) {
            return [];
        }

        return array_values(array_map(
            fn (array $i) => $i['key'],
            array_filter(PoChecklistForm::resolve($po)['items'], fn (array $i) => $i['required'] && ! in_array($states->get($i['key']), ['ok', 'na'], true)),
        ));
    }

    /**
     * The block of the review page, or null for a review started before this step.
     *
     * @return array<string, mixed>|null
     */
    public function view(PaymentReview $review, User $user): ?array
    {
        $saved = $review->checklist_snapshot['procurement'] ?? null;

        if (! is_array($saved)) {
            return null;
        }

        $po = $review->purchaseOrder;
        $pages = $this->firstPages($po);
        $canOpen = $po->consolidated_path !== null && Gate::forUser($user)->allows('viewConsolidated', $po);
        $match = $review->procurement_match;
        $required = array_filter($saved['items'], fn (array $i) => $i['required']);
        $now = $this->snapshot($po);
        $marks = fn (array $copy) => array_column($copy['items'], 'state', 'key');
        $scan = PoDocument::query()
            ->where('purchase_order_id', $po->getKey())
            ->where('status', PoDocumentStatus::Active->value)
            ->where('type', 'supplier_document_checklist')
            ->exists();

        return [
            'filled' => $saved['filled'],
            'form' => $saved['form'],
            'remarks' => $saved['remarks'],
            'required_total' => count($required),
            'required_ok' => count(array_filter($required, fn (array $i) => in_array($i['state'], ['ok', 'na'], true))),
            'items' => array_map(fn (array $i): array => [
                ...$i,
                'state_label' => $i['state'] === null ? 'Not marked' : $this->checklists->label($i['state']),
                'page' => $canOpen ? ($pages[$i['key']] ?? null) : null,
                'exception' => $match['exceptions'][$i['key']] ?? null,
            ], $saved['items']),
            'pdf_url' => $canOpen ? "/purchase-orders/{$po->getKey()}/documents/consolidated" : null,
            'has_scan' => $scan,
            'changed' => $marks($now) !== $marks($saved),
            'match' => $match === null ? null : ['matched' => (bool) $match['matched'], 'by' => $match['by'] ?? null, 'at' => $match['at'] ?? null],
        ];
    }

    /**
     * The first page of each paper in the combined PDF: the PO's own active files in order, page counts added up.
     *
     * @return array<string, int>
     */
    private function firstPages(PurchaseOrder $po): array
    {
        $documents = PoDocument::query()
            ->where('purchase_order_id', $po->getKey())
            ->where('status', PoDocumentStatus::Active->value)
            ->whereNull('delivery_id')->whereNull('termination_request_id')->whereNull('replacement_request_id')
            ->with('sections')
            ->orderBy('sort_order')
            ->get();

        $before = 0;
        $first = [];

        foreach ($documents as $document) {
            foreach ($document->sections as $section) {
                $page = $before + (int) $section->from_page;
                $first[$section->paper_key] = min($first[$section->paper_key] ?? $page, $page);
            }

            // A file with no page count yet (very old) makes the numbers after it unknown.
            if (($document->page_count ?? 0) < 1) {
                break;
            }

            $before += $document->page_count;
        }

        return $first;
    }
}
