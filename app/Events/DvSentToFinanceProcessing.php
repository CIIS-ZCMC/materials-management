<?php

namespace App\Events;

use App\Models\DisbursementVoucher;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Step 7.2b: a DV was sent to Finance processing. Dispatched after the commit. No listener sends an email yet (decision 9):
 * the pending notice "email the DV files and the transmittal to COA" is the column disbursement_vouchers.coa_email_pending_at.
 */
class DvSentToFinanceProcessing
{
    use Dispatchable;

    public function __construct(public readonly DisbursementVoucher $voucher, public readonly User $actor) {}
}
