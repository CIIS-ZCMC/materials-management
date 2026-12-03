<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** The IAR Transmittal: a dated list of DVs (step 7.2 holds the data; printing and joining it come in step 7.2b). */
class DvTransmittal extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['transmittal_date' => 'date:Y-m-d'];
    }

    public function vouchers(): BelongsToMany
    {
        return $this->belongsToMany(DisbursementVoucher::class, 'dv_transmittal_items')->withPivot('remarks')->withTimestamps();
    }

    public function auditLabel(): string
    {
        return 'Transmittal '.$this->transmittal_date?->toDateString().' (#'.$this->id.')';
    }
}
