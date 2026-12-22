<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One supplier paper of a PO's checklist (step 4.8b). Written only by PoChecklistService.
 * state_source (step 4.8e): 'pages' = the mark came from page marks; null = a person saved it.
 */
class PoChecklistItem extends Model
{
    protected $table = 'po_checklist_items';

    public function finalState(): ?string
    {
        return $this->review_state ?? $this->state;
    }

    public function finalNote(): ?string
    {
        return $this->review_state !== null ? $this->review_note : $this->note;
    }

    /** Who made the mark that counts. */
    public function finalUser(): ?User
    {
        return $this->review_state !== null ? $this->reviewer : $this->setter;
    }

    public function setter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    protected function casts(): array
    {
        return ['set_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }
}
