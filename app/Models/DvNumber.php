<?php

namespace App\Models;

use App\Enums\DvNumberStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One DV number that was handed out. Never deleted; a voided number stays so it is never reused. Written only by DvNumberService. */
class DvNumber extends Model
{
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'status' => DvNumberStatus::class,
            'reserved_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(DvSeries::class, 'dv_series_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function auditLabel(): string
    {
        return (string) $this->number;
    }
}
