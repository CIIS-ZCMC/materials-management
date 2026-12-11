<?php

namespace App\Services;

use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Contracts\TerminationRequestRepositoryInterface;
use App\Enums\PurchaseOrderStatus;
use App\Enums\TerminationStage;
use App\Events\TerminationDecided;
use App\Events\TerminationSentForApproval;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Support\Audit;
use App\Support\DisplayTime;
use App\Support\StatusTransition;
use App\Support\TerminationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Flow A, step 8.1a: record the end-user's request, verify it, send it for approval, record the decision, withdraw.
 * Every action: one transaction, PO row locked FIRST (PurchaseOrderRepository::findLocked), then the request row, then
 * TerminationRule again (error key "form"). PO status changes only through StatusTransition::apply() (it writes the audit
 * entry); other actions write their own audit entry with the PO as subject (log "po"), so all of it shows on the History tab.
 * Events fire after the commit. No email (Phase 11).
 */
class TerminationRequestService
{
    public function __construct(
        private readonly PurchaseOrderRepositoryInterface $orders,
        private readonly TerminationRequestRepositoryInterface $requests,
    ) {}

    /** @param  array<string, mixed>  $data  validated: requester_name, requester_office, requested_on, reason, support_note, proposed_kind */
    public function raise(PurchaseOrder $purchaseOrder, User $actor, array $data): TerminationRequest
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $data) {
            $po = $this->orders->findLocked($purchaseOrder->id);
            self::refuse(TerminationRule::raiseBlockReason($po, $this->requests->openFor($po->id)));

            $request = $this->requests->create([
                'purchase_order_id' => $po->id,
                'origin' => 'manual',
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

            return $request;
        });

        TerminationSentForApproval::dispatch($request);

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
                ->map(fn (TerminationRequest $r) => $this->row($r, $po, null))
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
            // DeliveryRule::PO_STATUSES = [Verified] already refuses deliveries while the PO waits for the decision or after approval (T6).
            'deliveries_paused' => in_array($po->status, [PurchaseOrderStatus::ForTerminationApproval, PurchaseOrderStatus::ForTermination], true),
        ];
    }

    /** @return array<string, mixed> */
    private function row(TerminationRequest $r, PurchaseOrder $po, ?User $user): array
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
            'can_verify' => $can('verify', TerminationRule::canInitiate($user)),
            'can_send' => $can('sendForApproval', TerminationRule::canInitiate($user)),
            'can_decide' => $can('decide', TerminationRule::canDecide($user)),
            'can_withdraw' => $can('withdraw', TerminationRule::canInitiate($user)),
        ];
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
