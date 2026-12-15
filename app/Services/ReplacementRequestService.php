<?php

namespace App\Services;

use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Contracts\ReplacementRequestRepositoryInterface;
use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\PoDocumentStatus;
use App\Enums\ReplacementStage;
use App\Enums\ReplacementStatus;
use App\Events\ReplacementNoticeRequested;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\ReplacementItem;
use App\Models\ReplacementRequest;
use App\Models\User;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\PoDocumentChecklist;
use App\Support\Quantity;
use App\Support\StatusTransition;
use App\Support\ReplacementRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Flow B, step 8.2a: record that delivered items must be replaced, request the advance notice, upload the Advance Notice
 * Letter, withdraw. Every action: one transaction, PO row locked FIRST (PurchaseOrderRepository::findLocked), then the
 * request row, then ReplacementRule again (error key "form"). Every action writes its own audit entry with the PO as subject
 * (log "po"), so all of it shows on the History tab. Events fire after the commit. No email (Phase 11).
 *
 * R3: this service never writes to delivery_items, deliveries, DVs or the PO status. Delivered totals and payment stay as they are.
 * The letter is a po_documents row with replacement_request_id (PoDocumentService), never merged into the combined PDF.
 * Step 8.2b adds: Pull-Out Form (complete, print through ReplacementPrintController, signed copy), supplier retrieved, and received:
 * all open items of the request become "replaced" through StatusTransition (R3: delivered totals and payment still do not change).
 * The Replacements list page and the dashboard widget read the same tables (ReplacementRepository, DashboardRepository).
 */
class ReplacementRequestService
{
    public function __construct(
        private readonly PurchaseOrderRepositoryInterface $orders,
        private readonly ReplacementRequestRepositoryInterface $requests,
        private readonly PoDocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated: reason, supplier_contacted_on, supplier_contact_note, lines[delivery_item_id, quantity, remarks]
     */
    public function raise(PurchaseOrder $purchaseOrder, User $actor, array $data): ReplacementRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $data) {
            $po = $this->orders->findLocked($purchaseOrder->id);
            self::refuse(ReplacementRule::raiseBlockReason($po));

            $lines = array_values((array) $data['lines']);
            $errors = ReplacementRule::lineErrors((int) $po->id, $lines);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $request = $this->requests->create([
                'purchase_order_id' => $po->id,
                'reason' => trim((string) $data['reason']),
                'supplier_contacted_on' => $data['supplier_contacted_on'],
                'supplier_contact_note' => filled($data['supplier_contact_note'] ?? null) ? trim((string) $data['supplier_contact_note']) : null,
                'recorded_by' => $actor->id,
                'rule_provisional' => (bool) config('mms.replacement.provisional', true),
            ]);

            $names = [];

            foreach ($lines as $line) {
                $thousandths = Quantity::thousandths((string) $line['quantity']);

                $this->requests->addItem($request, [
                    'delivery_item_id' => (int) $line['delivery_item_id'],
                    'quantity' => Quantity::decimal($thousandths),
                    'remarks' => filled($line['remarks'] ?? null) ? trim((string) $line['remarks']) : null,
                ]);

                $names[] = Quantity::format($thousandths).' x delivered row #'.(int) $line['delivery_item_id'];
            }

            Audit::log(
                'replacement_requested',
                $po,
                "Replacement request #{$request->id} recorded on PO {$po->auditLabel()} (".count($lines).' line'.(count($lines) === 1 ? '' : 's').')',
                new: ['replacement' => 'Supplier contacted on '.$request->supplier_contacted_on->toDateString().'; for replacement: '.implode(', ', $names)],
                reason: $request->reason,
                extra: ['replacement_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });
    }

    /** "Request advance notice": records the date and who pressed it, then fires ReplacementNoticeRequested once (no email). */
    public function requestNotice(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, User $actor): ReplacementRequest
    {
        $request = DB::transaction(function () use ($purchaseOrder, $replacementRequest, $actor) {
            [$po, $request] = $this->lock($purchaseOrder, $replacementRequest);
            self::refuse(ReplacementRule::noticeBlockReason($request, $po));

            $request->forceFill(['advance_notice_requested_at' => now(), 'advance_notice_requested_by' => $actor->id])->save();

            Audit::log(
                'replacement_notice_requested',
                $po,
                "Advance notice requested from the supplier for replacement request #{$request->id} of PO {$po->auditLabel()}",
                extra: ['replacement_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });

        ReplacementNoticeRequested::dispatch($request);

        return $request;
    }

    /** @param  array<string, mixed>  $data  validated: reason */
    public function withdraw(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, User $actor, array $data): ReplacementRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $replacementRequest, $actor, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $replacementRequest);
            self::refuse(ReplacementRule::withdrawBlockReason($request, $po));

            $request->forceFill([
                'withdrawn_at' => now(),
                'withdrawn_by' => $actor->id,
                'withdrawal_reason' => trim((string) $data['reason']),
            ])->save();

            Audit::log(
                'replacement_withdrawn',
                $po,
                "Replacement request #{$request->id} of PO {$po->auditLabel()} withdrawn",
                reason: $request->withdrawal_reason,
                extra: ['replacement_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });
    }

    /** "Complete the Pull-Out Form": records the date and the person; the form is then printed from the system. */
    public function completePullOut(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, User $actor): ReplacementRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $replacementRequest, $actor) {
            [$po, $request] = $this->lock($purchaseOrder, $replacementRequest);
            self::refuse(ReplacementRule::pullOutBlockReason($request, $po));

            $request->forceFill(['pull_out_completed_at' => now(), 'pull_out_completed_by' => $actor->id])->save();

            Audit::log(
                'replacement_pull_out_completed',
                $po,
                "Pull-Out Form completed for replacement request #{$request->id} of PO {$po->auditLabel()}",
                extra: ['replacement_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });
    }

    /** @param  array<string, mixed>  $data  validated: retrieved_on (Y-m-d) */
    public function recordRetrieved(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, User $actor, array $data): ReplacementRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $replacementRequest, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $replacementRequest);
            self::refuse(ReplacementRule::retrievedBlockReason($request, $po));

            $date = (string) $data['retrieved_on'];

            if ($error = ReplacementRule::retrievedDateError($request, $date)) {
                throw ValidationException::withMessages(['retrieved_on' => $error]);
            }

            $request->forceFill(['supplier_retrieved_on' => $date])->save();

            Audit::log(
                'replacement_retrieved',
                $po,
                "The supplier retrieved the item for replacement request #{$request->id} of PO {$po->auditLabel()} on {$date}",
                extra: ['replacement_request_id' => $request->id, 'retrieved_on' => $date],
                log: 'po',
            );

            return $request;
        });
    }

    /**
     * The replacement was received: every item still "For replacement" becomes "Replaced" (StatusTransition, with the date), and the
     * request is finished. Nothing in delivery_items, deliveries or payment is touched (R3).
     *
     * @param  array<string, mixed>  $data  validated: received_on, remarks, and (only when config asks for it) inspected_on, inspection_remarks
     */
    public function recordReceived(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, User $actor, array $data): ReplacementRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $replacementRequest, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $replacementRequest);
            self::refuse(ReplacementRule::receivedBlockReason($request, $po));

            $date = (string) $data['received_on'];

            if ($error = ReplacementRule::receivedDateError($request, $date)) {
                throw ValidationException::withMessages(['received_on' => $error]);
            }

            $items = $request->items()->where('status', ReplacementStatus::ForReplacement->value)->lockForUpdate()->get();

            foreach ($items as $item) {
                StatusTransition::apply($item, 'status', ReplacementStatus::Replaced, extra: ['replacement_request_id' => $request->id], log: 'po');
                $item->forceFill(['replaced_on' => $date])->save();
            }

            $fields = ['received_on' => $date, 'remarks' => filled($data['remarks'] ?? null) ? trim((string) $data['remarks']) : null];

            if (config('mms.replacement.reinspection_required', false)) {
                $fields['inspected_on'] = $data['inspected_on'] ?? null;
                $fields['inspection_remarks'] = filled($data['inspection_remarks'] ?? null) ? trim((string) $data['inspection_remarks']) : null;
            }

            $request->forceFill($fields)->save();

            Audit::log(
                'replacement_received',
                $po,
                "Replacement received for request #{$request->id} of PO {$po->auditLabel()} on {$date} (".$items->count().' item'.($items->count() === 1 ? '' : 's').' replaced)',
                reason: $request->remarks,
                extra: ['replacement_request_id' => $request->id, 'received_on' => $date, 'items' => $items->count()],
                log: 'po',
            );

            return $request;
        });
    }

    /**
     * Adds the Advance Notice Letter or the signed Pull-Out Form (PoDocumentService checks the files and the rule under the locks).
     *
     * @param  list<array{type: string, files: list<\Illuminate\Http\UploadedFile>}>  $groups
     * @return list<PoDocument>
     */
    public function uploadDocuments(PurchaseOrder $po, ReplacementRequest $request, array $groups, User $actor): array
    {
        return $this->documents->uploadMany($po, $groups, $actor, null, null, $request);
    }

    public function voidDocument(PurchaseOrder $po, ReplacementRequest $request, PoDocument $document, string $reason, User $actor): void
    {
        $this->documents->voidReplacementDocument($po, $request, $document, $reason, $actor);
    }

    /** Streams one file of the request (the controller has checked viewDocument and that the file belongs to the request). */
    public function fileResponse(PoDocument $document): StreamedResponse
    {
        return $this->documents->fileResponse($document);
    }

    // ---- the Replacements tab -----------------------------------------------------------------------

    /**
     * The data of the Replacements tab, or null when the person may neither act on a replacement nor read an existing one
     * (then the PO page shows no tab).
     *
     * @return array<string, mixed>|null
     */
    public function panel(PurchaseOrder $po, ?User $user): ?array
    {
        $canInitiate = ReplacementRule::canInitiate($user);
        $canNotify = ReplacementRule::canNotify($user);
        $rows = $this->requests->forPurchaseOrder($po->id);

        if (! $canInitiate && ! $canNotify && $rows->isEmpty()) {
            return null;
        }

        $raise = $canInitiate ? Gate::forUser($user)->inspect('create', [ReplacementRequest::class, $po]) : null;
        $open = $rows->filter(fn (ReplacementRequest $r) => ReplacementRule::stage($r)->isOpen());

        $needsNotice = $open->filter(fn (ReplacementRequest $r) => $r->advance_notice_requested_at === null)->count();
        $needsLetter = $open->filter(fn (ReplacementRequest $r) => $r->advance_notice_requested_at !== null && ! self::hasActiveLetter($r))->count();
        $needsPullOut = ReplacementRule::pullOutRequired()
            ? $open->filter(fn (ReplacementRequest $r) => ReplacementRule::stage($r) === ReplacementStage::NoticeRequested)->count()
            : 0;
        $needsRetrieved = $open->filter(fn (ReplacementRequest $r) => ReplacementRule::stage($r) === ReplacementStage::PullOut
            || (! ReplacementRule::pullOutRequired() && ReplacementRule::stage($r) === ReplacementStage::NoticeRequested))->count();
        $needsReceived = $open->filter(fn (ReplacementRequest $r) => ReplacementRule::stage($r) === ReplacementStage::Retrieved)->count();

        return [
            'can_raise' => $raise?->allowed() ?? false,
            // The reason the button is missing, only for people who could press it.
            'raise_reason' => $raise !== null && ! $raise->allowed() ? $raise->message() : null,
            'lines' => $raise?->allowed()
                ? collect(ReplacementRule::rows((int) $po->id))
                    ->filter(fn (array $row) => $row['available'] > 0)
                    ->map(fn (array $row) => [
                        'id' => $row['id'],
                        'iar_number' => $row['iar_number'],
                        'description' => $row['description'],
                        'delivered_on' => $row['delivered_on'],
                        'delivered' => Quantity::format($row['delivered']),
                        'reserved' => Quantity::format($row['reserved']),
                        'available' => Quantity::format($row['available']),
                    ])
                    ->values()
                    ->all()
                : [],
            'open' => $open->map(fn (ReplacementRequest $r) => $this->row($r, $po, $user))->values()->all(),
            'past' => $rows->reject(fn (ReplacementRequest $r) => ReplacementRule::stage($r)->isOpen())
                ->map(fn (ReplacementRequest $r) => $this->row($r, $po, null, $user))
                ->values()
                ->all(),
            'summary' => [
                'open' => $open->count(),
                'needs_notice' => $needsNotice,
                'needs_letter' => $needsLetter,
                'needs_pull_out' => $needsPullOut,
                'needs_retrieved' => $needsRetrieved,
                'needs_received' => $needsReceived,
            ],
            'pull_out_required' => ReplacementRule::pullOutRequired(),
            'reason_min' => (int) config('mms.replacement.reason_min', 5),
            'reason_max' => (int) config('mms.replacement.reason_max', 1000),
            'today' => now(DisplayTime::timezone())->toDateString(),
            'provisional' => (bool) config('mms.replacement.provisional', true),
            // R5: a clearly marked placeholder. Re-inspection is not part of the flow (config false); nothing reads the columns yet.
            'reinspection_required' => (bool) config('mms.replacement.reinspection_required', false),
            'document_types' => PoDocumentChecklist::replacementTypes(),
            'max_file_mb' => PoDocumentService::maxMegabytes(),
            'max_files' => (int) config('mms.uploads.max_files_per_request'),
            'accept' => collect((array) config('mms.uploads.allowed_extensions'))->map(fn ($ext) => '.'.$ext)->implode(','),
            'max_total_mb' => (int) floor(((int) config('mms.uploads.max_request_kb')) / 1024),
        ];
    }

    /**
     * $user = who may act (null for past requests: no buttons); $viewer = who reads the files (View links).
     *
     * @return array<string, mixed>
     */
    private function row(ReplacementRequest $r, PurchaseOrder $po, ?User $user, ?User $viewer = null): array
    {
        $stage = ReplacementRule::stage($r);
        $gate = $user ? Gate::forUser($user) : null;
        $can = fn (string $ability, bool $holds) => $gate !== null && $holds && $gate->inspect($ability, [$r, $po])->allowed();

        return [
            'id' => $r->id,
            'stage' => ['value' => $stage->value, 'label' => $stage->label()],
            'reason' => $r->reason,
            'supplier_contacted_on' => $r->supplier_contacted_on?->toDateString(),
            'supplier_contact_note' => $r->supplier_contact_note,
            'recorded_by' => $r->recorder?->name,
            'recorded_at' => DisplayTime::format($r->created_at),
            'notice_requested_by' => $r->noticeRequester?->name,
            'notice_requested_at' => DisplayTime::format($r->advance_notice_requested_at),
            'withdrawn_by' => $r->withdrawer?->name,
            'withdrawn_at' => DisplayTime::format($r->withdrawn_at),
            'withdrawal_reason' => $r->withdrawal_reason,
            'has_letter' => self::hasActiveLetter($r),
            'pull_out_completed_by' => $r->pullOutCompleter?->name,
            'pull_out_completed_at' => DisplayTime::format($r->pull_out_completed_at),
            'supplier_retrieved_on' => $r->supplier_retrieved_on?->toDateString(),
            'received_on' => $r->received_on?->toDateString(),
            'received_remarks' => $r->remarks,
            'min_retrieved_on' => collect([ReplacementRule::dayOf($r->advance_notice_requested_at), ReplacementRule::dayOf($r->pull_out_completed_at)])->filter()->max(),
            'min_received_on' => $r->supplier_retrieved_on?->toDateString(),
            'items' => $r->items->map(fn (ReplacementItem $item) => [
                'id' => $item->id,
                'iar_number' => $item->deliveryItem?->delivery?->iar_number,
                'description' => $item->deliveryItem?->poItem?->description,
                'quantity' => Quantity::format(Quantity::thousandths($item->quantity)),
                'remarks' => $item->remarks,
                'status' => ['value' => $item->status->value, 'label' => $item->status->label()],
                'replaced_on' => $item->replaced_on?->toDateString(),
                // The delivered row (or its whole delivery) was voided after the request was made: nothing blocks it, the page warns.
                'source_voided' => $item->deliveryItem === null
                    || $item->deliveryItem->status === DeliveryItemStatus::Voided
                    || $item->deliveryItem->delivery?->status === DeliveryStatus::Voided,
            ])->values()->all(),
            'documents' => $this->documentRows($r, $viewer ?? $user),
            'can_request_notice' => $can('requestNotice', ReplacementRule::canNotify($user)),
            // The file types this person may add to this request right now (letter and/or signed Pull-Out Form).
            'uploadable_types' => $user === null ? [] : collect(PoDocumentChecklist::replacementTypes())
                ->filter(fn (array $type) => ReplacementRule::canUploadType($user, $type['key'])
                    && ReplacementRule::uploadBlockReason($r, $po, [$type['key']]) === null)
                ->values()
                ->all(),
            'can_complete_pull_out' => $can('completePullOut', ReplacementRule::canPullOut($user)),
            'can_record_retrieved' => $can('recordRetrieved', ReplacementRule::canReceive($user)),
            'can_record_received' => $can('recordReceived', ReplacementRule::canReceive($user)),
            // The printed form: for replacement.pullout-form holders, once the form is completed (also after the request is finished).
            'print_url' => ($viewer ?? $user) !== null && Gate::forUser($viewer ?? $user)->inspect('printPullOut', [$r, $po])->allowed()
                ? route('purchase-orders.replacements.print-pull-out', [$r->purchase_order_id, $r->id])
                : null,
            'can_void_document' => $can('voidDocument', ReplacementRule::canHandleFiles($user)),
            'can_withdraw' => $can('withdraw', ReplacementRule::canInitiate($user)),
        ];
    }

    private static function hasActiveLetter(ReplacementRequest $r): bool
    {
        return $r->relationLoaded('documents')
            ? $r->documents->contains(fn (PoDocument $d) => $d->status === PoDocumentStatus::Active && $d->type->value === ReplacementRule::LETTER)
            : ReplacementRule::hasLetter($r);
    }

    /**
     * The files of one request, oldest first. View links only for people who may open them (viewDocument).
     *
     * @return list<array<string, mixed>>
     */
    private function documentRows(ReplacementRequest $r, ?User $user): array
    {
        $canView = $user !== null && ReplacementRule::canViewFiles($user);
        $docs = $r->relationLoaded('documents') ? $r->documents : $r->documents()->with('uploader:id,name')->get();

        return $docs->map(fn (PoDocument $d) => [
            'id' => $d->id,
            'type' => $d->type->label(),
            'type_key' => $d->type->value,
            'original_name' => $d->original_name,
            'status' => $d->status->value,
            'void_reason' => $d->status === PoDocumentStatus::Active ? null : $d->void_reason,
            'uploaded_by' => $d->uploader?->name,
            'uploaded_at' => DisplayTime::format($d->created_at),
            'url' => $canView ? route('purchase-orders.replacements.documents.file', [$r->purchase_order_id, $r->id, $d->id]) : null,
        ])->values()->all();
    }

    /** @return array{0: PurchaseOrder, 1: ReplacementRequest} PO first, then the request (lock order of the project). */
    private function lock(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): array
    {
        $po = $this->orders->findLocked($purchaseOrder->id);
        $request = $this->requests->findLocked($replacementRequest->id);

        return [$po, $request];
    }

    private static function refuse(?string $reason): void
    {
        if ($reason !== null) {
            throw ValidationException::withMessages(['form' => $reason]);
        }
    }
}
