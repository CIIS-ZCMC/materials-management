<?php

namespace App\Policies;

use App\Models\PaymentReview;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\PaymentReadinessRule;
use Illuminate\Auth\Access\Response;

/**
 * Step 7.1, existing permissions only (nothing was added):
 *   dv.review-checklist       start a review, mark the supplier checklist, void a review (the DV Processor job)
 *   dv.override-incomplete    record the override (the MMS Head); the Head may also READ every review
 *   Reading                   dv.review-checklist OR dv.override-incomplete. Messenger and Finance may open the DV & Finance
 *                             menu (section.dv-finance) but get 403 on a review: their screens come in step 7.3.
 * Each action is also limited by PaymentReadinessRule (PO verified and open, review open, what can be overridden).
 * Auto-discovered: App\Models\PaymentReview -> App\Policies\PaymentReviewPolicy.
 */
class PaymentReviewPolicy
{
    public const REVIEW = 'dv.review-checklist';

    public const READ_PERMISSIONS = ['dv.review-checklist', 'dv.override-incomplete'];

    public function viewAny(User $actor): bool
    {
        return $actor->hasAnyPermission(self::READ_PERMISSIONS);
    }

    public function view(User $actor, PaymentReview $review): bool
    {
        return $actor->hasAnyPermission(self::READ_PERMISSIONS);
    }

    /** Called as Gate::authorize('create', [PaymentReview::class, $purchaseOrder]). A blocked PO gives a clear 403 message. */
    public function create(User $actor, PurchaseOrder $purchaseOrder): Response
    {
        if (! $actor->can(self::REVIEW)) {
            return Response::deny();
        }

        $reason = PaymentReadinessRule::createBlockReason($purchaseOrder);

        return $reason === null ? Response::allow() : Response::deny($reason);
    }

    public function updateChecklist(User $actor, PaymentReview $review): Response
    {
        if (! $actor->can(self::REVIEW)) {
            return Response::deny();
        }

        $reason = PaymentReadinessRule::checklistBlockReason($review);

        return $reason === null ? Response::allow() : Response::deny($reason);
    }

    public function void(User $actor, PaymentReview $review): Response
    {
        if (! $actor->can(self::REVIEW)) {
            return Response::deny();
        }

        $reason = PaymentReadinessRule::voidBlockReason($review);

        return $reason === null ? Response::allow() : Response::deny($reason);
    }

    /** The MMS Head's override. Only a waivable failure that is not covered yet can be overridden (never a block check). */
    public function override(User $actor, PaymentReview $review): Response
    {
        if (! $actor->can(PaymentReadinessRule::overridePermission())) {
            return Response::deny();
        }

        $reason = PaymentReadinessRule::overrideBlockReason($review, PaymentReadinessRule::evaluate($review));

        return $reason === null ? Response::allow() : Response::deny($reason);
    }
}
