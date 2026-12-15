<?php

namespace App\Repositories;

use App\Contracts\ReplacementRequestRepositoryInterface;
use App\Models\ReplacementRequest;
use Illuminate\Support\Collection;

class ReplacementRequestRepository implements ReplacementRequestRepositoryInterface
{
    public function forPurchaseOrder(int $poId): Collection
    {
        return ReplacementRequest::query()
            ->where('purchase_order_id', $poId)
            ->with([
                'recorder:id,name', 'noticeRequester:id,name', 'pullOutCompleter:id,name', 'withdrawer:id,name',
                'items.deliveryItem.delivery:id,iar_number,status,date_received',
                'items.deliveryItem.poItem:id,description',
                'documents.uploader:id,name',
            ])
            ->orderByDesc('id')
            ->get();
    }

    public function findLocked(int $id): ReplacementRequest
    {
        return ReplacementRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function create(array $attributes): ReplacementRequest
    {
        return ReplacementRequest::query()->create($attributes);
    }

    public function addItem(ReplacementRequest $request, array $attributes): void
    {
        $request->items()->create($attributes);
    }
}
