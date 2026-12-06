<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 7.3a: one handover of the DV package to Finance (D10). Record only: it changes no status. The optional proof is a file on
 * the private disk; its path is never sent to the browser (the proof route streams it).
 *
 * @property int $id
 * @property int $disbursement_voucher_id
 * @property \Illuminate\Support\Carbon $handed_at
 * @property string $received_by_name
 * @property string|null $remarks
 * @property string|null $proof_kind
 * @property string|null $proof_path
 * @property string|null $proof_name
 * @property string|null $proof_mime
 * @property int|null $proof_size
 * @property int $recorded_by
 */
class DvHandover extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['handed_at' => 'datetime'];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(DisbursementVoucher::class, 'disbursement_voucher_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
