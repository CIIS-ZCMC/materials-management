<?php

namespace App\Repositories;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Enums\PropertyBand;
use App\Enums\PropertyDecisionStatus;
use App\Enums\PropertyDocumentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Read-only counts for the dashboard (step 9.1). Plain query builder on purpose: the dashboard needs numbers,
 * not models. It writes nothing. Concrete class (no interface) so no binding has to be added to
 * AppServiceProvider while other steps are editing it; give it an interface later if a second source appears.
 */
class DashboardRepository
{
    /**
     * Open POs (not closed) per stored status.
     *
     * @return array<string, int> status value => count
     */
    public function openPoCountsByStatus(): array
    {
        return DB::table('purchase_orders')
            ->whereNull('closed_at')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    public function closedPoCount(): int
    {
        return DB::table('purchase_orders')->whereNotNull('closed_at')->count();
    }

    /**
     * Verified POs that are still open: the only POs that can be late. One read feeds the overdue list, the
     * progress breakdown and the supplier ranking.
     *
     * @return Collection<int, object{id: int, po_number: string, supplier_id: int, due_date: string|null}>
     */
    public function verifiedOpenPos(): Collection
    {
        return DB::table('purchase_orders')
            ->where('status', PurchaseOrderStatus::Verified->value)
            ->whereNull('closed_at')
            ->get(['id', 'po_number', 'supplier_id', 'due_date']);
    }

    /**
     * Verified POs per supplier, closed ones included (the "how many POs did they have" side of the ranking).
     *
     * @return array<int, int> supplier_id => count
     */
    public function verifiedPoCountsBySupplier(): array
    {
        return DB::table('purchase_orders')
            ->where('status', PurchaseOrderStatus::Verified->value)
            ->selectRaw('supplier_id, COUNT(*) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string> supplier_id => name
     */
    public function supplierNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('suppliers')->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** Deliveries that count: every delivery that is not voided (one delivery = one IAR). */
    public function deliveryCount(): int
    {
        return DB::table('deliveries')
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->count();
    }

    /**
     * @return array<string, int> 'Y-m-d' (date received) => count
     */
    public function deliveryCountsByDay(string $from, string $to): array
    {
        return DB::table('deliveries')
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->whereBetween('date_received', [$from, $to])
            ->selectRaw('date_received as day, COUNT(*) as total')
            ->groupBy('date_received')
            ->pluck('total', 'day')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Delivered lines still waiting for the Inventory Team's equipment decision: an active row of a delivery
     * that is not voided, with no ACTIVE decision (the 6.2 state "pending_decision"). A closed PO does not hide it.
     */
    public function propertyPendingDecisionCount(): int
    {
        return DB::table('delivery_items')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('delivery_items.status', DeliveryItemStatus::Active->value)
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('property_decisions')
                    ->whereColumn('property_decisions.delivery_item_id', 'delivery_items.id')
                    ->where('property_decisions.status', PropertyDecisionStatus::Active->value);
            })
            ->count();
    }

    /**
     * Active decisions (PAR or ICS band) that still miss at least one document (the 6.2 state
     * "pending_documents"). The documents a band needs come from PropertyBand::documents(), the same list
     * PropertyDocumentRule uses, so the dashboard and the property page cannot disagree.
     */
    /**
     * Step 7.2b, widget "Pending DVs": DVs that are not finished yet, from the same table the DV pages read. A draft that was printed
     * (and not edited since) is ready to send; a DV "for Finance processing" waits for the Messenger.
     *
     * @return array{draft: int, ready_to_send: int, for_finance: int}
     */
    public function pendingDvCounts(): array
    {
        $row = DB::table('disbursement_vouchers')
            ->selectRaw('sum(case when status = ? and printed_at is null then 1 else 0 end) as draft', [DvStatus::Draft->value])
            ->selectRaw('sum(case when status = ? and printed_at is not null then 1 else 0 end) as ready_to_send', [DvStatus::Draft->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as for_finance', [DvStatus::ForFinanceProcessing->value])
            ->first();

        return [
            'draft' => (int) ($row->draft ?? 0),
            'ready_to_send' => (int) ($row->ready_to_send ?? 0),
            'for_finance' => (int) ($row->for_finance ?? 0),
        ];
    }

    /**
     * Step 7.3b, widget "DV processing status": the number of DVs in each stored status (a voided DV is history and is left out by the caller).
     *
     * @return array<string, int> status value => count
     */
    public function dvCountsByStatus(): array
    {
        return DB::table('disbursement_vouchers')
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Step 7.3b, widget "Pending Finance returns": DVs whose status is "returned" NOW, oldest return first. A DV the Processor already
     * reopened as a draft is no longer "returned" (it keeps returned_at until it is sent again, so the column alone is not used).
     */
    public function returnedDvCount(): int
    {
        return DB::table('disbursement_vouchers')->where('status', DvStatus::Returned->value)->count();
    }

    /** @return Collection<int, \stdClass> id, number, po_no, purchase_order_id, payee_name, returned_at, return_reason */
    public function returnedDvs(int $limit): Collection
    {
        return DB::table('disbursement_vouchers')
            ->join('dv_numbers', 'dv_numbers.id', '=', 'disbursement_vouchers.dv_number_id')
            ->where('disbursement_vouchers.status', DvStatus::Returned->value)
            ->orderBy('disbursement_vouchers.returned_at')
            ->orderBy('disbursement_vouchers.id')
            ->limit($limit)
            ->get([
                'disbursement_vouchers.id',
                'dv_numbers.number',
                'disbursement_vouchers.po_no',
                'disbursement_vouchers.purchase_order_id',
                'disbursement_vouchers.payee_name',
                'disbursement_vouchers.returned_at',
                'disbursement_vouchers.return_reason',
            ]);
    }

    /**
     * Step 7.3b, widget "PO and DV summary": deliveries that need payment (not voided, an active delivered quantity above zero: the same
     * ones PoClosingRule and DeliveryPaymentState look at), split into paid / on a DV not paid yet / on no DV, with their amounts.
     * One query. A voided DV counts for nothing (it frees its deliveries).
     *
     * @return array{no_dv: array{count: int, cents: int}, on_dv: array{count: int, cents: int}, paid: array{count: int, cents: int}}
     */
    public function paymentPipeline(): array
    {
        $link = 'exists (select 1 from dv_deliveries dd join disbursement_vouchers dv on dv.id = dd.disbursement_voucher_id where dd.delivery_id = deliveries.id and dv.status %s ?)';

        $rows = DB::table('deliveries')
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('delivery_items')
                ->whereColumn('delivery_items.delivery_id', 'deliveries.id')
                ->where('delivery_items.status', DeliveryItemStatus::Active->value)
                ->where('delivery_items.quantity', '>', 0))
            ->selectRaw(
                "case when ".sprintf($link, '=')." then 'paid' when ".sprintf($link, '!=')." then 'on_dv' else 'no_dv' end as state, count(*) as total, coalesce(sum(deliveries.amount_cents), 0) as cents",
                [DvStatus::PaymentDisbursed->value, DvStatus::Voided->value],
            )
            ->groupBy('state')
            ->get()
            ->keyBy('state');

        $pick = fn (string $state): array => ['count' => (int) ($rows[$state]->total ?? 0), 'cents' => (int) ($rows[$state]->cents ?? 0)];

        return ['no_dv' => $pick('no_dv'), 'on_dv' => $pick('on_dv'), 'paid' => $pick('paid')];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Step 9.1d, "What's new". "New" = appeared after $since (RecentWindow::since(), already in the app timezone, so it
    // compares with the stored timestamps). One count query and one row query per kind: never a query per row.
    // ---------------------------------------------------------------------------------------------------------------

    public function recentPoCount(Carbon $since): int
    {
        return DB::table('purchase_orders')->where('created_at', '>=', $since)->count();
    }

    /** @return Collection<int, \stdClass> id, po_number, status, created_at */
    public function recentPos(Carbon $since, int $limit): Collection
    {
        return DB::table('purchase_orders')
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'po_number', 'status', 'created_at']);
    }

    /**
     * Step 4.8a: POs returned to Procurement after $since and still waiting there, newest first. A PO that is still
     * returned cannot have changed status since, so its status change in the window is the return itself.
     *
     * @return Collection<int, \stdClass> id, po_number, returned_at
     */
    public function recentReturnedPos(Carbon $since): Collection
    {
        $returned = DB::table('purchase_orders')
            ->where('status', PurchaseOrderStatus::Escalated->value)
            ->pluck('po_number', 'id');

        if ($returned->isEmpty()) {
            return collect();
        }

        return Activity::query()
            ->where('subject_type', (new PurchaseOrder)->getMorphClass())
            ->whereIn('subject_id', $returned->keys())
            ->where('event', 'status_changed')
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->get(['subject_id', 'created_at'])
            ->unique('subject_id')
            ->map(fn (Activity $row) => (object) [
                'id' => (int) $row->subject_id,
                'po_number' => $returned[$row->subject_id],
                'returned_at' => $row->created_at,
            ])
            ->values();
    }

    /** Deliveries that count (not voided) recorded after $since. */
    public function recentDeliveryCount(Carbon $since): int
    {
        return DB::table('deliveries')
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /** @return Collection<int, \stdClass> id, iar_number, purchase_order_id, po_number, created_at */
    public function recentDeliveries(Carbon $since, int $limit): Collection
    {
        return DB::table('deliveries')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'deliveries.purchase_order_id')
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->where('deliveries.created_at', '>=', $since)
            ->orderByDesc('deliveries.created_at')
            ->orderByDesc('deliveries.id')
            ->limit($limit)
            ->get([
                'deliveries.id',
                'deliveries.iar_number',
                'deliveries.purchase_order_id',
                'purchase_orders.po_number',
                'deliveries.created_at',
            ]);
    }

    /**
     * Step 8.1b: the OPEN termination requests (not finalized, not withdrawn, not disapproved), counted by the stage that needs
     * action. Same stages as TerminationRule::stage() / CancellationRepository::stageScope().
     *
     * @return array{total: int, approval: int, to_legal: int, with_legal: int}
     */
    public function terminationQueueCounts(): array
    {
        $row = $this->openTerminations()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when decision is null and sent_for_approval_at is not null then 1 else 0 end), 0) as approval')
            ->selectRaw("coalesce(sum(case when decision = 'approved' and legal_requested_at is null then 1 else 0 end), 0) as to_legal")
            ->selectRaw("coalesce(sum(case when decision = 'approved' and legal_requested_at is not null then 1 else 0 end), 0) as with_legal")
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'approval' => (int) ($row->approval ?? 0),
            'to_legal' => (int) ($row->to_legal ?? 0),
            'with_legal' => (int) ($row->with_legal ?? 0),
        ];
    }

    /** @return Collection<int, \stdClass> id, purchase_order_id, po_number, supplier, decision, sent_for_approval_at, legal_requested_at, requested_on; oldest first */
    public function terminationQueueRows(int $limit): Collection
    {
        return $this->openTerminations()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'termination_requests.purchase_order_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->orderBy('termination_requests.id')
            ->limit($limit)
            ->get([
                'termination_requests.id',
                'termination_requests.purchase_order_id',
                'purchase_orders.po_number',
                'suppliers.name as supplier',
                'termination_requests.decision',
                'termination_requests.sent_for_approval_at',
                'termination_requests.legal_requested_at',
                'termination_requests.requested_on',
            ]);
    }

    /** Step 8.1b "What's new": termination requests raised after $since. */
    public function recentTerminationCount(Carbon $since): int
    {
        return DB::table('termination_requests')->where('created_at', '>=', $since)->count();
    }

    /** @return Collection<int, \stdClass> id, purchase_order_id, po_number, created_at */
    public function recentTerminations(Carbon $since, int $limit): Collection
    {
        return DB::table('termination_requests')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'termination_requests.purchase_order_id')
            ->where('termination_requests.created_at', '>=', $since)
            ->orderByDesc('termination_requests.created_at')
            ->orderByDesc('termination_requests.id')
            ->limit($limit)
            ->get([
                'termination_requests.id',
                'termination_requests.purchase_order_id',
                'purchase_orders.po_number',
                'termination_requests.created_at',
            ]);
    }

    /**
     * Step 8.2b: the OPEN replacement requests (not withdrawn, not received), counted by what is waiting. Same stages as
     * ReplacementRule::stage() / ReplacementRepository::stageScope().
     *
     * @return array{total: int, open: int, notice_requested: int, pull_out: int, retrieved: int}
     */
    public function replacementQueueCounts(): array
    {
        $row = $this->openReplacements()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when replacement_requests.advance_notice_requested_at is null then 1 else 0 end), 0) as waiting')
            ->selectRaw('coalesce(sum(case when replacement_requests.advance_notice_requested_at is not null and replacement_requests.pull_out_completed_at is null and replacement_requests.supplier_retrieved_on is null then 1 else 0 end), 0) as notice')
            ->selectRaw('coalesce(sum(case when replacement_requests.pull_out_completed_at is not null and replacement_requests.supplier_retrieved_on is null then 1 else 0 end), 0) as pull_out')
            ->selectRaw('coalesce(sum(case when replacement_requests.supplier_retrieved_on is not null then 1 else 0 end), 0) as retrieved')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'open' => (int) ($row->waiting ?? 0),
            'notice_requested' => (int) ($row->notice ?? 0),
            'pull_out' => (int) ($row->pull_out ?? 0),
            'retrieved' => (int) ($row->retrieved ?? 0),
        ];
    }

    /** @return Collection<int, \stdClass> the open requests, oldest first, with the PO, the supplier and the date columns the stage is read from */
    public function replacementQueueRows(int $limit): Collection
    {
        return $this->openReplacements()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'replacement_requests.purchase_order_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->orderBy('replacement_requests.id')
            ->limit($limit)
            ->get([
                'replacement_requests.id',
                'replacement_requests.purchase_order_id',
                'purchase_orders.po_number',
                'suppliers.name as supplier',
                'replacement_requests.supplier_contacted_on',
                'replacement_requests.advance_notice_requested_at',
                'replacement_requests.pull_out_completed_at',
                'replacement_requests.supplier_retrieved_on',
            ]);
    }

    /** Step 8.2b "What's new": replacement requests raised after $since. */
    public function recentReplacementCount(Carbon $since): int
    {
        return DB::table('replacement_requests')->where('created_at', '>=', $since)->count();
    }

    /** @return Collection<int, \stdClass> id, purchase_order_id, po_number, created_at */
    public function recentReplacements(Carbon $since, int $limit): Collection
    {
        return DB::table('replacement_requests')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'replacement_requests.purchase_order_id')
            ->where('replacement_requests.created_at', '>=', $since)
            ->orderByDesc('replacement_requests.created_at')
            ->orderByDesc('replacement_requests.id')
            ->limit($limit)
            ->get([
                'replacement_requests.id',
                'replacement_requests.purchase_order_id',
                'purchase_orders.po_number',
                'replacement_requests.created_at',
            ]);
    }

    private function openReplacements(): \Illuminate\Database\Query\Builder
    {
        return DB::table('replacement_requests')
            ->whereNull('replacement_requests.withdrawn_at')
            ->whereNull('replacement_requests.received_on');
    }

    private function openTerminations(): \Illuminate\Database\Query\Builder
    {
        return DB::table('termination_requests')
            ->whereNull('termination_requests.finalized_at')
            ->whereNull('termination_requests.withdrawn_at')
            ->where(fn ($q) => $q->whereNull('termination_requests.decision')->orWhere('termination_requests.decision', 'approved'));
    }

    /** DVs that Finance returned after $since and that are still "returned" now. */
    public function recentReturnedDvCount(Carbon $since): int
    {
        return DB::table('disbursement_vouchers')
            ->where('status', DvStatus::Returned->value)
            ->where('returned_at', '>=', $since)
            ->count();
    }

    /** @return Collection<int, \stdClass> id, number, po_no, returned_at */
    public function recentReturnedDvs(Carbon $since, int $limit): Collection
    {
        return DB::table('disbursement_vouchers')
            ->join('dv_numbers', 'dv_numbers.id', '=', 'disbursement_vouchers.dv_number_id')
            ->where('disbursement_vouchers.status', DvStatus::Returned->value)
            ->where('disbursement_vouchers.returned_at', '>=', $since)
            ->orderByDesc('disbursement_vouchers.returned_at')
            ->orderByDesc('disbursement_vouchers.id')
            ->limit($limit)
            ->get([
                'disbursement_vouchers.id',
                'dv_numbers.number',
                'disbursement_vouchers.po_no',
                'disbursement_vouchers.returned_at',
            ]);
    }

    /**
     * Delivered lines that were entered after $since and still wait for the equipment decision (the same "pending_decision"
     * state as propertyPendingDecisionCount(): an active row, a delivery that is not voided, no ACTIVE decision).
     */
    private function recentPropertyLines(Carbon $since)
    {
        return DB::table('delivery_items')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('delivery_items.status', DeliveryItemStatus::Active->value)
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->where('delivery_items.created_at', '>=', $since)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('property_decisions')
                    ->whereColumn('property_decisions.delivery_item_id', 'delivery_items.id')
                    ->where('property_decisions.status', PropertyDecisionStatus::Active->value);
            });
    }

    public function recentPropertyLineCount(Carbon $since): int
    {
        return $this->recentPropertyLines($since)->count();
    }

    /** @return Collection<int, \stdClass> id, iar_number, po_number, created_at */
    public function recentPropertyLineRows(Carbon $since, int $limit): Collection
    {
        return $this->recentPropertyLines($since)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'deliveries.purchase_order_id')
            ->orderByDesc('delivery_items.created_at')
            ->orderByDesc('delivery_items.id')
            ->limit($limit)
            ->get([
                'delivery_items.id',
                'deliveries.iar_number',
                'purchase_orders.po_number',
                'delivery_items.created_at',
            ]);
    }

    public function propertyPendingDocumentCount(): int
    {
        $decisions = DB::table('property_decisions')
            ->join('delivery_items', 'delivery_items.id', '=', 'property_decisions.delivery_item_id')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('property_decisions.status', PropertyDecisionStatus::Active->value)
            ->where('delivery_items.status', DeliveryItemStatus::Active->value)
            ->where('deliveries.status', '!=', DeliveryStatus::Voided->value)
            ->whereIn('property_decisions.band', [PropertyBand::Par->value, PropertyBand::Ics->value])
            ->get(['property_decisions.id', 'property_decisions.band']);

        if ($decisions->isEmpty()) {
            return 0;
        }

        $issued = DB::table('property_documents')
            ->whereIn('property_decision_id', $decisions->pluck('id')->all())
            ->where('status', PropertyDocumentStatus::Issued->value)
            ->get(['property_decision_id', 'type'])
            ->groupBy('property_decision_id')
            ->map(fn (Collection $rows) => $rows->pluck('type')->all());

        $pending = 0;

        foreach ($decisions as $decision) {
            $needed = array_map(
                fn ($type) => $type->value,
                PropertyBand::from($decision->band)->documents(),
            );

            if (array_diff($needed, $issued->get($decision->id, [])) !== []) {
                $pending++;
            }
        }

        return $pending;
    }
}