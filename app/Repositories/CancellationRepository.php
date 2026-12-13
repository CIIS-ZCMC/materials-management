<?php

namespace App\Repositories;

use App\Models\TerminationRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Step 8.1b: rows for the Cancellations page (Flow A). Concrete class (no interface), like DelayRepository.
 *
 * The termination stage is DERIVED (TerminationRule::stage()), so a stage tab is the same rule written as a where on the dates:
 *   open       not finalized, not withdrawn, not disapproved
 *   approval   open, sent for approval, no decision yet
 *   legal      open, approved and sent to Legal
 *   finalized  finalized_at set (the PO is Cancelled or Terminated)
 *   ended      withdrawn or disapproved (the PO went back to Verified)
 * If TerminationRule::stage() ever changes, change stageScope() with it (TerminationLegalTest checks they agree).
 */
class CancellationRepository
{
    public const STAGES = ['open', 'approval', 'legal', 'finalized', 'ended'];

    /** @return LengthAwarePaginator<int, TerminationRequest> */
    public function page(string $stage, string $search, int $perPage, int $page): LengthAwarePaginator
    {
        $query = TerminationRequest::query()
            ->with(['purchaseOrder:id,po_number,supplier_id,status,closed_at', 'purchaseOrder.supplier:id,name'])
            ->orderByDesc('id');

        $this->stageScope($query, $stage);
        $this->searchScope($query, $search);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{all: int, open: int, approval: int, legal: int, finalized: int, ended: int} */
    public function counts(string $search): array
    {
        $counts = ['all' => 0];

        foreach (self::STAGES as $stage) {
            $query = TerminationRequest::query();
            $this->stageScope($query, $stage);
            $this->searchScope($query, $search);
            $counts[$stage] = $query->count();
        }

        $all = TerminationRequest::query();
        $this->searchScope($all, $search);
        $counts['all'] = $all->count();

        return $counts;
    }

    /** @param  Builder<TerminationRequest>  $query */
    public function stageScope(Builder $query, string $stage): void
    {
        $open = fn (Builder $q) => $q->whereNull('finalized_at')->whereNull('withdrawn_at')
            ->where(fn (Builder $d) => $d->whereNull('decision')->orWhere('decision', 'approved'));

        match ($stage) {
            'open' => $open($query),
            'approval' => $open($query)->whereNull('decision')->whereNotNull('sent_for_approval_at'),
            'legal' => $open($query)->where('decision', 'approved')->whereNotNull('legal_requested_at'),
            'finalized' => $query->whereNotNull('finalized_at'),
            'ended' => $query->whereNull('finalized_at')
                ->where(fn (Builder $e) => $e->whereNotNull('withdrawn_at')->orWhere('decision', 'disapproved')),
            default => null,
        };
    }

    /** @param  Builder<TerminationRequest>  $query */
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
