<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One supplier-document item marked by the reviewer (step 7.1): state ok | missing | na, plus a note.
 * Written only by App\Services\PaymentReviewService::saveChecklist(); never mass-assigned.
 *
 * @property int $id
 * @property int $payment_review_id
 * @property string $item_key
 * @property string $label
 * @property string $state
 * @property string|null $note
 * @property int|null $set_by
 * @property Carbon|null $updated_at
 */
class PaymentReviewChecklistItem extends Model
{
    public const OK = 'ok';

    public const MISSING = 'missing';

    public const NA = 'na';

    public const STATES = [self::OK, self::MISSING, self::NA];

    protected $table = 'payment_review_checklist';

    /** @return BelongsTo<PaymentReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(PaymentReview::class, 'payment_review_id');
    }
}
