<?php

namespace App\Events;

use App\Models\DisbursementVoucher;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/** Step 7.3a: Finance returned a DV with remarks. Dispatched after the commit. No listener sends an email (decision 9). */
class DvReturned
{
    use Dispatchable;

    public function __construct(public readonly DisbursementVoucher $voucher, public readonly User $actor, public readonly string $reason) {}
}
