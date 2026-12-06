<?php

namespace App\Http\Controllers;

use App\Models\DisbursementVoucher;
use App\Models\DvTransmittal;
use App\Services\DvPrintService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Print" on a DV and on an IAR Transmittal (step 7.2b). Nothing is stored (decision 40); every successful generation writes an audit
 * event.
 *   GET /dv-finance/vouchers/{voucher}/print          the DV (a draft DV is stamped as printed and joins the day's transmittal)
 *   GET /dv-finance/transmittals/{transmittal}/print  the IAR Transmittal
 * ?download=1 sends a file instead of opening the PDF in the browser.
 */
class DvPrintController extends Controller
{
    public function __construct(private readonly DvPrintService $printing) {}

    public function voucher(Request $request, DisbursementVoucher $voucher): Response
    {
        // dv.prepare and DvPrintRule (not voided; a draft still passes the readiness check) - 403 with the reason.
        Gate::authorize('print', $voucher);

        try {
            $result = $this->printing->voucherPdf($voucher);
        } catch (Throwable $e) {
            report($e);

            abort(500, 'The DV could not be printed. Please try again, and tell the System Admin if it keeps happening.');
        }

        $joined = $this->printing->recordPrint($voucher, $request->user());

        Audit::log(
            event: 'dv_printed',
            subject: $voucher,
            description: "Printed DV {$voucher->number()} (form {$result['form']})",
            extra: [
                'form' => $result['form'],
                'pages' => $result['pages'],
                'paper' => $result['paper'],
                'warnings' => $result['warnings'],
                'download' => $request->boolean('download'),
                'transmittal_id' => $joined['transmittal_id'],
                'joined_transmittal' => $joined['joined'],
                'purchase_order_id' => $voucher->purchase_order_id,
            ],
            log: 'dv',
        );

        return $this->pdf($request, $result);
    }

    public function transmittal(Request $request, DvTransmittal $transmittal): Response
    {
        Gate::authorize('printTransmittal', DisbursementVoucher::class);

        try {
            $result = $this->printing->transmittalPdf($transmittal);
        } catch (Throwable $e) {
            report($e);

            abort(500, 'The transmittal could not be printed. Please try again, and tell the System Admin if it keeps happening.');
        }

        Audit::log(
            event: 'transmittal_printed',
            subject: $transmittal,
            description: 'Printed the IAR transmittal of '.$transmittal->transmittal_date->toDateString()." (form {$result['form']})",
            extra: [
                'form' => $result['form'],
                'pages' => $result['pages'],
                'paper' => $result['paper'],
                'rows' => $result['rows'],
                'warnings' => $result['warnings'],
                'download' => $request->boolean('download'),
            ],
            log: 'dv',
        );

        return $this->pdf($request, $result);
    }

    /** @param  array{pdf: string, filename: string}  $result */
    private function pdf(Request $request, array $result): Response
    {
        return response($result['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$result['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
