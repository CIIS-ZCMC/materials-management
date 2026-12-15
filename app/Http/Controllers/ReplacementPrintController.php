<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\ReplacementRequest;
use App\Services\ReplacementPrintService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Print Pull-Out Form" on a replacement request (step 8.2b): makes the PROVISIONAL form from the stored data.
 * GET /purchase-orders/{po}/replacements/{request}/pull-out-form            opens it in the browser's PDF viewer
 * GET /purchase-orders/{po}/replacements/{request}/pull-out-form?download=1 sends it as a file
 *
 * replacement.pullout-form is needed and the form must be completed (ReplacementRequestPolicy::printPullOut). Nothing is stored
 * (decision 40). Every successful generation writes the audit event replacement_pull_out_printed on the PO (History tab).
 */
class ReplacementPrintController extends Controller
{
    public function __construct(private readonly ReplacementPrintService $printing) {}

    public function __invoke(Request $request, PurchaseOrder $purchaseOrder, ReplacementRequest $replacementRequest): Response
    {
        abort_unless((int) $replacementRequest->purchase_order_id === (int) $purchaseOrder->id, 404);
        Gate::authorize('printPullOut', [$replacementRequest, $purchaseOrder]);

        try {
            $result = $this->printing->pdf($replacementRequest);
        } catch (Throwable $e) {
            report($e);

            abort(500, 'The Pull-Out Form could not be printed. Please try again, and tell the System Admin if it keeps happening.');
        }

        Audit::log(
            event: 'replacement_pull_out_printed',
            subject: $purchaseOrder,
            description: "Printed the Pull-Out Form of replacement request #{$replacementRequest->id} of PO {$purchaseOrder->po_number}",
            extra: [
                'replacement_request_id' => $replacementRequest->id,
                'items' => $result['items'],
                'pages' => $result['pages'],
                'paper' => $result['paper'],
                'warnings' => $result['warnings'],
                'download' => $request->boolean('download'),
            ],
            log: 'po',
        );

        return response($result['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$result['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
