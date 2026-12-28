<?php

namespace App\Http\Controllers;

use App\Enums\DvStatus;
use App\Http\Requests\GenerateDvRequest;
use App\Http\Requests\UpdateDvRequest;
use App\Http\Requests\VoidDvRequest;
use App\Models\DisbursementVoucher;
use App\Models\DvTransmittal;
use App\Models\DvTransmittalFile;
use App\Models\PaymentReview;
use App\Models\User;
use App\Services\DisbursementVoucherService;
use App\Services\DvNumberService;
use App\Support\Money;
use App\Support\NextStepRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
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

    /**
     * The "DV and Finance" menu item (/dv-finance). Whoever may read payment reviews (PaymentReviewPolicy::viewAny: DV Processor, MMS Head) keeps the review queue of step 7.1.
     * Messenger and Finance have no review work, so the old landing page was an empty note for them; they go to the DV list instead
     * (Messenger: DVs that are for Finance processing, i.e. waiting for a handover; Finance: all DVs, to receive, pay or return).
     */
    public function landing(Request $request): mixed
    {
        $user = $request->user();

        // The same gate as PaymentReviewController::queue(), so nobody can reach its "nothing to do here" branch.
        if (Gate::forUser($user)->allows('viewAny', PaymentReview::class)) {
            return app()->call(PaymentReviewController::class.'@queue');
        }

        $onlyMessenger = $user->can('dv.forward') && ! $user->hasAnyPermission(['finance.receive', 'finance.return', 'finance.mark-disbursed']);

        return redirect()->route('dv-finance.vouchers.index', $onlyMessenger ? ['status' => 'for_finance_processing'] : []);
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        return Inertia::render('dv-finance/vouchers/index', [
            'vouchers' => $this->service->list($request->only(['search', 'status'])),
            'filters' => ['search' => (string) $request->query('search', ''), 'status' => (string) $request->query('status', '')],
            // Step 9.1c: "N DVs wait for you".
            'next_step' => $this->listStep($request->user()),
            // Drawn by DvNav: Messenger and Finance have no payment reviews, so the "Payment reviews" tab is hidden for them.
            'can_reviews' => Gate::forUser($request->user())->allows('viewAny', PaymentReview::class),
        ]);
    }

    public function transmittals(Request $request): Response
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        return Inertia::render('dv-finance/vouchers/transmittals', [
            'transmittals' => $this->service->transmittals(),
            'mode' => (string) config('mms.dv.transmittal.mode', 'daily_batch'),
            'can_print' => $request->user()->can('dv.prepare'),
            'can_upload' => $request->user()->can('uploadSignedTransmittal', DisbursementVoucher::class),
            'can_reviews' => Gate::forUser($request->user())->allows('viewAny', PaymentReview::class),
        ]);
    }

    public function uploadSigned(Request $request, DvTransmittal $transmittal): RedirectResponse
    {
        Gate::authorize('uploadSignedTransmittal', DisbursementVoucher::class);

        $data = $request->validate(['file' => ['required', 'file']], ['file.required' => 'Choose the signed copy first.']);

        $this->service->uploadSignedTransmittal($transmittal, $data['file'], $request->user());

        return back()->with('success', 'Signed transmittal uploaded.');
    }

    public function signedFile(DvTransmittalFile $file): \Symfony\Component\HttpFoundation\Response
    {
        Gate::authorize('viewAny', DisbursementVoucher::class);

        return $this->service->signedTransmittalResponse($file);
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

        return Inertia::render('dv-finance/vouchers/show', [
            'voucher' => $this->service->detail($voucher, $request->user()),
            // Step 9.1c: the same DV steps as the PO page, pointing at the cards of this page.
            'next_step' => $this->pageStep($voucher, $request->user()),
        ]);
    }

    private function pageStep(DisbursementVoucher $dv, User $user): ?array
    {
        // Only handovers of the current trip count (a returned and re-sent DV needs a new one), as on the PO page.
        $handovers = $dv->status === DvStatus::ForFinanceProcessing && $dv->sent_to_finance_at !== null
            ? $dv->handovers()->where('created_at', '>=', $dv->sent_to_finance_at)->count()
            : 0;

        return NextStepRule::forDvPage([
            'dv_id' => $dv->id,
            'dv_status' => $dv->status->value,
            'dv_printed' => $dv->printed_at !== null,
            'dv_handovers' => $handovers,
            'dv_return_reason' => $dv->status === DvStatus::Returned ? Str::limit((string) $dv->return_reason, 200) : null,
            ...$this->permissions($user),
        ]);
    }

    private function listStep(User $user): ?array
    {
        $counts = $this->service->countsByStatus();

        return NextStepRule::forDvList([
            'to_pay' => $counts[DvStatus::ReceivedByFinance->value] ?? 0,
            'to_receive' => $counts[DvStatus::ForFinanceProcessing->value] ?? 0,
            'to_handover' => $user->can('dv.forward') ? $this->service->countAwaitingHandover() : 0,
            'to_reopen' => $counts[DvStatus::Returned->value] ?? 0,
            ...$this->permissions($user),
        ]);
    }

    /** @return array<string, bool> */
    private function permissions(User $user): array
    {
        return [
            'can_prepare_dv' => $user->can('dv.prepare'),
            'can_handover' => $user->can('dv.forward'),
            'can_receive_dv' => $user->can('finance.receive'),
            'can_disburse_dv' => $user->can('finance.mark-disbursed'),
        ];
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
