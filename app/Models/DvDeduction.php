<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deduction row of a DV (step 7.2). kind: withholding_tax | vat | retention | penalty | other.
 * source: suggested (worked out from dv.tax) | typed. Written only by DisbursementVoucherService.
 *
 * @property int $id
 * @property int $disbursement_voucher_id
 * @property string $kind
 * @property string $label
 * @property int $amount_cents
 * @property string $source
 * @property int|null $rate_bp
 * @property int $sort
 */
class DvDeduction extends Model
{
    public const KINDS = ['withholding_tax', 'vat', 'retention', 'penalty', 'other'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'rate_bp' => 'integer', 'sort' => 'integer'];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(DisbursementVoucher::class, 'disbursement_voucher_id');
    }
}
