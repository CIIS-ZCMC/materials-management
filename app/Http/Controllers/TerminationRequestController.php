<?php

namespace App\Http\Controllers;

use App\Support\TerminationRule;
use App\Http\Requests\RequestTerminationFromDelayRequest;
use App\Http\Requests\DecideTerminationRequestRequest;
use App\Http\Requests\FinalizeTerminationRequestRequest;
use App\Http\Requests\SendTerminationToLegalRequest;
use App\Http\Requests\UploadTerminationDocumentRequest;
use App\Http\Requests\VoidTerminationDocumentRequest;
use App\Http\Requests\SendTerminationForApprovalRequest;
use App\Http\Requests\StoreTerminationRequestRequest;
use App\Http\Requests\VerifyTerminationRequestRequest;
use App\Http\Requests\WithdrawTerminationRequestRequest;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\TerminationRequest;
use App\Services\TerminationRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Flow A, step 8.1a: the actions of the Termination tab on the PO page. No page of its own (the Cancellations list is 8.1b).
 * Form Requests check the permission (403); the Service checks TerminationRule under the PO row lock (error "form").
 * Step 8.1b: send to Legal, upload / void / view the request's files, finalize (Cancelled or Terminated). Termination files
 * are never merged into the combined PDF, so no rebuild is needed after these actions.
 */
class TerminationRequestController extends Controller
{
    public function __construct(private readonly TerminationRequestService $service) {}

    public function store(StoreTerminationRequestRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->raise($purchaseOrder, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Recommendation to Terminate recorded. Verify it next.');
    }

    public function storeFromDelay(RequestTerminationFromDelayRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->raiseFromDelay($purchaseOrder, $request->user(), $request->validated('reason'));

        return $this->back($purchaseOrder, 'Request Notice to Terminate recorded. Verify it next.');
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
        $sent = $this->service->sendForApproval($purchaseOrder, $terminationRequest, $request->user());

        if (TerminationRule::skipsApproval($sent)) {
            return $this->back($purchaseOrder, "PO {$purchaseOrder->po_number} is now For termination (approval skipped by config). Send it to Legal next.");
        }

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

    // ---- step 8.1b ----------------------------------------------------------------------------------

    public function sendToLegal(SendTerminationToLegalRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->service->sendToLegal($purchaseOrder, $terminationRequest, $request->user());

        return $this->back($purchaseOrder, 'Sent to the Legal Office. Upload the Notice of Termination when it arrives.');
    }

    public function storeDocuments(UploadTerminationDocumentRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);

        $groups = collect((array) $request->validated('groups'))
            ->map(fn (array $group) => ['type' => (string) $group['type'], 'files' => array_values((array) $group['files'])])
            ->values()
            ->all();

        $created = $this->service->uploadDocuments($purchaseOrder, $terminationRequest, $groups, $request->user());
        $count = count($created);
        $types = collect($created)->map(fn (PoDocument $d) => $d->type->label())->unique()->values()->implode(', ');

        return $this->back($purchaseOrder, ($count === 1 ? '1 file was' : "{$count} files were")." added to the termination request ({$types}).");
    }

    public function voidDocument(VoidTerminationDocumentRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, PoDocument $document): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->fileBelongs($terminationRequest, $document);
        $this->service->voidDocument($purchaseOrder, $terminationRequest, $document, (string) $request->validated('reason'), $request->user());

        return $this->back($purchaseOrder, "{$document->original_name} was voided.");
    }

    public function file(PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest, PoDocument $document): StreamedResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $this->fileBelongs($terminationRequest, $document);
        Gate::authorize('viewDocument', [$terminationRequest, $purchaseOrder]);

        return $this->service->fileResponse($document);
    }

    public function finalize(FinalizeTerminationRequestRequest $request, PurchaseOrder $purchaseOrder, TerminationRequest $terminationRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $terminationRequest);
        $saved = $this->service->finalize($purchaseOrder, $terminationRequest, $request->user(), $request->validated());
        $po = $purchaseOrder->fresh();
        $label = $saved->outcome === 'cancelled' ? 'Cancelled' : 'Terminated';

        return $this->back($purchaseOrder, "PO {$purchaseOrder->po_number} is now {$label}."
            .($po?->isClosed() ? ' It is closed (nothing left to pay).' : ' It stays open until the deliveries already received are paid.'));
    }

    /** A file of another request (or a PO / delivery file) is "not found". */
    private function fileBelongs(TerminationRequest $request, PoDocument $document): void
    {
        abort_unless((int) $document->termination_request_id === (int) $request->id, 404);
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
