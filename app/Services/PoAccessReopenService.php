<?php

namespace App\Services;

use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Models\PoAccessReopen;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Audit;
use App\Support\DeliveryRule;
use App\Support\PoTiming;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 8.3b (Flow C): the Head of MMS reopens a PO whose access closed after the grace period.
 *
 * The PO row is locked first, then DeliveryRule::reopenBlockReason() is checked again (only a locked PO can be reopened), then one
 * row is added to po_access_reopens (valid_until = today + mms.delivery.reopen_days) and the audit line is written, in one transaction.
 * The PO status and due date are never touched. History is kept: a second reopen adds a second row.
 */
class PoAccessReopenService
{
    public function __construct(private readonly PurchaseOrderRepositoryInterface $orders) {}

    /**
     * @param  array<string, mixed>  $data  validated input (reason)
     *
     * @throws ValidationException when the PO is not locked (error key "form")
     */
    public function reopen(PurchaseOrder $purchaseOrder, User $actor, array $data): PoAccessReopen
    {
        return DB::transaction(function () use ($purchaseOrder, $actor, $data) {
            $po = $this->orders->findLocked($purchaseOrder->id);

            if (($reason = DeliveryRule::reopenBlockReason($po)) !== null) {
                throw ValidationException::withMessages(['form' => $reason]);
            }

            $today = PoTiming::today();
            $days = max(1, (int) config('mms.delivery.reopen_days', 7));
            $why = trim((string) $data['reason']);

            $reopen = PoAccessReopen::create([
                'purchase_order_id' => $po->id,
                'reopened_by' => $actor->id,
                'reason' => $why,
                'reopened_on' => $today->toDateString(),
                'valid_until' => $today->copy()->addDays($days)->toDateString(),
                'rule_provisional' => true,
            ]);

            Audit::log(
                'po_access_reopened',
                $po,
                "Reopened PO {$po->auditLabel()} for deliveries until {$reopen->valid_until->toDateString()}",
                new: ['valid_until' => $reopen->valid_until->toDateString()],
                reason: $why,
                log: 'po',
            );

            return $reopen;
        });
    }
}
