<?php

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\ReplacementRequest;
use App\Models\User;
use App\Support\ReplacementRule;
use Illuminate\Auth\Access\Response;

/**
 * Flow B (step 8.2a). Permission first, then ReplacementRule. Auto-discovered for App\Models\ReplacementRequest.
 * replacement.initiate  create a request, select lines, withdraw
 * replacement.notify    request the advance notice, upload / void the Advance Notice Letter
 * Reading the request on the PO page needs only po.view (ReplacementRequestService::panel()).
 */
class ReplacementRequestPolicy
{
    public function create(User $actor, PurchaseOrder $po): Response
    {
        return ReplacementRule::canInitiate($actor) ? self::answer(ReplacementRule::raiseBlockReason($po)) : Response::deny();
    }

    public function requestNotice(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canNotify($actor) ? self::answer(ReplacementRule::noticeBlockReason($request, $po)) : Response::deny();
    }

    public function withdraw(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canInitiate($actor) ? self::answer(ReplacementRule::withdrawBlockReason($request, $po)) : Response::deny();
    }

    /** The letter (replacement.notify) or the signed Pull-Out copy (replacement.pullout-form); the Service checks the type against the rule. */
    public function uploadDocuments(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        if (! ReplacementRule::canHandleFiles($actor)) {
            return Response::deny();
        }

        $types = array_values(array_filter(
            [ReplacementRule::LETTER, ReplacementRule::PULL_OUT_COPY],
            fn (string $type) => ReplacementRule::canUploadType($actor, $type) && ReplacementRule::uploadBlockReason($request, $po, [$type]) === null,
        ));

        return $types !== [] ? Response::allow() : self::answer(ReplacementRule::uploadBlockReason($request, $po));
    }

    /** Step 8.2b: complete the Pull-Out Form (replacement.pullout-form). */
    public function completePullOut(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canPullOut($actor) ? self::answer(ReplacementRule::pullOutBlockReason($request, $po)) : Response::deny();
    }

    /** Step 8.2b: print the Pull-Out Form (replacement.pullout-form), once it is completed. */
    public function printPullOut(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canPullOut($actor) ? self::answer(ReplacementRule::printBlockReason($request, $po)) : Response::deny();
    }

    /** Step 8.2b: the supplier retrieved the item (replacement.receive). */
    public function recordRetrieved(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canReceive($actor) ? self::answer(ReplacementRule::retrievedBlockReason($request, $po)) : Response::deny();
    }

    /** Step 8.2b: the replacement was received (replacement.receive). */
    public function recordReceived(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canReceive($actor) ? self::answer(ReplacementRule::receivedBlockReason($request, $po)) : Response::deny();
    }

    public function voidDocument(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canHandleFiles($actor) ? self::answer(ReplacementRule::voidDocumentBlockReason($request, $po)) : Response::deny();
    }

    /** Opening the letter: replacement.initiate, replacement.notify or documents.view-originals, at any stage. */
    public function viewDocument(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canViewFiles($actor) && (int) $request->purchase_order_id === (int) $po->id ? Response::allow() : Response::deny();
    }

    private static function answer(?string $reason): Response
    {
        return $reason === null ? Response::allow() : Response::deny($reason);
    }
}
