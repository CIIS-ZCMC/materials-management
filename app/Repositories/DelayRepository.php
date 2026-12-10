<?php

namespace App\Repositories;

use App\Enums\PurchaseOrderStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Step 8.3a: read-only rows for the Delays page (Flow C). Plain query builder, like DashboardRepository: the page needs a few
 * columns, not models. Concrete class (no interface), so nothing has to be bound in AppServiceProvider; give it an interface
 * later if a second source appears.
 *
 * It returns the CANDIDATES only: verified, open POs whose stored due date is before today. Whether one is really late
 * (not fully delivered) and past grace is derived in DelayService with DeliveryTotals and PoTiming, because the delivery
 * progress is not a column.
 */
class DelayRepository
{
    /**
     * @return Collection<int, object{id: int, po_number: string, supplier_id: int, supplier: string|null, due_date: string, po_date: string|null}>
     */
    public function lateCandidates(string $today, string $search = ''): Collection
    {
        $query = DB::table('purchase_orders')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.status', PurchaseOrderStatus::Verified->value)
            ->whereNull('purchase_orders.closed_at')
            ->whereNotNull('purchase_orders.due_date')
            ->where('purchase_orders.due_date', '<', $today);

        $term = trim($search);

        if ($term !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

            $query->where(function ($q) use ($like) {
                $q->where('purchase_orders.po_number', 'like', $like)
                    ->orWhere('suppliers.name', 'like', $like);
            });
        }

        return $query->get([
            'purchase_orders.id',
            'purchase_orders.po_number',
            'purchase_orders.supplier_id',
            'suppliers.name as supplier',
            'purchase_orders.due_date',
            'purchase_orders.po_date',
        ]);
    }
}
