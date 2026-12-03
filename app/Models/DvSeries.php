<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One DV counter: a year. next_number is where the next suggestion starts. Written only by DvNumberService. */
class DvSeries extends Model
{
    protected $table = 'dv_series';

    protected function casts(): array
    {
        return ['year' => 'integer', 'next_number' => 'integer'];
    }

    public function numbers(): HasMany
    {
        return $this->hasMany(DvNumber::class, 'dv_series_id');
    }

    public function auditLabel(): string
    {
        return 'DV series '.$this->year;
    }
}
