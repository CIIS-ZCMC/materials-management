<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateDvRequest;
use App\Http\Requests\UpdateDvRequest;
use App\Http\Requests\VoidDvRequest;
use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use App\Services\DisbursementVoucherService;
use App\Services\DvNumberService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 7.2: generate, show, edit and void a DV, the DV list, the transmittal list and two small JSON helpers. The section gate
 * (section.dv-finance) opens the pages; DisbursementVoucherPolicy and App\Support\DvRule decide each action.
 */
class DisbursementVoucherController extends Controller
{
    public function __construct(
        private readonly DisbursementVoucherService $service,
        private readonly DvNumberService $numbers,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        return Inertia::render('dv-finance/vouchers/index', [
            'vouchers' => $this->service->list($request->only(['search', 'status'])),
            'filters' => ['search' => (string) $request->query('search', ''), 'status' => (string) $request->query('status', '')],
        ]);
    }

    public function transmittals(Request $request): Response
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        return Inertia::render('dv-finance/vouchers/transmittals', [
            'transmittals' => $this->service->transmittals(),
            'mode' => (string) config('mms.dv.transmittal.mode', 'daily_batch'),
            'can_print' => $request->user()->can('dv.prepare'),
        ]);
    }

    /** The "Generate DV" page of a ready payment review. */
    public function create(PaymentReview $paymentReview): Response
    {
        Gate::authorize('generate', [DisbursementVoucher::class, $paymentReview]);

        return Inertia::render('dv-finance/vouchers/create', $this->service->generateForm($paymentReview));
    }

    public function store(GenerateDvRequest $request, PaymentReview $paymentReview): RedirectResponse
    {
        $dv = $this->service->generate($paymentReview, $request->validated(), $request->user());

        return redirect()->route('dv-finance.vouchers.show', $dv)->with('success', "DV {$dv->number()} generated.");
    }

    public function show(Request $request, DisbursementVoucher $voucher): Response
    {
        Gate::authorize('view', $voucher);

        return Inertia::render('dv-finance/vouchers/show', ['voucher' => $this->service->detail($voucher, $request->user())]);
    }

    public function update(UpdateDvRequest $request, DisbursementVoucher $voucher): RedirectResponse
    {
        $changed = $this->service->update($voucher, $request->validated(), $request->user());

        return back()->with('success', $changed ? 'DV saved.' : 'Nothing was changed.');
    }

    public function void(VoidDvRequest $request, DisbursementVoucher $voucher): RedirectResponse
    {
        $this->service->void($voucher, $request->validated('reason'), $request->user());

        return redirect()->route('dv-finance.vouchers.index')->with('success', "DV {$voucher->number()} voided.");
    }

    public function send(Request $request, DisbursementVoucher $voucher): RedirectResponse
    {
        Gate::authorize('send', $voucher);

        $this->service->sendToFinance($voucher, $request->user());

        return back()->with('success', "DV {$voucher->number()} was sent to Finance processing.");
    }

    /** JSON: the suggested deduction rows and amount due for the form. ?gross=1250.50&tax_type=&supply_type=&with_retention=1 */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        $data = $request->validate([
            'gross' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
            'tax_type' => ['required', 'string', 'max:20'],
            'supply_type' => ['required', 'string', 'max:40'],
            'with_retention' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->service->preview(Money::cents($data['gross']), $data['tax_type'], $data['supply_type'], $request->boolean('with_retention')));
    }

    /** JSON: the next DV number of a year (a suggestion; nothing is used up). ?year= */
    public function numberSuggestion(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        $year = $request->query('year');

        return response()->json($this->numbers->suggest(is_numeric($year) ? (int) $year : null));
    }
}
