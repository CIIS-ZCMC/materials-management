<?php

namespace App\Http\Controllers;

use App\Http\Requests\DecideTerminationRequestRequest;
use App\Http\Requests\SendTerminationForApprovalRequest;
use App\Http\Requests\StoreTerminationRequestRequest;
use App\Http\Requests\VerifyTerminationRequestRequest;
use App\Http\Requests\WithdrawTerminationRequestRequest;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Services\TerminationRequestService;
use Illuminate\Http\RedirectResponse;

/**
 * Flow A, step 8.1a: the actions of the Termination tab on the PO page. No page of its own (the Cancellations list is 8.1b).
 * Form Requests check the permission (403); the Service checks TerminationRule under the PO row lock (error "form").
 */
class TerminationRequestController extends Controller
{
    public function __construct(private readonly TerminationRequestService $service) {}

    public function store(StoreTerminationRequestRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->raise($purchaseOrder, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Recommendation to Terminate recorded. Verify it next.');
    }

    public function verify(VerifyTerminationRequestRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->service->verify($purchaseOrder, $terminationRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Termination request verified. Send it for approval next.');
    }

    public function sendForApproval(SendTerminationForApprovalRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->service->sendForApproval($purchaseOrder, $terminationRequest, $request->user());

        return $this->back($purchaseOrder, "PO {$purchaseOrder->po_number} is now waiting for the approving authority.");
    }

    public function decide(DecideTerminationRequestRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $saved = $this->service->decide($purchaseOrder, $terminationRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, $saved->decision === 'approved'
            ? "Approval recorded. PO {$purchaseOrder->po_number} is now For termination."
            : "Disapproval recorded. PO {$purchaseOrder->po_number} is back to Verified.");
    }

    public function withdraw(WithdrawTerminationRequestRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->service->withdraw($purchaseOrder, $terminationRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Termination request withdrawn.');
    }

    /** A request of another PO is "not found" here (no scoped binding: the PO model has no relation for it). */
    private function belongs(PurchaseOrder $po, TerminationRequest $request): void
    {
        abort_unless((int) $request->purchase_order_id === (int) $po->id, 404);
    }

    private function back(PurchaseOrder $po, string $message): RedirectResponse
    {
        return redirect(route('purchase-orders.show', $po).'?tab=termination')->with('success', $message);
    }
}
