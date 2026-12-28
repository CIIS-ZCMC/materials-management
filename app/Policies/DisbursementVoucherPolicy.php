<?php

namespace App\Policies;

use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use App\Models\User;
use App\Support\DvPrintRule;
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
        return $user->hasAnyPermission(['dv.prepare', 'dv.override-incomplete', 'dv.forward', 'finance.receive', 'finance.return', 'finance.mark-disbursed']);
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

    /** Step 7.3a: the Messenger records the handover (D10). */
    public function handover(User $user, DisbursementVoucher $voucher)
    {
        return $this->step($user, 'dv.forward', DvRule::handoverBlockReason($voucher));
    }

    public function receive(User $user, DisbursementVoucher $voucher)
    {
        return $this->step($user, 'finance.receive', DvRule::receiveBlockReason($voucher));
    }

    public function disburse(User $user, DisbursementVoucher $voucher)
    {
        return $this->step($user, 'finance.mark-disbursed', DvRule::disburseBlockReason($voucher));
    }

    public function returnToProcessor(User $user, DisbursementVoucher $voucher)
    {
        return $this->step($user, 'finance.return', DvRule::returnBlockReason($voucher));
    }

    public function reopen(User $user, DisbursementVoucher $voucher)
    {
        return $this->step($user, 'dv.prepare', DvRule::reopenBlockReason($voucher));
    }

    private function step(User $user, string $permission, ?string $reason)
    {
        if (! $user->can($permission)) {
            return false;
        }

        return $reason === null ? true : $this->deny($reason);
    }

    /** Step 7.2b: print or download one DV (also the call that adds it to the day's transmittal). */
    public function print(User $user, DisbursementVoucher $voucher)
    {
        if (! $user->can('dv.prepare')) {
            return false;
        }

        $reason = DvPrintRule::blockReason($voucher);

        return $reason === null ? true : $this->deny($reason);
    }

    /** Step 7.2b: "Send to Finance processing". */
    public function send(User $user, DisbursementVoucher $voucher)
    {
        if (! $user->can('dv.prepare')) {
            return false;
        }

        $reason = DvRule::sendBlockReason($voucher);

        return $reason === null ? true : $this->deny($reason);
    }

    /** Step 7.2b: print a transmittal. Called as Gate::authorize('printTransmittal', DisbursementVoucher::class). */
    public function printTransmittal(User $user): bool
    {
        return $user->can('dv.prepare');
    }

    /** Decision 90: add the signed copy of a transmittal (the DV Processor or the Messenger). Opening it uses viewAny. */
    public function uploadSignedTransmittal(User $user): bool
    {
        return $user->can('dv.prepare') || $user->can('dv.forward');
    }

    private function deny(string $reason)
    {
        return \Illuminate\Auth\Access\Response::deny($reason);
    }
}
