<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A signed copy of an IAR Transmittal (decision 90). Written only by DisbursementVoucherService. */
class DvTransmittalFile extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['voucher_ids' => 'array'];
    }

    public function transmittal(): BelongsTo
    {
        return $this->belongsTo(DvTransmittal::class, 'dv_transmittal_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
