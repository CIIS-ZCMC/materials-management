<?php

namespace App\Repositories;

use App\Contracts\PropertyRepositoryInterface;
use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryStatus;
use App\Enums\PropertyBand;
use App\Enums\PropertyDecisionStatus;
use App\Enums\PropertyDocumentStatus;
use App\Enums\PropertyDocumentType;
use App\Models\DeliveryItem;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class PropertyRepository implements PropertyRepositoryInterface
{
    public function paginateItems(string $tab, string $search, int $perPage): LengthAwarePaginator
    {
        return $this->query($tab, $search)
            ->with([
                'delivery.purchaseOrder',
                'poItem.unit',
                'poItem.category',
                'propertyDecisions.documents',
            ])
            ->orderByDesc('delivery_items.delivered_on')
            ->orderByDesc('delivery_items.id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function paginateVoidedDocuments(string $search, int $perPage): LengthAwarePaginator
    {
        $query = PropertyDocument::query()
            ->with(['voider:id,name', 'decision.deliveryItem.poItem'])
            ->where('status', PropertyDocumentStatus::Voided->value)
            ->orderByDesc('voided_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('void_reason', 'like', $like));
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function count(string $tab): int
    {
        if ($tab === self::TAB_VOIDED) {
            return PropertyDocument::query()->where('status', PropertyDocumentStatus::Voided->value)->count();
        }

        return $this->query($tab, '')->count();
    }

    public function decisionsFor(int $deliveryItemId): Collection
    {
        return PropertyDecision::query()
            ->with([
                'decider:id,name',
                'voider:id,name',
                'documents' => fn ($q) => $q->orderBy('id'),
                'documents.issuer:id,name',
                'documents.voider:id,name',
            ])
            ->where('delivery_item_id', $deliveryItemId)
            ->orderByDesc('id')
            ->get();
    }

    /** Step 9.1c: how many lines of one delivery are still pending. */
    public function countPendingForDelivery(int $deliveryId): int
    {
        return $this->query(self::TAB_PENDING, '')->where('delivery_items.delivery_id', $deliveryId)->count();
    }

    /** Step 9.1c: the pending lines of one PO with their decisions, newest delivery first (one query plus eager loads). */
    public function pendingForPo(int $purchaseOrderId): Collection
    {
        return $this->query(self::TAB_PENDING, '')
            ->whereHas('delivery', fn ($d) => $d->where('purchase_order_id', $purchaseOrderId))
            ->with('propertyDecisions.documents')
            ->orderByDesc('delivery_items.delivered_on')
            ->orderByDesc('delivery_items.id')
            ->get();
    }

    /** Step 9.1c: which of these POs still have a pending line (one query). */
    public function purchaseOrdersWithPending(array $purchaseOrderIds): array
    {
        return $this->query(self::TAB_PENDING, '')
            ->join('deliveries as d', 'd.id', '=', 'delivery_items.delivery_id')
            ->whereIn('d.purchase_order_id', $purchaseOrderIds)
            ->distinct()
            ->pluck('d.purchase_order_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Step 9.1c: pending lines this person can act on, by what they may do (one query). */
    public function countActionable(bool $decide, bool $par, bool $ics): int
    {
        if (! $decide && ! $par && ! $ics) {
            return 0;
        }

        $missingOf = fn (PropertyBand $band) => function ($decision) use ($band) {
            $this->active(missingDocuments: true)($decision);
            $decision->where('band', $band->value);
        };

        return $this->query(self::TAB_PENDING, '')
            ->where(function (Builder $w) use ($decide, $par, $ics, $missingOf) {
                if ($decide) {
                    $w->orWhereDoesntHave('propertyDecisions', $this->active());
                }

                if ($par) {
                    $w->orWhereHas('propertyDecisions', $missingOf(PropertyBand::Par));
                }

                if ($ics) {
                    $w->orWhereHas('propertyDecisions', $missingOf(PropertyBand::Ics));
                }
            })
            ->count();
    }

    // ---- internals -------------------------------------------------------------------------------

    /** @return Builder<DeliveryItem> */
    private function query(string $tab, string $search): Builder
    {
        $query = DeliveryItem::query();

        match ($tab) {
            self::TAB_DONE => $this->eligible($query)
                ->whereHas('propertyDecisions', $this->active())
                ->whereDoesntHave('propertyDecisions', $this->active(missingDocuments: true)),
            self::TAB_ATTENTION => $query
                ->where(fn (Builder $w) => $w->where('delivery_items.status', '!=', DeliveryItemStatus::Active->value)
                    ->orWhereHas('delivery', fn ($d) => $d->where('status', DeliveryStatus::Voided->value)))
                ->whereHas('propertyDecisions', $this->active()),
            default => $this->eligible($query)->where(
                fn (Builder $w) => $w->whereDoesntHave('propertyDecisions', $this->active())
                    ->orWhereHas('propertyDecisions', $this->active(missingDocuments: true)),
            ),
        };

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn (Builder $w) => $w
                ->whereHas('poItem', fn ($p) => $p->where('description', 'like', $like))
                ->orWhereHas('delivery', fn ($d) => $d->where('iar_number', 'like', $like)
                    ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_number', 'like', $like)))
                ->orWhereHas('propertyDecisions.documents', fn ($doc) => $doc->where('number', 'like', $like)));
        }

        return $query;
    }

    /** An ACTIVE row whose delivery is not voided. */
    private function eligible(Builder $query): Builder
    {
        return $query
            ->where('delivery_items.status', DeliveryItemStatus::Active->value)
            ->whereHas('delivery', fn ($d) => $d->where('status', '!=', DeliveryStatus::Voided->value));
    }

    /**
     * For whereHas / whereDoesntHave on "propertyDecisions": the ACTIVE decision, optionally only when a document the
     * band calls for is still not issued (PAR or Sub-PAR for "par", ICS for "ics").
     */
    private function active(bool $missingDocuments = false): \Closure
    {
        $issued = fn (PropertyDocumentType $type) => fn ($doc) => $doc
            ->where('type', $type->value)
            ->where('status', PropertyDocumentStatus::Issued->value);

        return function ($decision) use ($missingDocuments, $issued) {
            $decision->where('status', PropertyDecisionStatus::Active->value);

            if (! $missingDocuments) {
                return;
            }

            $decision->where(function ($w) use ($issued) {
                $w->where(fn ($x) => $x->where('band', PropertyBand::Par->value)
                    ->where(fn ($y) => $y->whereDoesntHave('documents', $issued(PropertyDocumentType::Par))
                        ->orWhereDoesntHave('documents', $issued(PropertyDocumentType::SubPar))))
                    ->orWhere(fn ($x) => $x->where('band', PropertyBand::Ics->value)
                        ->whereDoesntHave('documents', $issued(PropertyDocumentType::Ics)));
            });
        };
    }
}
