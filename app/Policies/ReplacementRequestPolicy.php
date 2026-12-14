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

    public function uploadDocuments(User $actor, ReplacementRequest $request, PurchaseOrder $po): Response
    {
        return ReplacementRule::canHandleFiles($actor) ? self::answer(ReplacementRule::uploadBlockReason($request, $po)) : Response::deny();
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
