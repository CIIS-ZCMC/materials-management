<?php

namespace App\Support;

use App\Enums\DvStatus;
use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use Illuminate\Support\Facades\DB;

/**
 * The one place the DV rules live (step 7.2, PHASE-7-PLAN D1, D8, D12), like PaymentReadinessRule. Each method returns null when
 * the action is allowed, or a plain sentence saying why not. DisbursementVoucherPolicy and DisbursementVoucherService (again,
 * under the row locks) both use it; DeliveryRule, DeliveryDocumentRule and PaymentReadinessRule use the "active DV" readers.
 *
 *   generate  the review is open and READY (or ready with the override) and has no active DV
 *   edit      only while the DV is a Draft ("Returned" goes back to Draft through the existing move, step 7.3; then it is editable again)
 *   void      only a Draft or a Returned DV (the DvStatus moves); a reason is required
 *   send      (step 7.2b) only a printed Draft DV whose review still passes; printing is DvPrintRule
 *   active    a DV that is not voided
 */
final class DvRule
{
    /** @param  array<string, mixed>|null  $evaluation  from PaymentReadinessRule::evaluate() (worked out here when null) */
    public static function generateBlockReason(PaymentReview $review, ?array $evaluation = null): ?string
    {
        if ($reason = PaymentReadinessRule::openBlockReason($review)) {
            return $reason;
        }

        if ($number = self::activeNumberForReview($review->id)) {
            return "This payment review already has DV {$number}. Void that DV first to generate another.";
        }

        $evaluation ??= PaymentReadinessRule::evaluate($review);

        if (! in_array($evaluation['state'], ['ready', 'ready_with_override'], true)) {
            return 'This payment review is "'.PaymentReadinessRule::stateLabel($evaluation['state']).'", so no DV can be generated yet.';
        }

        return null;
    }

    public static function editBlockReason(DisbursementVoucher $dv): ?string
    {
        if ($dv->status === DvStatus::Voided) {
            return 'This DV was voided and can no longer be changed.';
        }

        if ($dv->status !== DvStatus::Draft) {
            return 'Only a draft DV can be edited. This DV is "'.$dv->status->label().'".';
        }

        return null;
    }

    public static function voidBlockReason(DisbursementVoucher $dv): ?string
    {
        if ($dv->status === DvStatus::Voided) {
            return 'This DV is already voided.';
        }

        if (! StatusTransition::can($dv->status, DvStatus::Voided)) {
            return 'Only a draft or returned DV can be voided. This DV is "'.$dv->status->label().'".';
        }

        return null;
    }

    /**
     * Step 7.2b: "Send to Finance processing". Only a Draft DV that was printed (and not edited since: an edit clears the print) and
     * whose payment review still passes. The Service asks again under the locks.
     *
     * @param  array<string, mixed>|null  $evaluation
     */
    public static function sendBlockReason(DisbursementVoucher $dv, ?array $evaluation = null): ?string
    {
        if ($dv->status === DvStatus::Voided) {
            return 'This DV was voided and can no longer be sent.';
        }

        if ($dv->status !== DvStatus::Draft) {
            return 'Only a draft DV can be sent to Finance processing. This DV is "'.$dv->status->label().'".';
        }

        if ($dv->printed_at === null) {
            return 'Print the DV first. It must be printed (again, after any edit) before it is sent to Finance processing.';
        }

        return DvPrintRule::readinessReason($dv, $evaluation);
    }

    // ---- step 7.3a: handover and the Finance steps (D10, D11) ----------------------------------------------

    /** The handover is only recorded while the package is with the Messenger/Finance. It changes no status. */
    public static function handoverBlockReason(DisbursementVoucher $dv): ?string
    {
        if ($dv->status !== DvStatus::ForFinanceProcessing) {
            return 'A handover is recorded only while the DV is "For Finance Processing". This DV is "'.$dv->status->label().'".';
        }

        return null;
    }

    public static function receiveBlockReason(DisbursementVoucher $dv): ?string
    {
        return $dv->status === DvStatus::ForFinanceProcessing ? null : 'Receipt can be confirmed only for a DV that is "For Finance Processing". This DV is "'.$dv->status->label().'".';
    }

    public static function disburseBlockReason(DisbursementVoucher $dv): ?string
    {
        return $dv->status === DvStatus::ReceivedByFinance ? null : 'Payment can be marked as disbursed only after Finance received the DV. This DV is "'.$dv->status->label().'".';
    }

    public static function returnBlockReason(DisbursementVoucher $dv): ?string
    {
        return $dv->status === DvStatus::ReceivedByFinance ? null : 'Finance can return only a DV it has received. This DV is "'.$dv->status->label().'".';
    }

    /** The DV Processor takes a returned DV back as a draft to fix it. */
    public static function reopenBlockReason(DisbursementVoucher $dv): ?string
    {
        return $dv->status === DvStatus::Returned ? null : 'Only a DV returned by Finance can be reopened as a draft. This DV is "'.$dv->status->label().'".';
    }

    // ---- readers for the other rules --------------------------------------------------------------

    /** The number of the ACTIVE (not voided) DV of a review, or null. */
    public static function activeNumberForReview(int $reviewId): ?string
    {
        $number = DB::table('disbursement_vouchers')
            ->join('dv_numbers', 'dv_numbers.id', '=', 'disbursement_vouchers.dv_number_id')
            ->where('disbursement_vouchers.payment_review_id', $reviewId)
            ->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value)
            ->value('dv_numbers.number');

        return $number === null ? null : (string) $number;
    }

    /** The number of the ACTIVE (not voided) DV that holds a delivery, or null. */
    public static function activeNumberForDelivery(int $deliveryId): ?string
    {
        $number = DB::table('dv_deliveries')
            ->join('disbursement_vouchers', 'disbursement_vouchers.id', '=', 'dv_deliveries.disbursement_voucher_id')
            ->join('dv_numbers', 'dv_numbers.id', '=', 'disbursement_vouchers.dv_number_id')
            ->where('dv_deliveries.delivery_id', $deliveryId)
            ->where('disbursement_vouchers.status', '!=', DvStatus::Voided->value)
            ->value('dv_numbers.number');

        return $number === null ? null : (string) $number;
    }
}
