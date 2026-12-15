<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompletePullOutRequest;
use App\Http\Requests\RecordReceivedRequest;
use App\Http\Requests\RecordRetrievedRequest;
use App\Http\Requests\RequestReplacementNoticeRequest;
use App\Http\Requests\StoreReplacementRequestRequest;
use App\Http\Requests\UploadReplacementDocumentRequest;
use App\Http\Requests\VoidReplacementDocumentRequest;
use App\Http\Requests\WithdrawReplacementRequestRequest;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\ReplacementRequest;
use App\Services\ReplacementRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Flow B, step 8.2a: the actions of the Replacements tab on the PO page. No page of its own (the Replacements list is 8.2b).
 * Form Requests check the permission (403); the Service checks ReplacementRule under the PO row lock (error "form").
 * The Advance Notice Letter is never merged into the combined PDF, so no rebuild is needed after these actions.
 */
class ReplacementRequestController extends Controller
{
    public function __construct(private readonly ReplacementRequestService $service) {}

    public function store(StoreReplacementRequestRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $this->service->raise($purchaseOrder, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Replacement request recorded. The items are now For replacement. Request the advance notice next.');
    }

    public function requestNotice(RequestReplacementNoticeRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->service->requestNotice($purchaseOrder, $replacementRequest, $request->user());

        return $this->back($purchaseOrder, 'Advance notice requested. Upload the Advance Notice Letter from OMCC when you have it.');
    }

    public function withdraw(WithdrawReplacementRequestRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->service->withdraw($purchaseOrder, $replacementRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Replacement request withdrawn.');
    }

    public function completePullOut(CompletePullOutRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->service->completePullOut($purchaseOrder, $replacementRequest, $request->user());

        return $this->back($purchaseOrder, 'Pull-Out Form completed. Print it, have it signed, then record that the supplier retrieved the item.');
    }

    public function recordRetrieved(RecordRetrievedRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->service->recordRetrieved($purchaseOrder, $replacementRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Recorded: the supplier retrieved the item. Record the replacement when it arrives.');
    }

    public function recordReceived(RecordReceivedRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->service->recordReceived($purchaseOrder, $replacementRequest, $request->user(), $request->validated());

        return $this->back($purchaseOrder, 'Replacement received. The items are now marked as replaced.');
    }

    public function storeDocuments(UploadReplacementDocumentRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);

        $groups = collect((array) $request->validated('groups'))
            ->map(fn (array $group) => ['type' => (string) $group['type'], 'files' => array_values((array) $group['files'])])
            ->values()
            ->all();

        $created = $this->service->uploadDocuments($purchaseOrder, $replacementRequest, $groups, $request->user());
        $count = count($created);
        $types = collect($created)->map(fn (PoDocument $d) => $d->type->label())->unique()->values()->implode(', ');

        return $this->back($purchaseOrder, ($count === 1 ? '1 file was' : "{$count} files were")." added to the replacement request ({$types}).");
    }

    public function voidDocument(VoidReplacementDocumentRequest $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, PoDocument $document): RedirectResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->fileBelongs($replacementRequest, $document);
        $this->service->voidDocument($purchaseOrder, $replacementRequest, $document, (string) $request->validated('reason'), $request->user());

        return $this->back($purchaseOrder, "{$document->original_name} was voided.");
    }

    public function file(PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest, PoDocument $document): StreamedResponse
    {
        $this->belongs($purchaseOrder, $replacementRequest);
        $this->fileBelongs($replacementRequest, $document);
        Gate::authorize('viewDocument', [$replacementRequest, $purchaseOrder]);

        return $this->service->fileResponse($document);
    }

    /** A file of another request (or a PO / delivery / termination file) is "not found". */
    private function fileBelongs(ReplacementRequest $request, PoDocument $document): void
    {
        abort_unless((int) $document->replacement_request_id === (int) $request->id, 404);
    }

    /** A request of another PO is "not found" here (no scoped binding: the PO model has no relation for it). */
    private function belongs(PurchaseOrder $po, ReplacementRequest $request): void
    {
        abort_unless((int) $request->purchase_order_id === (int) $po->id, 404);
    }

    private function back(PurchaseOrder $po, string $message): RedirectResponse
    {
        return redirect(route('purchase-orders.show', $po).'?tab=replacements')->with('success', $message);
    }
}
