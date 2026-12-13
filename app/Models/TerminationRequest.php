<?php

namespace App\Models;

use App\Enums\TerminationStage;
use App\Support\TerminationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Flow A: one Recommendation to Terminate on a PO (step 8.1a). The stage is derived (stage()), never stored.
 * Auto-discovered policy: App\Policies\TerminationRequestPolicy.
 */
class TerminationRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'requested_on' => 'date',
            'verified_at' => 'datetime',
            'sent_for_approval_at' => 'datetime',
            'decided_on' => 'date',
            'decided_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'legal_requested_at' => 'datetime',
            'notice_received_on' => 'date',
            'finalized_at' => 'datetime',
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

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_for_approval_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    public function legalRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'legal_requested_by');
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    /** Step 8.1b: the Notice of Termination and supporting documents (po_documents with termination_request_id), oldest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(PoDocument::class)->orderBy('id');
    }

    public function stage(): TerminationStage
    {
        return TerminationRule::stage($this);
    }

    public function auditLabel(): string
    {
        return "Termination request #{$this->id}";
    }
}
