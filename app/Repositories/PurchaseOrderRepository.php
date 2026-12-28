<?php

namespace App\Repositories;

use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Enums\PurchaseOrderStatus;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Support\AuditEntry;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * @extends BaseRepository<PurchaseOrder>
 */
class PurchaseOrderRepository extends BaseRepository implements PurchaseOrderRepositoryInterface
{
    public const DEFAULT_SORT = 'due_date';

    public const DEFAULT_DIRECTION = 'asc';

    /**
     * The ONLY sort keys the list accepts (key sent by the page => column or alias).
     * 'supplier' is a special case (sorted by the supplier's name).
     */
    private const SORTABLE = [
        'po_number' => 'po_number',
        'supplier' => 'supplier',
        'status' => 'status',
        'due_date' => 'due_date',
        'po_date' => 'po_date',
        'items' => 'items_count',
    ];

    /** Empty dates always go to the end, in both directions. */
    private const NULLS_LAST = ['due_date', 'po_date'];

    public function __construct(PurchaseOrder $purchaseOrder)
    {
        parent::__construct($purchaseOrder);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, PurchaseOrder>
     */
    public function paginateFiltered(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->model->newQuery()
            ->select([
                'purchase_orders.id',
                'purchase_orders.po_number',
                'purchase_orders.supplier_id',
                'purchase_orders.status',
                'purchase_orders.due_date',
                'purchase_orders.po_date',
            ])
            ->with('supplier:id,name')
            ->withCount('items')
            ->filter(['search' => $filters['search'] ?? '']);

        if (($filters['status'] ?? '') !== '') {
            $query->where('purchase_orders.status', $filters['status']);
        }

        if (($filters['supplier'] ?? '') !== '') {
            $query->where('purchase_orders.supplier_id', (int) $filters['supplier']);
        }

        // Where the PO came from (manual or bizbox). Filtering does not add a selected column.
        if (($filters['source'] ?? '') !== '') {
            $query->where('purchase_orders.source', $filters['source']);
        }

        if (($filters['from'] ?? '') !== '') {
            $query->where('purchase_orders.po_date', '>=', $filters['from']);
        }

        if (($filters['to'] ?? '') !== '') {
            $query->where('purchase_orders.po_date', '<=', $filters['to']);
        }

        if (($filters['view'] ?? 'active') === 'closed') {
            $query->whereNotNull('purchase_orders.closed_at');
        } else {
            $query->open();
        }

        [$sort, $direction] = $this->resolveSort($filters['sort'] ?? null, $filters['direction'] ?? null);
        $this->applySort($query, $sort, $direction);

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function resolveSort(?string $sort, ?string $direction): array
    {
        if ($sort === null || ! array_key_exists($sort, self::SORTABLE)) {
            return [self::DEFAULT_SORT, self::DEFAULT_DIRECTION];
        }

        return [$sort, $direction === 'desc' ? 'desc' : 'asc'];
    }

    /**
     * @return Collection<int, Supplier>
     */
    public function supplierOptions(): Collection
    {
        return Supplier::query()->orderBy('name')->get(['id', 'name', 'is_active']);
    }

    public function loadDetail(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        return $purchaseOrder->load([
            // The supplier fields the printed forms use are shown on the detail page (step 4.5).
            'supplier:id,name,address,tin,contact_no,supply_chain_role',
            'items' => fn ($query) => $query->orderBy('id'),
            'items.category:id,name',
            'items.unit:id,name',
            'schedules.quantities',
            'extensions.approver:id,name',
        ]);
    }

    public function loadForEdit(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        return $purchaseOrder->load([
            'supplier:id,name',
            'items' => fn ($query) => $query->orderBy('id'),
            'items.item:id,name,is_active',
            'items.category:id,name',
            'items.unit:id,name',
            'schedules.quantities',
            'extensions:id,purchase_order_id,extra_days',
        ]);
    }

    public function findLocked(int $id): PurchaseOrder
    {
        return $this->model->newQuery()
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail()
            ->load([
                'supplier:id,name',
                'items' => fn ($query) => $query->orderBy('id'),
                'items.item:id,name',
                'items.category:id,name',
                'items.unit:id,name',
                'schedules',
            ]);
    }

    /**
     * @return Collection<int, Supplier>
     */
    public function supplierChoices(?int $keepSupplierId = null): Collection
    {
        return Supplier::query()
            ->where(function ($query) use ($keepSupplierId) {
                $query->where('is_active', true);

                if ($keepSupplierId !== null) {
                    $query->orWhere('id', $keepSupplierId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);
    }

    /**
     * Active items for the picker, $limit rows from position $offset (fast with thousands of items).
     * Empty term: alphabetical. With a term: names that start with it first (they can use the name
     * index), then names that only contain it. $offset counts through both groups.
     *
     * @return Collection<int, Item>
     */
    public function searchActiveItems(string $term, int $limit = 10, int $offset = 0): Collection
    {
        $base = fn () => Item::query()
            ->where('is_active', true)
            ->with(['category:id,name', 'unit:id,name'])
            ->orderBy('name')
            ->orderBy('id');

        if ($term === '') {
            return $base()->offset($offset)->limit($limit)->get()->values();
        }

        $escaped = addcslashes($term, '%_\\');
        $starts = fn () => $base()->where('name', 'like', $escaped.'%');

        $found = $starts()->offset($offset)->limit($limit)->get();

        if ($found->count() < $limit) {
            $skip = $found->isEmpty() ? max(0, $offset - $starts()->count()) : 0;

            $more = $base()
                ->where('name', 'like', '%'.$escaped.'%')
                ->where('name', 'not like', $escaped.'%')
                ->offset($skip)
                ->limit($limit - $found->count())
                ->get();

            $found = $found->concat($more);
        }

        return $found->values();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Item>
     */
    public function catalogItemsByIds(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return Item::query()
            ->whereIn('id', $ids)
            ->with(['category:id,name', 'unit:id,name'])
            ->get()
            ->keyBy('id');
    }

    /**
     * @return Collection<int, Activity>
     */
    public function history(PurchaseOrder $purchaseOrder, int $limit = 200): Collection
    {
        return Activity::query()
            ->where('subject_type', $purchaseOrder->getMorphClass())
            ->where('subject_id', $purchaseOrder->getKey())
            ->where(function ($query) {
                $query->where('log_name', 'po')->orWhere('event', 'status_changed');
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<int>  $poIds
     * @return Collection<int, Activity>
     */
    public function latestEscalationActivities(array $poIds): Collection
    {
        if ($poIds === []) {
            return collect();
        }

        // Both names: returns made before step 4.8a were logged under the old one.
        $escalated = [PurchaseOrderStatus::Escalated->label(), PurchaseOrderStatus::OLD_ESCALATED_LABEL];

        // One query for the whole page (at most one page of POs). Newest first, so the first
        // matching row per PO is its latest escalation.
        $rows = Activity::query()
            ->where('subject_type', $this->model->getMorphClass())
            ->whereIn('subject_id', $poIds)
            ->where('event', 'status_changed')
            ->orderByDesc('id')
            ->get();

        $found = collect();

        foreach ($rows as $row) {
            $poId = (int) $row->subject_id;

            if ($found->has($poId)) {
                continue;
            }

            if (in_array(AuditEntry::properties($row)['new']['status'] ?? null, $escalated, true)) {
                $found->put($poId, $row);
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, string>
     */
    public function userNames(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return User::query()->whereIn('id', $userIds)->pluck('name', 'id')->all();
    }

    public function countWithStatus(PurchaseOrderStatus $status): int
    {
        return $this->model->newQuery()->where('status', $status->value)->count();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<PurchaseOrder>  $query
     */
    private function applySort($query, string $sort, string $direction): void
    {
        $column = self::SORTABLE[$sort];

        if ($sort === 'supplier') {
            $query->orderBy(
                Supplier::query()->select('name')->whereColumn('suppliers.id', 'purchase_orders.supplier_id'),
                $direction,
            );
        } elseif (in_array($sort, self::NULLS_LAST, true)) {
            // "is null" gives 0 for a date and 1 for none, so dates come first.
            $query->orderByRaw("purchase_orders.{$column} is null")
                ->orderBy("purchase_orders.{$column}", $direction);
        } else {
            $query->orderBy($column === 'items_count' ? $column : "purchase_orders.{$column}", $direction);
        }

        // Stable order for rows with the same value.
        $query->orderBy('purchase_orders.id');
    }
}