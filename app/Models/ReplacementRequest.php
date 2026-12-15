<?php

namespace App\Models;

use App\Enums\ReplacementStage;
use App\Support\ReplacementRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Flow B: one replacement case on a PO (step 8.2a). The stage is derived (stage()), never stored.
 * Auto-discovered policy: App\Policies\ReplacementRequestPolicy.
 */
class ReplacementRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'supplier_contacted_on' => 'date',
            'advance_notice_requested_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'pull_out_completed_at' => 'datetime',
            'supplier_retrieved_on' => 'date',
            'received_on' => 'date',
            'inspected_on' => 'date',
            'rule_provisional' => 'boolean',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function noticeRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advance_notice_requested_by');
    }

    public function pullOutCompleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pull_out_completed_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    /** @return HasMany<ReplacementItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReplacementItem::class)->orderBy('id');
    }

    /** The Advance Notice Letter (po_documents with replacement_request_id), oldest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(PoDocument::class)->orderBy('id');
    }

    public function stage(): ReplacementStage
    {
        return ReplacementRule::stage($this);
    }

    public function auditLabel(): string
    {
        return "Replacement request #{$this->id}";
    }
}
