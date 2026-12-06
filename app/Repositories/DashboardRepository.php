<?php

namespace App\Repositories;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Enums\PropertyBand;
use App\Enums\PropertyDecisionStatus;
use App\Enums\PropertyDocumentStatus;
use App\Enums\PurchaseOrderStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
