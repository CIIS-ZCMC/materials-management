<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Step 8.3b: one reopen of a locked PO by the Head of MMS (permission po.reopen). History: rows are only added.
 * It counts while valid_until is today or later (Asia/Manila "today", App\Support\PoTiming::today()).
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int $reopened_by
 * @property string $reason
 * @property Carbon $reopened_on
 * @property Carbon $valid_until
 * @property bool $rule_provisional
 * @property-read PurchaseOrder $purchaseOrder
 * @property-read User $reopener
 */
#[Fillable(['purchase_order_id', 'reopened_by', 'reason', 'reopened_on', 'valid_until', 'rule_provisional'])]
class PoAccessReopen extends Model
{
    protected function casts(): array
    {
        return [
            'reopened_on' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
            'rule_provisional' => 'boolean',
        ];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reopener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    /** True when a reopen of this PO still counts today. */
    public static function activeFor(int $purchaseOrderId): ?self
    {
        return self::query()
            ->where('purchase_order_id', $purchaseOrderId)
            ->whereDate('valid_until', '>=', \App\Support\PoTiming::today()->toDateString())
            ->orderByDesc('valid_until')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Which of these POs have a reopen that still counts: one query for a whole page.
     *
     * @param  list<int>  $purchaseOrderIds
     * @return list<int>
     */
    public static function activePoIds(array $purchaseOrderIds): array
    {
        if ($purchaseOrderIds === []) {
            return [];
        }

        return self::query()
            ->whereIn('purchase_order_id', $purchaseOrderIds)
            ->whereDate('valid_until', '>=', \App\Support\PoTiming::today()->toDateString())
            ->pluck('purchase_order_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
