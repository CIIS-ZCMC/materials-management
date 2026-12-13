<?php

namespace App\Repositories;

use App\Contracts\TerminationRequestRepositoryInterface;
use App\Models\TerminationRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TerminationRequestRepository implements TerminationRequestRepositoryInterface
{
    public function forPurchaseOrder(int $poId): Collection
    {
        return TerminationRequest::query()
            ->where('purchase_order_id', $poId)
            ->with([
                'recorder:id,name', 'verifier:id,name', 'sender:id,name', 'decider:id,name', 'withdrawer:id,name',
                'legalRequester:id,name', 'finalizer:id,name', 'documents.uploader:id,name', // step 8.1b
            ])
            ->orderByDesc('id')
            ->get();
    }

    public function openFor(int $poId): ?TerminationRequest
    {
        return TerminationRequest::query()
            ->where('purchase_order_id', $poId)
            ->tap(fn (Builder $q) => self::whereOpen($q))
            ->orderByDesc('id')
            ->first();
    }

    public function findLocked(int $id): TerminationRequest
    {
        return TerminationRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function create(array $attributes): TerminationRequest
    {
        return TerminationRequest::query()->create($attributes);
    }

    /** Same meaning as TerminationStage::isOpen(), written as SQL. */
    public static function whereOpen(Builder $query): void
    {
        $query->whereNull('withdrawn_at')
            ->whereNull('finalized_at')
            ->where(fn (Builder $q) => $q->whereNull('decision')->orWhere('decision', '!=', 'disapproved'));
    }
}
