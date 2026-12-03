<?php

namespace App\Policies;

use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use App\Models\User;
use App\Support\DvRule;

/**
 * Step 7.2. Reading a DV (and the list and the transmittals) needs dv.prepare or dv.override-incomplete. Generating, editing and
 * voiding need dv.prepare AND the rule in App\Support\DvRule allowing it (403 with the reason; the Service checks again under the locks).
 * Messenger and Finance screens come in step 7.3.
 */
class DisbursementVoucherPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['dv.prepare', 'dv.override-incomplete']);
    }

    public function view(User $user, DisbursementVoucher $voucher): bool
    {
        return $this->viewAny($user);
    }

    public function generate(User $user, PaymentReview $review)
    {
        if (! $user->can('dv.prepare')) {
            return false;
        }

        $reason = DvRule::generateBlockReason($review);

        return $reason === null ? true : $this->deny($reason);
    }

    public function update(User $user, DisbursementVoucher $voucher)
    {
        if (! $user->can('dv.prepare')) {
            return false;
        }

        $reason = DvRule::editBlockReason($voucher);

        return $reason === null ? true : $this->deny($reason);
    }

    public function void(User $user, DisbursementVoucher $voucher)
    {
        if (! $user->can('dv.prepare')) {
            return false;
        }

        $reason = DvRule::voidBlockReason($voucher);

        return $reason === null ? true : $this->deny($reason);
    }

    private function deny(string $reason)
    {
        return \Illuminate\Auth\Access\Response::deny($reason);
    }
}
