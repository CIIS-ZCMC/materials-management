<?php

namespace App\Models;

use App\Enums\PaymentReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A payment review (step 7.1, Part 4 step 1): ONE PO and a chosen set of its deliveries, the supplier checklist the
 * DV Processor marks, and (maybe) the MMS Head's override. Whether it is ready for a DV is derived by
 * App\Support\PaymentReadinessRule, never stored. No DV exists in this step.
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property PaymentReviewStatus $status
 * @property bool $rule_provisional
 * @property int $created_by
 * @property string|null $override_reason
 * @property int|null $override_by
 * @property Carbon|null $override_at
 * @property array<string, array{label: string, subjects: list<int|string>, reason: string|null}>|null $override_snapshot
 * @property array<string, mixed>|null $checklist_snapshot the supplier checklist copied at start (form, revision, items)
 * @property array{matched: bool, exceptions: array<string, string>, by: string|null, at: string}|null $procurement_match step 4.8f
 * @property string|null $void_reason
 * @property int|null $voided_by
 * @property Carbon|null $voided_at
 * @property Carbon|null $created_at
 * @property-read PurchaseOrder $purchaseOrder
 *
 * Not mass-assignable on purpose:
 * - status: changed only through App\Support\StatusTransition::apply()
 * - checklist_snapshot: set only by PaymentReviewService::create()
 * - override_*: set only by PaymentReviewService::recordOverride()
 * - void_*: set only by PaymentReviewService::void()
 * - created_by: set only by PaymentReviewService::create()
 */
#[Fillable(['purchase_order_id', 'rule_provisional'])]
class PaymentReview extends Model
{
    /** Defaults for a new, unsaved model (the database has the same ones). */
    protected $attributes = [
        'status' => 'open',
        'rule_provisional' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentReviewStatus::class,
            'rule_provisional' => 'boolean',
            'override_snapshot' => 'array',
            'checklist_snapshot' => 'array',
            'procurement_match' => 'array',
            'override_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Every delivery of the review, oldest first (a voided or reopened one stays listed so the checks can name it).
     *
     * @return BelongsToMany<Delivery, $this>
     */
    public function deliveries(): BelongsToMany
    {
        return $this->belongsToMany(Delivery::class, 'payment_review_deliveries')
            ->withPivot('active_delivery_id')
            ->withTimestamps()
            ->orderBy('deliveries.id');
    }

    /** @return HasMany<PaymentReviewChecklistItem, $this> */
    public function checklist(): HasMany
    {
        return $this->hasMany(PaymentReviewChecklistItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function overrider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** Readable name for the audit log. Used by App\Support\Audit. */
    public function auditLabel(): string
    {
        $this->loadMissing('purchaseOrder');

        return "Payment review #{$this->id} (PO ".($this->purchaseOrder?->po_number ?? $this->purchase_order_id).')';
    }
}
