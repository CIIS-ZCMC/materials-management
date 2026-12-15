<?php

namespace App\Repositories;

use App\Models\ReplacementRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Step 8.2b: rows for the Replacements page (Flow B). Concrete class (no interface), like CancellationRepository.
 *
 * The stage is DERIVED (ReplacementRule::stage()), so a stage tab is the same rule written as a where on the dates:
 *   active            not withdrawn and not received (still being handled)
 *   open              active, advance notice not requested yet
 *   notice_requested  active, notice requested, no Pull-Out Form and not retrieved
 *   pull_out          active, Pull-Out Form completed, not retrieved
 *   retrieved         active, retrieved by the supplier, replacement not received
 *   received          received (and not withdrawn)
 *   withdrawn         withdrawn
 * If ReplacementRule::stage() ever changes, change stageScope() with it (ReplacementFlowTest checks they agree).
 */
class ReplacementRepository
{
    public const STAGES = ['active', 'open', 'notice_requested', 'pull_out', 'retrieved', 'received', 'withdrawn'];

    /** @return LengthAwarePaginator<int, ReplacementRequest> */
    public function page(string $stage, string $search, int $perPage, int $page): LengthAwarePaginator
    {
        $query = ReplacementRequest::query()
            ->with(['purchaseOrder:id,po_number,supplier_id,status', 'purchaseOrder.supplier:id,name'])
            ->withCount('items')
            ->orderByDesc('id');

        $this->stageScope($query, $stage);
        $this->searchScope($query, $search);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> */
    public function counts(string $search): array
    {
        $counts = [];

        foreach (self::STAGES as $stage) {
            $query = ReplacementRequest::query();
            $this->stageScope($query, $stage);
            $this->searchScope($query, $search);
            $counts[$stage] = $query->count();
        }

        $all = ReplacementRequest::query();
        $this->searchScope($all, $search);
        $counts['all'] = $all->count();

        return $counts;
    }

    /** @param  Builder<ReplacementRequest>  $query */
    public function stageScope(Builder $query, string $stage): void
    {
        $active = fn (Builder $q) => $q->whereNull('withdrawn_at')->whereNull('received_on');

        match ($stage) {
            'active' => $active($query),
            'open' => $active($query)->whereNull('advance_notice_requested_at'),
            'notice_requested' => $active($query)->whereNotNull('advance_notice_requested_at')->whereNull('pull_out_completed_at')->whereNull('supplier_retrieved_on'),
            'pull_out' => $active($query)->whereNotNull('pull_out_completed_at')->whereNull('supplier_retrieved_on'),
            'retrieved' => $active($query)->whereNotNull('supplier_retrieved_on'),
            'received' => $query->whereNull('withdrawn_at')->whereNotNull('received_on'),
            'withdrawn' => $query->whereNotNull('withdrawn_at'),
            default => null,
        };
    }

    /** @param  Builder<ReplacementRequest>  $query */
    private function searchScope(Builder $query, string $search): void
    {
        $term = trim($search);

        if ($term === '') {
            return;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $query->whereIn('purchase_order_id', function ($sub) use ($like) {
            $sub->select('purchase_orders.id')->from('purchase_orders')
                ->leftJoin('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
                ->where(fn ($q) => $q->where('purchase_orders.po_number', 'like', $like)->orWhere('suppliers.name', 'like', $like));
        });
    }
}
