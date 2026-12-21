<?php

namespace App\Http\Controllers;

use App\Http\Requests\MarkFoundPapersRequest;
use App\Http\Requests\SavePoDocumentSectionsRequest;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Services\PoDocumentSectionService;
use Illuminate\Http\RedirectResponse;

/**
 * Step 4.8d: "what is inside this file". Marking is information only: it never rebuilds the combined PDF, never changes a
 * checklist mark and never blocks anything. The service decides who may mark (the checklist's rule).
 */
class PoDocumentSectionController extends Controller
{
    public function __construct(private readonly PoDocumentSectionService $sections) {}

    public function save(SavePoDocumentSectionsRequest $request, PurchaseOrder $purchaseOrder, PoDocument $document): RedirectResponse
    {
        // A file of another PO, or a delivery, termination or replacement file, is "not found" here.
        abort_unless($document->purchase_order_id === $purchaseOrder->id, 404);
        abort_unless(PoDocumentSectionService::eligible($document), 404);

        $changed = $this->sections->save($purchaseOrder, $document, (array) $request->validated('pages'), $request->validated('reason'), $request->user());

        return back()->with('success', $changed === 0 ? 'Nothing changed.' : 'Saved what is inside the file.');
    }

    public function markFound(MarkFoundPapersRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $marked = $this->sections->markFound($purchaseOrder, $request->validated('reason'), $request->user());

        return back()->with('success', $marked === 0
            ? 'No unmarked paper was found in the pages. Nothing changed.'
            : ($marked === 1 ? '1 paper was marked OK on the checklist.' : "{$marked} papers were marked OK on the checklist."));
    }
}
