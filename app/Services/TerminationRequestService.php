<?php

namespace App\Services;

use App\Support\PoTiming;
use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Contracts\TerminationRequestRepositoryInterface;
use App\Enums\PoDocumentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\TerminationStage;
use App\Events\NoticeToTerminateRequested;
use App\Events\TerminationDecided;
use App\Events\TerminationFinalized;
use App\Events\TerminationSentForApproval;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\PoDocumentChecklist;
use App\Support\StatusTransition;
use App\Support\TerminationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Flow A, step 8.1a: record the end-user's request, verify it, send it for approval, record the decision, withdraw.
 * Every action: one transaction, PO row locked FIRST (PurchaseOrderRepository::findLocked), then the request row, then
 * TerminationRule again (error key "form"). PO status changes only through StatusTransition::apply() (it writes the audit
 * entry); other actions write their own audit entry with the PO as subject (log "po"), so all of it shows on the History tab.
 * Events fire after the commit. No email (Phase 11).
 *
 * Step 8.1b: sendToLegal() (Approved -> With Legal, event NoticeToTerminateRequested), uploadDocuments() and voidDocument()
 * (through PoDocumentService: the files carry termination_request_id and are never merged into the combined PDF), and
 * finalize() (For termination -> Cancelled | Terminated, then PurchaseOrderService::syncClosed() in the same transaction,
 * with the PO still locked, so a PO with nothing left to pay closes at once).
 */
class TerminationRequestService
{
    public function __construct(
        private readonly PurchaseOrderRepositoryInterface $orders,
        private readonly TerminationRequestRepositoryInterface $requests,
        private readonly PoDocumentService $documents,
        private readonly PurchaseOrderService $purchaseOrders,
    ) {}

    /** @param  array<string, mixed>  $data  validated: requester_name, requester_office, requested_on, reason, support_note, proposed_kind */
    public function raise(PurchaseOrder $purchaseOrder, User $actor, array $data, string $origin = 'manual'): TerminationRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $data, $origin) {
            $po = $this->orders->findLocked($purchaseOrder->id);
            $open = $this->requests->openFor($po->id);
            self::refuse($origin === 'delay' ? TerminationRule::delayBlockReason($po, $open) : TerminationRule::raiseBlockReason($po, $open));

            $request = $this->requests->create([
                'purchase_order_id' => $po->id,
                'origin' => $origin,
                'proposed_kind' => $data['proposed_kind'] ?? null,
                'requester_name' => trim((string) $data['requester_name']),
                'requester_office' => filled($data['requester_office'] ?? null) ? trim((string) $data['requester_office']) : null,
                'requested_on' => $data['requested_on'],
                'reason' => trim((string) $data['reason']),
                'support_note' => filled($data['support_note'] ?? null) ? trim((string) $data['support_note']) : null,
                'recorded_by' => $actor->id,
                'rule_provisional' => (bool) config('mms.termination.provisional', true),
            ]);

            Audit::log(
                'termination_requested',
                $po,
                "Recommendation to Terminate recorded on PO {$po->auditLabel()} (request #{$request->id}, from {$request->requester_name})",
                new: ['termination' => self::summary($request)],
                reason: $request->reason,
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });
    }

    /** Step 8.3c: Flow C starts Flow A. The requester is the person who presses the button. */
    public function raiseFromDelay(PurchaseOrder $purchaseOrder, User $actor, string $reason): TerminationRequest
    {
        return $this->raise($purchaseOrder, $actor, [
            'requester_name' => $actor->name,
            'requester_office' => 'Materials Management Section',
            'requested_on' => now(DisplayTime::timezone())->toDateString(),
            'reason' => $reason,
            'proposed_kind' => 'terminated',
        ], 'delay');
    }

    /** @return array{days_late: int, due_date: string}|null what the button needs, or null when it must not show */
    public function delayOffer(PurchaseOrder $po, ?User $user): ?array
    {
        if (! $user?->can('delay.request-termination') || TerminationRule::delayBlockReason($po, $this->requests->openFor($po->id)) !== null) {
            return null;
        }

        $due = $po->due_date->toDateString();

        return ['days_late' => PoTiming::compute($due, null, PoTiming::today(), PoTiming::graceDays())['days_late'], 'due_date' => $due];
    }

    /** @param  array<string, mixed>  $data  validated: verification_note */
    public function verify(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor, array $data): TerminationRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::verifyBlockReason($request, $po));

            $note = filled($data['verification_note'] ?? null) ? trim((string) $data['verification_note']) : null;
            $request->forceFill(['verified_at' => now(), 'verified_by' => $actor->id, 'verification_note' => $note])->save();

            Audit::log(
                'termination_verified',
                $po,
                "Termination request #{$request->id} verified by MMS",
                reason: $note,
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });
    }

    public function sendForApproval(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor): TerminationRequest
    {
        $request = DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::sendBlockReason($request, $po));

            $request->forceFill(['sent_for_approval_at' => now(), 'sent_for_approval_by' => $actor->id])->save();

            // The request's own reason is the reason of the status change (no extra typing, decision 68).
            StatusTransition::apply(
                $po,
                'status',
                PurchaseOrderStatus::ForTerminationApproval,
                reason: "Recommendation to Terminate (request #{$request->id}): {$request->reason}",
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            // Step 8.3c: delay_needs_approval = false. The PO still passes both statuses; no authority is recorded.
            if (TerminationRule::skipsApproval($request)) {
                $note = 'Approval skipped by config (termination.delay_needs_approval is false).';
                $request->forceFill([
                    'decision' => 'approved',
                    'decided_on' => now(DisplayTime::timezone())->toDateString(),
                    'decision_note' => $note,
                    'decided_at' => now(),
                    'decided_by' => $actor->id,
                ])->save();
                StatusTransition::apply($po, 'status', PurchaseOrderStatus::ForTermination, reason: $note, extra: ['termination_request_id' => $request->id], log: 'po');
            }

            return $request;
        });

        TerminationRule::skipsApproval($request) ? TerminationDecided::dispatch($request) : TerminationSentForApproval::dispatch($request);

        return $request;
    }

    /** @param  array<string, mixed>  $data  validated: decision, authority, authority_other, decided_on, decision_reference, decision_note */
    public function decide(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor, array $data): TerminationRequest
    {
        $request = DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::decideBlockReason($request, $po));

            if ($request->requested_on !== null && $data['decided_on'] < $request->requested_on->toDateString()) {
                throw ValidationException::withMessages(['decided_on' => 'The decision date cannot be before the request date ('.$request->requested_on->toDateString().').']);
            }

            $approved = $data['decision'] === 'approved';
            $note = filled($data['decision_note'] ?? null) ? trim((string) $data['decision_note']) : null;
            $reference = filled($data['decision_reference'] ?? null) ? trim((string) $data['decision_reference']) : null;

            $request->forceFill([
                'decision' => $approved ? 'approved' : 'disapproved',
                'authority' => $data['authority'],
                'authority_other' => $data['authority'] === 'other' ? trim((string) ($data['authority_other'] ?? '')) : null,
                'decided_on' => $data['decided_on'],
                'decision_reference' => $reference,
                'decision_note' => $note,
                'decided_at' => now(),
                'decided_by' => $actor->id,
            ])->save();

            $who = self::authorityLabel($request);
            $text = ($approved ? 'Approved' : 'Disapproved')." by {$who} on {$data['decided_on']}"
                .($reference !== null ? " (ref. {$reference})" : '')
                .($note !== null ? ": {$note}" : '');

            StatusTransition::apply(
                $po,
                'status',
                $approved ? PurchaseOrderStatus::ForTermination : PurchaseOrderStatus::Verified,
                reason: "Termination request #{$request->id}: {$text}",
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });

        TerminationDecided::dispatch($request);

        return $request;
    }

    /** @param  array<string, mixed>  $data  validated: reason */
    public function withdraw(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor, array $data): TerminationRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::withdrawBlockReason($request, $po));

            $wasSent = TerminationRule::stage($request) === TerminationStage::ForApproval;
            $reason = trim((string) $data['reason']);

            $request->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => $actor->id, 'withdrawal_reason' => $reason])->save();

            Audit::log(
                'termination_withdrawn',
                $po,
                "Termination request #{$request->id} withdrawn by MMS",
                reason: $reason,
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            if ($wasSent) {
                StatusTransition::apply(
                    $po,
                    'status',
                    PurchaseOrderStatus::Verified,
                    reason: "Termination request #{$request->id} withdrawn: {$reason}",
                    extra: ['termination_request_id' => $request->id],
                    log: 'po',
                );
            }

            return $request;
        });
    }

    // ---- step 8.1b ----------------------------------------------------------------------------------

    /** "Send to Legal": records the date and who pressed it, then fires NoticeToTerminateRequested once (no email, T7). */
    public function sendToLegal(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor): TerminationRequest
    {
        $request = DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::sendToLegalBlockReason($request, $po));

            $request->forceFill(['legal_requested_at' => now(), 'legal_requested_by' => $actor->id])->save();

            Audit::log(
                'termination_sent_to_legal',
                $po,
                "Termination request #{$request->id} sent to the Legal Office for the Notice of Termination",
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            return $request;
        });

        NoticeToTerminateRequested::dispatch($request);

        return $request;
    }

    /**
     * Adds the Notice of Termination and supporting documents (PoDocumentService checks the files and the rule under the locks).
     *
     * @param  list<array{type: string, files: list<\Illuminate\Http\UploadedFile>}>  $groups
     * @return list<PoDocument>
     */
    public function uploadDocuments(PurchaseOrder $po, TerminationRequest $request, array $groups, User $actor): array
    {
        return $this->documents->uploadMany($po, $groups, $actor, null, $request);
    }

    public function voidDocument(PurchaseOrder $po, TerminationRequest $request, PoDocument $document, string $reason, User $actor): void
    {
        $this->documents->voidTerminationDocument($po, $request, $document, $reason, $actor);
    }

    /** Streams one file of the request (the controller has checked viewDocument and that the file belongs to the request). */
    public function fileResponse(PoDocument $document): StreamedResponse
    {
        return $this->documents->fileResponse($document);
    }

    /**
     * Finalize: the PO becomes Cancelled or Terminated (StatusTransition, the reason required), the request records the
     * outcome and the Notice date, and the closing rule runs in the SAME transaction (PoClosingRule through
     * PurchaseOrderService::syncClosed): nothing delivered = closed at once; delivered but unpaid = open until the DV is paid.
     *
     * @param  array<string, mixed>  $data  validated: outcome, notice_received_on, reason
     */
    public function finalize(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, User $actor, array $data): TerminationRequest
    {
        $request = DB::transaction(function () use ($purchaseOrder, $terminationRequest, $actor, $data) {
            [$po, $request] = $this->lock($purchaseOrder, $terminationRequest);
            self::refuse(TerminationRule::finalizeBlockReason($request, $po));

            if ($request->decided_on !== null && $data['notice_received_on'] < $request->decided_on->toDateString()) {
                throw ValidationException::withMessages(['notice_received_on' => 'The Notice date cannot be before the approval date ('.$request->decided_on->toDateString().').']);
            }

            $outcome = $data['outcome'] === 'cancelled' ? PurchaseOrderStatus::Cancelled : PurchaseOrderStatus::Terminated;
            $reason = trim((string) $data['reason']);

            $request->forceFill([
                'outcome' => $outcome->value,
                'notice_received_on' => $data['notice_received_on'],
                'finalized_at' => now(),
                'finalized_by' => $actor->id,
            ])->save();

            StatusTransition::apply(
                $po,
                'status',
                $outcome,
                reason: "Termination request #{$request->id} (Notice of Termination received {$data['notice_received_on']}): {$reason}",
                extra: ['termination_request_id' => $request->id],
                log: 'po',
            );

            // The PO row is still locked by this transaction; the rule re-reads it with the new status.
            $this->purchaseOrders->syncClosed($po);

            return $request;
        });

        TerminationFinalized::dispatch($request);

        return $request;
    }

    /**
     * The Termination tab of the PO page, or null when the person holds neither cancel.* permission and the PO has no request
     * (then the tab is not drawn). People with only po.view see the history read-only.
     *
     * @return array<string, mixed>|null
     */
    public function panel(PurchaseOrder $po, ?User $user): ?array
    {
        $canInitiate = TerminationRule::canInitiate($user);
        $canDecide = TerminationRule::canDecide($user);
        $rows = $this->requests->forPurchaseOrder($po->id);

        if (! $canInitiate && ! $canDecide && $rows->isEmpty()) {
            return null;
        }

        $open = $rows->first(fn (TerminationRequest $r) => TerminationRule::stage($r)->isOpen());

        $raise = $canInitiate ? Gate::forUser($user)->inspect('create', [TerminationRequest::class, $po]) : null;

        return [
            'can_raise' => $raise?->allowed() ?? false,
            // The reason the button is missing, only for people who could press it, and not when a request is already open (the card says it).
            'raise_reason' => $raise !== null && ! $raise->allowed() && $open === null ? $raise->message() : null,
            'open' => $open ? $this->row($open, $po, $user) : null,
            'past' => $rows->reject(fn (TerminationRequest $r) => $open !== null && $r->id === $open->id)
                ->map(fn (TerminationRequest $r) => $this->row($r, $po, null, $user))
                ->values()
                ->all(),
            'authorities' => collect((array) config('mms.termination.authorities'))
                ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])
                ->values()
                ->all(),
            'kinds' => collect((array) config('mms.termination.kinds'))
                ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])
                ->values()
                ->all(),
            'reason_min' => (int) config('mms.termination.reason_min', 5),
            'reason_max' => (int) config('mms.termination.reason_max', 1000),
            'today' => now(DisplayTime::timezone())->toDateString(),
            'provisional' => (bool) config('mms.termination.provisional', true),
            'require_notice' => TerminationRule::requireNotice(),
            'document_types' => PoDocumentChecklist::terminationTypes(),
            'max_file_mb' => PoDocumentService::maxMegabytes(),
            'max_files' => (int) config('mms.uploads.max_files_per_request'),
            'accept' => collect((array) config('mms.uploads.allowed_extensions'))->map(fn ($ext) => '.'.$ext)->implode(','),
            'max_total_mb' => (int) floor(((int) config('mms.uploads.max_request_kb')) / 1024),
            // DeliveryRule::PO_STATUSES = [Verified] already refuses deliveries while the PO waits for the decision or after approval (T6).
            'deliveries_paused' => in_array($po->status, [PurchaseOrderStatus::ForTerminationApproval, PurchaseOrderStatus::ForTermination], true),
            'deliveries_paused_reason' => in_array($po->status, [PurchaseOrderStatus::ForTerminationApproval, PurchaseOrderStatus::ForTermination], true)
                ? "New deliveries cannot be recorded while the PO is \"{$po->status->label()}\". If the request is disapproved or withdrawn, the PO is Verified again and deliveries resume."
                : null,
            'ended' => in_array($po->status, [PurchaseOrderStatus::Cancelled, PurchaseOrderStatus::Terminated], true)
                ? [
                    'status' => $po->status->label(),
                    'closed' => $po->isClosed(),
                    // A PO that ended early with delivered, unpaid deliveries stays open until they are paid (dv.payable_po_statuses).
                    'note' => $po->isClosed()
                        ? 'This PO is closed.'
                        : 'This PO stays open until the deliveries already received are paid. They can still go through a payment review and a DV.',
                ]
                : null,
        ];
    }

    /**
     * $user = who may act (null for past requests: no buttons); $viewer = who reads the files (View links).
     *
     * @return array<string, mixed>
     */
    private function row(TerminationRequest $r, PurchaseOrder $po, ?User $user, ?User $viewer = null): array
    {
        $stage = TerminationRule::stage($r);
        $kinds = (array) config('mms.termination.kinds');
        $gate = $user ? Gate::forUser($user) : null;

        $can = fn (string $ability, bool $holds) => $gate !== null && $holds && $gate->inspect($ability, [$r, $po])->allowed();

        return [
            'id' => $r->id,
            'stage' => ['value' => $stage->value, 'label' => $stage->label()],
            'origin' => $r->origin,
            'proposed_kind' => $r->proposed_kind ? ['value' => $r->proposed_kind, 'label' => (string) ($kinds[$r->proposed_kind] ?? $r->proposed_kind)] : null,
            'requester_name' => $r->requester_name,
            'requester_office' => $r->requester_office,
            'requested_on' => $r->requested_on?->toDateString(),
            'reason' => $r->reason,
            'support_note' => $r->support_note,
            'recorded_by' => $r->recorder?->name,
            'recorded_at' => DisplayTime::format($r->created_at),
            'verified_by' => $r->verifier?->name,
            'verified_at' => DisplayTime::format($r->verified_at),
            'verification_note' => $r->verification_note,
            'sent_by' => $r->sender?->name,
            'sent_at' => DisplayTime::format($r->sent_for_approval_at),
            'authority' => $r->authority ? self::authorityLabel($r) : null,
            'decision' => $r->decision ? ['value' => $r->decision, 'label' => $r->decision === 'approved' ? 'Approved' : 'Disapproved'] : null,
            'decided_on' => $r->decided_on?->toDateString(),
            'decision_reference' => $r->decision_reference,
            'decision_note' => $r->decision_note,
            'decided_by' => $r->decider?->name,
            'decided_at' => DisplayTime::format($r->decided_at),
            'withdrawn_by' => $r->withdrawer?->name,
            'withdrawn_at' => DisplayTime::format($r->withdrawn_at),
            'withdrawal_reason' => $r->withdrawal_reason,
            'legal_requested_by' => $r->legalRequester?->name,
            'legal_requested_at' => DisplayTime::format($r->legal_requested_at),
            'notice_received_on' => $r->notice_received_on?->toDateString(),
            'outcome' => $r->outcome ? ['value' => $r->outcome, 'label' => (string) ($kinds[$r->outcome] ?? $r->outcome)] : null,
            'finalized_by' => $r->finalizer?->name,
            'finalized_at' => DisplayTime::format($r->finalized_at),
            'has_notice' => $r->relationLoaded('documents')
                ? $r->documents->contains(fn (PoDocument $d) => $d->status === PoDocumentStatus::Active && $d->type->value === 'notice_of_termination')
                : TerminationRule::hasNotice($r),
            'documents' => $this->documentRows($r, $viewer ?? $user),
            'can_send_to_legal' => $can('sendToLegal', TerminationRule::canInitiate($user)),
            'can_upload' => $can('uploadDocuments', TerminationRule::canHandleFiles($user)),
            'can_upload_notice' => $can('uploadNotice', TerminationRule::canHandleFiles($user)),
            'can_void_document' => $can('voidDocument', TerminationRule::canHandleFiles($user)),
            'can_finalize' => $can('finalize', TerminationRule::canDecide($user)),
            // Why Finalize is not offered yet, for the person who could press it (for example "Upload the Notice of Termination first").
            'finalize_reason' => $gate !== null && TerminationRule::canDecide($user) && TerminationRule::stage($r) === TerminationStage::WithLegal
                ? $gate->inspect('finalize', [$r, $po])->message()
                : null,
            'can_verify' => $can('verify', TerminationRule::canInitiate($user)),
            'can_send' => $can('sendForApproval', TerminationRule::canInitiate($user)),
            'can_decide' => $can('decide', TerminationRule::canDecide($user)),
            'can_withdraw' => $can('withdraw', TerminationRule::canInitiate($user)),
        ];
    }

    /**
     * The files of one request, oldest first. View links only for people who may open originals (viewDocument).
     *
     * @return list<array<string, mixed>>
     */
    private function documentRows(TerminationRequest $r, ?User $user): array
    {
        $canView = $user !== null && TerminationRule::canViewFiles($user);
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
            'url' => $canView ? route('purchase-orders.termination.documents.file', [$r->purchase_order_id, $r->id, $d->id]) : null,
        ])->values()->all();
    }

    /** @return array{0: PurchaseOrder, 1: TerminationRequest} PO first, then the request (lock order of the project). */
    private function lock(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): array
    {
        $po = $this->orders->findLocked($purchaseOrder->id);
        $request = $this->requests->findLocked($terminationRequest->id);

        return [$po, $request];
    }

    private static function refuse(?string $reason): void
    {
        if ($reason !== null) {
            throw ValidationException::withMessages(['form' => $reason]);
        }
    }

    private static function authorityLabel(TerminationRequest $r): string
    {
        if ($r->authority === null) {
            return 'No authority (approval skipped by config)';
        }

        if ($r->authority === 'other') {
            return $r->authority_other ?: 'Other';
        }

        return (string) (config('mms.termination.authorities')[$r->authority] ?? $r->authority);
    }

    private static function summary(TerminationRequest $r): string
    {
        return trim("{$r->requester_name}".($r->requester_office ? " ({$r->requester_office})" : '').", requested on {$r->requested_on?->toDateString()}");
    }
}
