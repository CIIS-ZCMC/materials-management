<?php

namespace App\Models;

use App\Enums\ReplacementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One quantity of one delivered row that must be replaced (step 8.2a). quantity is a decimal with 3 places (a string in PHP).
 * status changes only through App\Support\StatusTransition::apply() (step 8.2b does the move to "replaced").
 * Delivered totals and payment never read this table (R3).
 */
class ReplacementItem extends Model
{
    protected $guarded = ['id'];

    /** Defaults for a new, unsaved model (the database has the same one). */
    protected $attributes = [
        'status' => 'for_replacement',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReplacementStatus::class,
            'quantity' => 'decimal:3',
            'replaced_on' => 'date',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ReplacementRequest::class, 'replacement_request_id');
    }

    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class, 'delivery_item_id');
    }

    public function auditLabel(): string
    {
        return "Replacement item #{$this->id}";
    }
}
