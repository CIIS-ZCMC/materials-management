<?php

namespace App\Http\Controllers;

use App\Models\PropertyDocument;
use App\Services\PropertyPrintService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Print" on a property document (step 6.3): makes the PAR, Sub-PAR or ICS from the stored data.
 * GET /property-documents/documents/{document}/print            opens it in the browser's PDF viewer
 * GET /property-documents/documents/{document}/print?download=1 sends it as a file
 *
 * Nothing is stored (decision 40). Every successful generation writes the audit event property_printed.
 */
class PropertyPrintController extends Controller
{
    public function __construct(private readonly PropertyPrintService $printing) {}

    public function __invoke(Request $request, PropertyDocument $document): Response
    {
        // par.generate (PAR, Sub-PAR) or ics.generate (ICS), and the document must still be issued (PropertyPolicy::print).
        Gate::authorize('print', $document);

        try {
            $result = $this->printing->pdf($document);
        } catch (Throwable $e) {
            report($e);

            abort(500, 'The document could not be printed. Please try again, and tell the System Admin if it keeps happening.');
        }

        Audit::log(
            event: 'property_printed',
            subject: $document,
            description: "Printed {$document->type->label()} {$document->number} (form {$result['form']})",
            extra: [
                'document' => $document->type->label(),
                'document_number' => $document->number,
                'form' => $result['form'],
                'pages' => $result['pages'],
                'paper' => $result['paper'],
                'total_centavos' => $this->printing->totalCentavos($document),
                'warnings' => $result['warnings'],
                'download' => $request->boolean('download'),
            ],
            log: 'property',
        );

        return response($result['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$result['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
