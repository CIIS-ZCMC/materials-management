<?php

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Models\User;
use App\Contracts\TerminationRequestRepositoryInterface;
use App\Support\TerminationRule;
use Illuminate\Auth\Access\Response;

/**
 * Flow A (step 8.1a). Permission first, then TerminationRule. Auto-discovered for App\Models\TerminationRequest.
 * cancel.initiate  raise, verify, send for approval, withdraw
 * cancel.finalize  record the approving authority's decision (TerminationRule::canDecide)
 * Reading the request on the PO page needs only po.view (TerminationRequestService::panel()).
 */
class TerminationRequestPolicy
{
    public function create(User $actor, PurchaseOrder $po): Response
    {
        if (! TerminationRule::canInitiate($actor)) {
            return Response::deny();
        }

        $open = app(TerminationRequestRepositoryInterface::class)->openFor($po->id);

        return self::answer(TerminationRule::raiseBlockReason($po, $open));
    }

    public function verify(User $actor, TerminationRequest $request, PurchaseOrder $po): Response
    {
        return TerminationRule::canInitiate($actor) ? self::answer(TerminationRule::verifyBlockReason($request, $po)) : Response::deny();
    }

    public function sendForApproval(User $actor, TerminationRequest $request, PurchaseOrder $po): Response
    {
        return TerminationRule::canInitiate($actor) ? self::answer(TerminationRule::sendBlockReason($request, $po)) : Response::deny();
    }

    public function decide(User $actor, TerminationRequest $request, PurchaseOrder $po): Response
    {
        return TerminationRule::canDecide($actor) ? self::answer(TerminationRule::decideBlockReason($request, $po)) : Response::deny();
    }

    public function withdraw(User $actor, TerminationRequest $request, PurchaseOrder $po): Response
    {
        return TerminationRule::canInitiate($actor) ? self::answer(TerminationRule::withdrawBlockReason($request, $po)) : Response::deny();
    }

    private static function answer(?string $reason): Response
    {
        return $reason === null ? Response::allow() : Response::deny($reason);
    }
}
