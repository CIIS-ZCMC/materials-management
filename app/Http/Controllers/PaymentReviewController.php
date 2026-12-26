<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordPaymentOverrideRequest;
use App\Http\Requests\SavePaymentReviewChecklistRequest;
use App\Http\Requests\StorePaymentReviewRequest;
use App\Http\Requests\VoidPaymentReviewRequest;
use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use App\Models\PurchaseOrder;
use App\Services\DisbursementVoucherService;
use App\Services\PaymentReviewService;
use App\Support\DvRule;
use App\Support\NextStepRule;
use App\Support\PaymentReadinessRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 7.1: the queue "Ready for DV review", the payment review page and its four actions. The section gate
 * (section.dv-finance) opens the pages; PaymentReviewPolicy and PaymentReadinessRule decide each action. Reading only:
 * no DV, no number and no status change of a PO or delivery.
 */
class PaymentReviewController extends Controller
{
    public function __construct(
        private readonly PaymentReviewService $service,
        private readonly DisbursementVoucherService $vouchers,
    ) {}

    /** The DV & Finance landing page. People without a review permission (Messenger, Finance) see a short note until step 7.3. */
    public function queue(Request $request): Response
    {
        $canRead = Gate::forUser($request->user())->allows('viewAny', PaymentReview::class);

        if (! $canRead) {
            return Inertia::render('dv-finance/index', [
                'can_read' => false,
                'tab' => 'ready',
                'counts' => ['ready' => 0, 'open' => 0],
                'rows' => [],
                'page' => ['current_page' => 1, 'last_page' => 1, 'total' => 0, 'from' => null, 'to' => null, 'prev_url' => null, 'next_url' => null],
                'provisional' => PaymentReadinessRule::provisional(),
            ]);
        }

        $tab = $request->query('tab');
        $queue = $this->service->queue(is_string($tab) ? $tab : null);

        return Inertia::render('dv-finance/index', [
            'can_read' => true,
            // Step 9.1c: "Your next step" for the DV Processor.
            'next_step' => $request->user()->can('dv.review-checklist')
                ? NextStepRule::forReviewQueue(['can_review_payment' => true, 'tab' => $queue['tab'], ...$this->service->waitingCounts()])
                : null,
            // Step 7.2: links to the DV list and the transmittals.
            'can_vouchers' => Gate::forUser($request->user())->allows('viewAny', DisbursementVoucher::class),
            ...$queue,
        ]);
    }

    /** Needs ?purchase_order=ID (a review always belongs to a PO). */
    public function create(Request $request): Response
    {
        $po = PurchaseOrder::query()->findOrFail((int) $request->query('purchase_order'));

        Gate::authorize('create', [PaymentReview::class, $po]);

        return Inertia::render('payment-reviews/create', $this->service->startForm($po));
    }

    public function store(StorePaymentReviewRequest $request): RedirectResponse
    {
        $po = PurchaseOrder::query()->findOrFail((int) $request->validated('purchase_order_id'));
        $review = $this->service->create($po, $request->validated('delivery_ids'), $request->user());

        return redirect()->route('payment-reviews.show', $review)->with('success', "Payment review #{$review->id} started for PO {$po->po_number}.");
    }

    public function show(Request $request, PaymentReview $paymentReview): Response
    {
        Gate::authorize('view', $paymentReview);

        return Inertia::render('payment-reviews/show', [
            'review' => $this->service->detail($paymentReview, $request->user()),
            // Step 7.2: the DV made from this review (if any) and whether the user may generate one now.
            'voucher' => $this->vouchers->activeForReview($paymentReview),
            'dv' => [
                'can_generate' => Gate::forUser($request->user())->allows('generate', [DisbursementVoucher::class, $paymentReview]),
                'reason' => $request->user()->can('dv.prepare') ? DvRule::generateBlockReason($paymentReview) : null,
            ],
        ]);
    }

    public function saveChecklist(SavePaymentReviewChecklistRequest $request, PaymentReview $paymentReview): RedirectResponse
    {
        if ($request->has('procurement')) {
            $this->service->saveProcurementMatch($paymentReview, (array) $request->validated('procurement.exceptions', []), $request->user());

            return back()->with('success', 'Papers check saved.');
        }

        $this->service->saveChecklist($paymentReview, $request->validated('items'), $request->user(), $request->validated('reason'));

        return back()->with('success', 'Supplier checklist saved.');
    }

    public function override(RecordPaymentOverrideRequest $request, PaymentReview $paymentReview): RedirectResponse
    {
        $this->service->recordOverride($paymentReview, $request->validated('reason'), $request->user());

        return back()->with('success', 'Override recorded.');
    }

    public function void(VoidPaymentReviewRequest $request, PaymentReview $paymentReview): RedirectResponse
    {
        $this->service->void($paymentReview, $request->validated('reason'), $request->user());

        return redirect()->route('dv-finance.index', ['tab' => 'open'])->with('success', "Payment review #{$paymentReview->id} voided.");
    }
}
