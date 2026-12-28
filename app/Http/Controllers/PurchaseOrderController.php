<?php

namespace App\Http\Controllers;

use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryProgress;
use App\Enums\DeliveryStatus;
use App\Enums\DvStatus;
use App\Enums\PropertyDecisionStatus;
use App\Enums\PropertyDocumentStatus;
use App\Enums\PurchaseOrderSource;
use App\Enums\PurchaseOrderStatus;
use App\Http\Requests\EscalatePurchaseOrderRequest;
use App\Http\Requests\RecordExtensionRequest;
use App\Http\Requests\ReopenPoAccessRequest;
use App\Http\Requests\SavePurchaseOrderRequest;
use App\Http\Requests\SendBackPurchaseOrderRequest;
use App\Http\Requests\VerifyPurchaseOrderRequest;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DisbursementVoucher;
use App\Models\PaymentReview;
use App\Models\PoExtension;
use App\Models\PoItem;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use App\Models\PurchaseOrder;
use App\Services\DeliveryService;
use App\Services\DisbursementVoucherService;
use App\Services\PaymentReviewService;
use App\Services\PoChecklistService;
use App\Services\PoConsolidatedPdfService;
use App\Services\PoDocumentSectionService;
use App\Services\PoDocumentService;
use App\Services\PoAccessReopenService;
use App\Services\PoExtensionService;
use App\Services\PoHistoryService;
use App\Services\PoReviewService;
use App\Services\PurchaseOrderService;
use App\Services\ReplacementRequestService;
use App\Services\TerminationRequestService;
use App\Support\DeliveryDocumentRule;
use App\Support\DeliveryTotals;
use App\Support\DisplayTime;
use App\Support\Money;
use App\Support\NextStepRule;
use App\Support\PaymentReadinessRule;
use App\Support\PoDocumentChecklist;
use App\Support\PoDocumentRule;
use App\Support\DeliveryRule;
use App\Support\PoTiming;
use App\Models\PoAccessReopen;
use App\Support\PropertyDocumentRule;
use App\Support\ScheduleSplit;
use App\Support\ReplacementRule;
use App\Support\TerminationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderService $service,
        private readonly PoExtensionService $extensions,
        private readonly PoReviewService $reviews,
        private readonly PoHistoryService $history,
        private readonly PoDocumentService $documents,
        private readonly PoConsolidatedPdfService $consolidated,
        private readonly DeliveryService $deliveries,
        private readonly PaymentReviewService $payments,
        private readonly PoChecklistService $checklist,
        private readonly PoDocumentSectionService $sections,
        private readonly DisbursementVoucherService $vouchers,
        private readonly TerminationRequestService $terminations,
        private readonly PoAccessReopenService $reopens,
        private readonly ReplacementRequestService $replacements,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $filters = $this->service->cleanFilters($request->query());
        $paginator = $this->service->paginate($filters);

        // The Admin queue: escalated POs show their remarks. One audit query for the whole page.
        $escalations = $this->history->latestEscalations(
            $paginator->getCollection()
                ->filter(fn (PurchaseOrder $po) => $po->status === PurchaseOrderStatus::Escalated)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
        );

        // Step 6.1: how much of each VERIFIED PO has arrived. Derived from the delivered quantities (two queries for the
        // whole page), never stored; the stored status is not changed.
        $progress = DeliveryTotals::progressFor(
            $paginator->getCollection()
                ->filter(fn (PurchaseOrder $po) => $po->status === PurchaseOrderStatus::Verified)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
        );

        // Step 8.3a: the overdue badge, from the progress above and App\Support\PoTiming (no query). The list query does not select
        // closed_at: the Active view holds open POs only (scope open()), and the Closed view never shows a badge.
        $showTiming = ($filters['view'] ?? 'active') !== 'closed';
        $today = PoTiming::today();

        return Inertia::render('purchase-orders/index', [
            'purchaseOrders' => [
                'data' => $paginator->getCollection()
                    ->map(fn (PurchaseOrder $po) => $this->row(
                        $po,
                        $escalations[$po->id] ?? null,
                        $progress[$po->id] ?? null,
                        $showTiming ? PoTiming::badge(PoTiming::forPurchaseOrder($po, $progress[$po->id] ?? null, $today)) : null,
                    ))
                    ->values(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'prev_page_url' => $paginator->previousPageUrl(),
                'next_page_url' => $paginator->nextPageUrl(),
            ],
            'filters' => $filters,
            'statusOptions' => collect(PurchaseOrderStatus::cases())
                ->map(fn (PurchaseOrderStatus $status) => ['value' => $status->value, 'label' => $status->label()])
                ->values()
                ->all(),
            // A closure: only loaded on the first visit, not on every keystroke (partial reloads skip it).
            'supplierOptions' => fn () => $this->service->supplierOptions(),
            // Number on the "Escalated" tab. A closure too: typing in the search box skips it.
            'escalatedCount' => fn () => $this->reviews->escalatedCount(),
        ]);
    }

    public function show(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('view', $purchaseOrder);

        return Inertia::render('purchase-orders/show', [
            'purchaseOrder' => $this->detail($this->service->detail($purchaseOrder)),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', PurchaseOrder::class);

        return Inertia::render('purchase-orders/create', [
            'supplierOptions' => $this->service->supplierChoices(),
            'dueDateRules' => $this->dueDateRules(),
            'procurementModes' => $this->procurementModes(),
            'maxDateColumns' => ScheduleSplit::maxDateColumns(),
        ]);
    }

    public function store(SavePurchaseOrderRequest $request): RedirectResponse
    {
        $po = $this->service->create($request->validated());

        // Procurement lands on the Documents tab: the next thing to do is to upload the PO Bundle (see NextStepRule).
        $query = $request->user()?->can('po.upload-files') ? ['tab' => 'documents'] : [];

        return $this->saved($po, "Purchase order {$po->po_number} created.", $query);
    }

    public function edit(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('update', $purchaseOrder);

        $po = $this->service->loadForEdit($purchaseOrder);

        return Inertia::render('purchase-orders/edit', [
            'purchaseOrder' => $this->formData($po),
            'supplierOptions' => $this->service->supplierChoices($po->supplier_id),
            'dueDateRules' => $this->dueDateRules(),
            'procurementModes' => $this->procurementModes(),
            'maxDateColumns' => ScheduleSplit::maxDateColumns(),
        ]);
    }

    public function update(SavePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $po = $this->service->update($purchaseOrder, $request->validated());

        return $this->saved($po, "Purchase order {$po->po_number} saved.");
    }

    /**
     * Records an approved extension (step 3.5). The Form Request checks extension.manage (403);
     * the Service checks the PO rules under a row lock (error "form" on the page).
     */
    public function storeExtension(RecordExtensionRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $extension = $this->extensions->recordExtension($purchaseOrder, $request->user(), $request->validated());

        return $this->saved(
            $purchaseOrder,
            "Extension recorded for PO {$purchaseOrder->po_number}. New due date: {$extension->new_due_date->toDateString()}.",
        );
    }

    /**
     * Step 8.3b: the Head of MMS reopens a PO locked after the grace period. The Form Request checks po.reopen (403); the Service
     * checks that the PO is really locked under the row lock (error "form"). Pressed on the Delays page, it goes back there.
     */
    public function reopenAccess(ReopenPoAccessRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $reopen = $this->reopens->reopen($purchaseOrder, $request->user(), $request->validated());
        $message = "PO {$purchaseOrder->po_number} reopened for deliveries until {$reopen->valid_until->toDateString()}.";

        if ($request->validated('return_to') === 'delays') {
            return redirect()->route('exceptions.delays.index')->with('success', $message);
        }

        return $this->saved($purchaseOrder, $message);
    }

    /**
     * Step 3.6: the PO Reviewer verifies an uploaded PO. The Form Request checks po.review (403);
     * the Service checks the PO rules under a row lock (error "form" on the page).
     */
    public function verify(VerifyPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $po = $this->reviews->verify($purchaseOrder, $request->user());

        return $this->saved(
            $po,
            $po->due_date === null
                ? "PO {$po->po_number} verified. It has no due date."
                : "PO {$po->po_number} verified.",
        );
    }

    /** Step 3.6: the PO Reviewer escalates an uploaded PO to the Admin with remarks (po.escalate). */
    public function escalate(EscalatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $po = $this->reviews->escalate($purchaseOrder, $request->user(), $request->validated('reason'), $request->validated('needs') ?? [], $request->validated('papers') ?? []);

        return $this->saved($po, "PO {$po->po_number} sent back to Procurement.");
    }

    /** Step 3.6: the Admin (po.edit) sends a fixed, escalated PO back to the Reviewer with a note. */
    public function sendBack(SendBackPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        $po = $this->reviews->sendBack($purchaseOrder, $request->user(), $request->validated('reason'));

        return $this->saved($po, "PO {$po->po_number} submitted to the PO Reviewer again.");
    }

    /**
     * Small JSON endpoint for the item picker (active items only, at most 10).
     * An empty or missing q returns the first 10 active items, alphabetical, so the
     * dropdown has something to show before the user types.
     * Needs po.create or po.edit (PurchaseOrderPolicy::searchItems).
     */
    public function itemSearch(Request $request): JsonResponse
    {
        Gate::authorize('searchItems', PurchaseOrder::class);

        $q = $request->query('q', '');
        $term = is_string($q) ? mb_substr(trim($q), 0, 100) : '';

        $offset = max(0, min((int) $request->integer('offset'), 100000));

        return response()->json($this->service->searchItems($term, $offset));
    }

    /** One place for the success toast (the flash message shared by HandleInertiaRequests). */
    private function saved(PurchaseOrder $po, string $message, array $query = []): RedirectResponse
    {
        $url = route('purchase-orders.show', $po);

        // ?tab=documents opens that tab of the PO page (a plain query string, read by the page).
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return redirect($url)->with('success', $message);
    }

    /**
     * How the form's live due date preview counts days (same settings as App\Support\DueDate).
     *
     * @return array{term: string, extension: string}
     */
    private function dueDateRules(): array
    {
        return [
            'term' => (string) config('mms.delivery.term_counting'),
            'extension' => (string) config('mms.delivery.extension_counting'),
        ];
    }

    /**
     * The choices of the "Mode of procurement" dropdown (config/mms.php, print.procurement_modes).
     *
     * @return list<string>
     */
    private function procurementModes(): array
    {
        return array_values((array) config('mms.print.procurement_modes', []));
    }

    /**
     * @param  array{reason: string|null, by: string|null, at: string}|null  $escalation
     * @param  array{value: string, label: string, days_late: int}|null  $timing  step 8.3a, from PoTiming::badge()
     * @return array<string, mixed>
     */
    private function row(PurchaseOrder $po, ?array $escalation = null, ?DeliveryProgress $progress = null, ?array $timing = null): array
    {
        return [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier' => $po->supplier->name,
            'status' => ['value' => $po->status->value, 'label' => $po->status->label()],
            // Step 6.1: only a verified PO has one (derived, never stored).
            'progress' => $progress !== null ? ['value' => $progress->value, 'label' => $progress->label()] : null,
            'due_date' => $po->due_date?->toDateString(),
            // Step 8.3a: overdue / past grace badge next to the due date; null = no badge (on time, not verified, fully delivered...).
            'timing' => $timing,
            'po_date' => $po->po_date?->toDateString(),
            'items_count' => (int) $po->items_count,
            // Latest escalation remarks (escalated POs only; null when none were recorded).
            'escalation' => $escalation,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(PurchaseOrder $po): array
    {
        // Money in whole centavos (integers) so totals never drift.
        $totalCents = 0;

        $items = $po->items->map(function (PoItem $item) use (&$totalCents) {
            $lineCents = Money::cents($item->unit_price) * $item->quantity_ordered;
            $totalCents += $lineCents;

            return [
                'id' => $item->id,
                'description' => $item->description,
                'category' => $item->category->name,
                'unit' => $item->unit->name,
                'unit_price' => $item->unit_price,
                'quantity_ordered' => $item->quantity_ordered,
                'line_total' => Money::format($lineCents),
                'in_catalog' => $item->item_id !== null,
                'stock_no' => $item->stock_no,
                'brand' => $item->brand,
                'manufacturer' => $item->manufacturer,
                'country_of_origin' => $item->country_of_origin,
                'specifications' => $item->specifications,
            ];
        })->values();

        // Step 7.1: the "Payment review" button and the open reviews of this PO (only for people who may read reviews).
        $payment = $this->payments->panel($po, request()->user());

        $data = [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier' => $po->supplier->name,
            'supplier_details' => [
                'address' => $po->supplier->address,
                'tin' => $po->supplier->tin,
                'contact_no' => $po->supplier->contact_no,
                'supply_chain_role' => $po->supplier->supply_chain_role,
            ],
            'source' => $po->source === PurchaseOrderSource::BizBox ? 'BizBox' : 'Manual',
            'external_id' => $po->external_id,
            'po_date' => $po->po_date?->toDateString(),
            'emailed_date' => $po->emailed_date?->toDateString(),
            'delivery_term_days' => $po->delivery_term_days,
            'due_date' => $po->due_date?->toDateString(),
            'pr_no' => $po->pr_no,
            'caf_no' => $po->caf_no,
            'mode_of_procurement' => $po->mode_of_procurement,
            'remarks' => $po->remarks,
            'status' => ['value' => $po->status->value, 'label' => $po->status->label()],
            'closed_at' => $po->closed_at ? DisplayTime::format($po->closed_at) : null,
            'items' => $items,
            'total' => Money::format($totalCents),
            'schedules' => $po->schedules->map(fn ($s) => $s->scheduled_date->toDateString())->values(),
            'schedule_split' => $this->splitData($po),
            'extensions' => $po->extensions->map(fn (PoExtension $e) => [
                'id' => $e->id,
                'extra_days' => $e->extra_days,
                'reason' => $e->reason,
                'old_due_date' => $e->old_due_date->toDateString(),
                'new_due_date' => $e->new_due_date->toDateString(),
                'approved_by' => $e->approver?->name,
                'approved_at' => DisplayTime::format($e->approved_at),
            ])->values(),
            'edit' => $this->editInfo($po),
            'extension' => $this->extensionInfo($po),
            // Step 8.3b: the grace-period lock and the reopen (derived, App\Support\DeliveryRule::graceLockReason).
            'access' => $this->accessInfo($po),
            'delay_request' => $this->terminations->delayOffer($po, request()->user()),
            'review' => $this->reviewInfo($po),
            'escalation' => $po->status === PurchaseOrderStatus::Escalated ? $this->history->latestEscalation($po) : null,
            'history' => $this->history->forPurchaseOrder($po),
            'documents' => $this->documentsInfo($po),
            // Step 4.8b: the supplier papers checklist.
            'checklist' => $this->checklist->panel($po, request()->user()),
            // Step 5.2: the Deliveries tab (rows and the Record delivery button).
            'deliveries' => $this->deliveries->panel($po),
            'payment' => $payment,
            // Step 7.3b: the "Payments" tab (every DV of this PO, Finance data, paid / unpaid per delivery). null = the person may not read DVs.
            'dv_payments' => $this->vouchers->poPayments($po, request()->user()),
            // Step 8.1a: the Termination tab (Flow A). null = the person holds no cancel.* permission and the PO has no request: no tab.
            'termination' => $this->terminations->panel($po, request()->user()),
            // Step 8.2a: the Replacements tab (Flow B). null = the person holds no replacement.* permission and the PO has no request: no tab.
            'replacements' => $this->replacements->panel($po, request()->user()),
            // The progress bar at the top of the PO page: how far this PO has got. Facts only; the page works out the steps.
            // The review id follows the payment-review gate; the DV id and number also go to everyone who may read DVs (Messenger, Finance).
            'journey' => $this->journey(
                $po,
                (bool) ($payment['can_view'] ?? false),
                (bool) ($payment['can_view'] ?? false) || (bool) request()->user()?->can('viewAny', DisbursementVoucher::class),
            ),
        ];

        // Step 8.3a: the overdue badge next to the due date. Uses the progress the journey already worked out (no extra query)
        // and the same App\Support\PoTiming as the list, the dashboard and the Delays page.
        $journeyProgress = $data['journey']['progress'] !== null ? DeliveryProgress::tryFrom($data['journey']['progress']) : null;
        $data['timing'] = PoTiming::badge(PoTiming::forPurchaseOrder($po, $journeyProgress));

        // "Your next step" for the person looking at the page, worked out from the arrays above (see App\Support\NextStepRule).
        $data['next_step'] = $this->nextStep($po, $data);

        return $data;
    }

    /**
     * Where the deliveries of this PO stand, for the next step: how many still need files, how many only need "Mark complete", how many
     * have complete documents but no delivered quantity yet (and the id of the first of each, so a single one can be linked).
     * A PO has a handful of deliveries, so one small check per delivery is fine.
     *
     * @return array<string, int|null>
     */
    private function deliveryFacts(PurchaseOrder $po): array
    {
        $facts = [
            'active_deliveries' => 0,
            'deliveries_to_upload' => 0,
            'deliveries_to_complete' => 0,
            'deliveries_awaiting_items' => 0,
            'first_to_upload_id' => null,
            'first_to_complete_id' => null,
            'first_awaiting_items_id' => null,
        ];

        $deliveries = Delivery::query()
            ->where('purchase_order_id', $po->id)
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->orderBy('id')
            ->get();

        $facts['active_deliveries'] = $deliveries->count();

        $withItems = $deliveries->isEmpty() ? [] : DB::table('delivery_items')
            ->whereIn('delivery_id', $deliveries->pluck('id')->all())
            ->where('status', DeliveryItemStatus::Active->value)
            ->distinct()
            ->pluck('delivery_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($deliveries as $delivery) {
            if ($delivery->status === DeliveryStatus::ForUploading) {
                $delivery->setRelation('purchaseOrder', $po);
                $key = DeliveryDocumentRule::missing($delivery) === [] ? 'to_complete' : 'to_upload';
            } elseif ($delivery->status === DeliveryStatus::Complete && ! in_array($delivery->id, $withItems, true)) {
                $key = 'awaiting_items';
            } else {
                continue;
            }

            $facts['deliveries_'.$key]++;
            $facts['first_'.$key.'_id'] ??= $delivery->id;
        }

        return $facts;
    }

    /**
     * Step 8.3b: the grace-period lock of a verified, open PO and the reopen that may be counting now. All DERIVED: nothing here is a
     * column of the PO. `reason` is the sentence the Policy and the Service give when a delivery is refused.
     *
     * @return array{locked: bool, reason: string|null, can_reopen: bool, reopen_days: int, reopened_until: string|null, reopened_by: string|null, reopened_reason: string|null}
     */
    private function accessInfo(PurchaseOrder $po): array
    {
        $applies = PoTiming::appliesTo($po->status, $po->isClosed());
        $locked = $applies && DeliveryRule::graceLockReason($po) !== null;
        $active = $applies ? PoAccessReopen::activeFor($po->id)?->load('reopener') : null;

        return [
            'locked' => $locked,
            'reason' => $locked ? DeliveryRule::GRACE_LOCKED : null,
            'can_reopen' => $locked && (request()->user()?->can('po.reopen') ?? false),
            'reopen_days' => max(1, (int) config('mms.delivery.reopen_days', 7)),
            'reopened_until' => $active?->valid_until->toDateString(),
            'reopened_by' => $active?->reopener?->name,
            'reopened_reason' => $active?->reason,
        ];
    }

    /**
     * What this person should do next on this PO, or null. The facts come from data the page already has (the permission flags of
     * the buttons and the journey), so the banner can never disagree with the buttons. One extra count (deliveries still waiting for
     * their documents) is read only for a verified PO and only for people who handle deliveries.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function nextStep(PurchaseOrder $po, array $data): ?array
    {
        $user = request()->user();

        if ($user === null || $po->isClosed()) {
            return null;
        }

        $handlesDeliveries = $user->canAny(['delivery.upload-docs', 'delivery.encode', 'delivery.update-items']);
        $review = $data['payment']['reviews'][0] ?? null;
        $dv = $data['journey']['dv'] ?? null;

        return NextStepRule::resolve($po->status->value, [
            'po_id' => $po->id,
            'po_number' => $po->po_number,
            'is_uploader' => $user->can('po.upload-files'),
            'is_reviewer' => $user->can('po.review'),
            'can_upload' => (bool) $data['documents']['can_upload'],
            'can_submit' => (bool) $data['documents']['can_submit'],
            'has_documents' => $po->status === PurchaseOrderStatus::Draft && $this->documents->hasActive($po),
            'can_verify' => (bool) $data['review']['can_verify'],
            'can_escalate' => (bool) $data['review']['can_escalate'],
            'can_send_back' => (bool) $data['review']['can_send_back'],
            'return_needs' => $data['escalation']['needs'] ?? [],
            'return_papers' => count($data['escalation']['papers'] ?? []),
            'checklist_left' => $data['checklist']['required_total'] - $data['checklist']['required_marked'],
            'checklist_updated' => $data['checklist']['updated'],
            'not_identified' => count($data['checklist']['not_identified']),
            'papers_gate' => (bool) $data['checklist']['gate'],
            'can_edit' => (bool) $data['edit']['allowed'],
            'progress' => $data['journey']['progress'],
            'can_encode' => $user->can('delivery.encode'),
            'can_upload_delivery_docs' => $user->can('delivery.upload-docs'),
            'can_update_items' => $user->can('delivery.update-items'),
            ...($po->status === PurchaseOrderStatus::Verified && $handlesDeliveries ? $this->deliveryFacts($po) : []),
            'property_pending' => (int) $data['journey']['property']['pending'],
            'can_property' => (bool) $data['journey']['property']['can_open'] && $user->canAny(['equipment.decide', 'par.generate', 'ics.generate']),
            'can_review_payment' => $user->can('dv.review-checklist'),
            'payment_can_start' => (bool) ($data['payment']['can_start'] ?? false),
            // "Payment review" may be pressed on any verified PO; the banner is shown only when a delivery can really be chosen.
            'eligible_deliveries' => $po->status === PurchaseOrderStatus::Verified && $user->can('dv.review-checklist') && ($data['payment']['can_start'] ?? false)
                ? count(array_filter(PaymentReadinessRule::eligibility($po), fn (array $row) => $row['reason'] === null))
                : 0,
            'review_id' => $data['journey']['review']['id'] ?? null,
            'review_ready' => in_array($review['state']['value'] ?? '', ['ready', 'ready_with_override'], true),
            'can_prepare_dv' => $user->can('dv.prepare'),
            'dv_id' => $dv['id'] ?? null,
            'dv_status' => $dv['status'] ?? null,
            'dv_printed' => (bool) ($dv['printed'] ?? false),
            // Step 7.3b: the Finance steps. The same permissions as the buttons on the DV page; the status and DvRule decide the rest.
            'can_handover' => $user->can('dv.forward'),
            'can_receive_dv' => $user->can('finance.receive'),
            'can_disburse_dv' => $user->can('finance.mark-disbursed'),
            'dv_handovers' => (int) ($dv['handovers'] ?? 0),
            'dv_return_reason' => $dv['return_reason'] ?? null,
            // Step 8.1a: Flow A. The stage of the open termination request (TerminationRule::stage(), from the tab data), and who may act.
            'termination_stage' => $data['termination']['open']['stage']['value'] ?? null,
            'termination_has_notice' => (bool) ($data['termination']['open']['has_notice'] ?? false),
            'can_initiate_termination' => TerminationRule::canInitiate($user),
            'can_decide_termination' => TerminationRule::canDecide($user),
            // Step 8.3b: Flow C. The PO is locked after the grace period; po.reopen holders get the reopen step, the others a waiting text.
            // Step 8.3c: not suggested while a reopen is counting (the button stays).
            'can_request_termination' => $data['delay_request'] !== null && empty($data['access']['reopened_until']),
            'access_locked' => (bool) $data['access']['locked'],
            'can_reopen_access' => (bool) $data['access']['can_reopen'],
            // Step 8.2a: Flow B. How many open replacement requests still wait for the advance notice or for its letter, and who may do it.
            'can_notify_replacement' => ReplacementRule::canNotify($user),
            'replacement_needs_notice' => (int) ($data['replacements']['summary']['needs_notice'] ?? 0),
            'replacement_needs_letter' => (int) ($data['replacements']['summary']['needs_letter'] ?? 0),
            // Step 8.2b: the Pull-Out Form, retrieved and received steps.
            'can_pull_out_replacement' => ReplacementRule::canPullOut($user),
            'can_receive_replacement' => ReplacementRule::canReceive($user),
            'replacement_needs_pull_out' => (int) ($data['replacements']['summary']['needs_pull_out'] ?? 0),
            'replacement_needs_retrieved' => (int) ($data['replacements']['summary']['needs_retrieved'] ?? 0),
            'replacement_needs_received' => (int) ($data['replacements']['summary']['needs_received'] ?? 0),
            'replacement_open' => (int) ($data['replacements']['summary']['open'] ?? 0),
        ]);
    }

    /**
     * What the progress bar on the PO page needs, all DERIVED on every request (nothing is stored): the delivery progress of a
     * verified PO, whether a payment review is open, and the latest DV that is not voided with its transmittal. A person who may not
     * read payment reviews still sees which step the PO is at, but gets no review id, DV id or DV number (so no link is drawn).
     *
     * `property` counts the delivered lines (active quantity rows of deliveries that are not voided) and how many of them still wait for
     * an equipment decision or a PAR / Sub-PAR / ICS; it uses PropertyDocumentRule::state(), like the payment review check, so the screens
     * never disagree. `can_open` says whether the person may open the Property documents pages (the sidebar's own gate).
     *
     * Step 7.3b: with several DVs the bar and the banner follow the latest DV that is NOT paid yet (the one that still needs work);
     * when every DV is paid, the latest. `dv` also says whether a handover is recorded, whether Finance received it, and Finance's
     * remark on a returned DV. The DV id and number need `$canSeeDvIds` (payment-review gate OR reading DVs: Messenger and Finance).
     *
     * @return array{progress: string|null, property: array{total: int, pending: int, can_open: bool}, review: array{id: int|null}|null, dv: array{id: int|null, number: string|null, status: string, transmitted: bool, printed: bool, handovers: int, received: bool, return_reason: string|null}|null}
     */
    private function journey(PurchaseOrder $po, bool $canSeeIds, bool $canSeeDvIds): array
    {
        $progress = $po->status === PurchaseOrderStatus::Verified
            ? (DeliveryTotals::progressFor([$po->id])[$po->id] ?? null)
            : null;

        $review = PaymentReview::query()
            ->where('purchase_order_id', $po->id)
            ->where('status', 'open')
            ->latest('id')
            ->first();

        $live = DisbursementVoucher::query()
            ->where('purchase_order_id', $po->id)
            ->where('status', '!=', DvStatus::Voided->value)
            ->orderByDesc('id')
            ->get();
        $dv = $live->first(fn (DisbursementVoucher $v) => $v->status !== DvStatus::PaymentDisbursed) ?? $live->first();
        $withFinance = $dv !== null && in_array($dv->status, [DvStatus::ForFinanceProcessing, DvStatus::ReceivedByFinance, DvStatus::PaymentDisbursed], true);

        $liveDeliveryIds = Delivery::query()
            ->where('purchase_order_id', $po->id)
            ->where('status', '!=', DeliveryStatus::Voided->value)
            ->pluck('id')
            ->all();

        $lines = $liveDeliveryIds === [] ? collect() : DeliveryItem::query()
            ->with('propertyDecisions.documents')
            ->whereIn('delivery_id', $liveDeliveryIds)
            ->where('status', DeliveryItemStatus::Active->value)
            ->get();

        $pending = 0;

        foreach ($lines as $line) {
            /** @var DeliveryItem $line */
            $decision = $line->propertyDecisions->first(fn (PropertyDecision $d) => $d->status === PropertyDecisionStatus::Active);
            $issued = $decision
                ? $decision->documents->filter(fn (PropertyDocument $d) => $d->status === PropertyDocumentStatus::Issued)->pluck('type')->all()
                : [];

            if (PropertyDocumentRule::state($decision, $issued) !== PropertyDocumentRule::STATE_DONE) {
                $pending++;
            }
        }

        return [
            'progress' => $progress?->value,
            'property' => [
                'total' => $lines->count(),
                'pending' => $pending,
                'can_open' => Gate::allows('section.property-documents'),
            ],
            'review' => $review ? ['id' => $canSeeIds ? $review->id : null] : null,
            'dv' => $dv ? [
                'id' => $canSeeDvIds ? $dv->id : null,
                'number' => $canSeeDvIds ? $dv->number() : null,
                'status' => $dv->status->value,
                'transmitted' => $dv->transmittals()->exists(),
                'printed' => $dv->printed_at !== null,
                // Only what belongs to the CURRENT trip to Finance: a DV that came back and was sent again keeps its old handover rows
                // (and a returned or reopened DV keeps received_by_finance_at), so count handovers recorded since the last send, and only
                // while the DV is with Finance.
                'handovers' => $withFinance && $dv->sent_to_finance_at !== null ? $dv->handovers()->where('created_at', '>=', $dv->sent_to_finance_at)->count() : 0,
                'received' => in_array($dv->status, [DvStatus::ReceivedByFinance, DvStatus::PaymentDisbursed], true) && $dv->received_by_finance_at !== null,
                // Only a DV that is returned NOW shows the remark (a reopened draft keeps the column until it is sent again).
                'return_reason' => $dv->status === DvStatus::Returned && $dv->return_reason !== null && $canSeeDvIds ? Str::limit($dv->return_reason, 200) : null,
            ] : null,
        ];
    }

    /**
     * Drives the Documents tab (steps 4.2 and 4.3): the combined PDF, the page index, and the buttons for
     * the people who may use them. Hiding a button is for convenience; the Form Requests and the Policy
     * are the real protection. can_view is the single ORIGINAL file (Admin, MMS Head, and uploaders while
     * the PO is open); everyone with po.view sees the combined PDF (can_view_consolidated).
     * Voided rows are sent only to people who handle or audit the files.
     *
     * @return array{can_upload: bool, can_add_late: bool, can_submit: bool, can_remove: bool, can_reorder: bool, can_view: bool, can_view_consolidated: bool, can_view_delivery_files: bool, can_void: bool, can_replace: bool, can_rebuild: bool, locked_reason: string|null, accept: string, max_mb: string, max_files: int, max_total_mb: int, types: list<array{key: string, label: string}>, checklist: array<string, mixed>, consolidated: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    private function documentsInfo(PurchaseOrder $po): array
    {
        $user = request()->user();
        $rows = $this->documents->rowsFor($po, includeVoid: $user?->canAny(['po.upload-files', 'documents.void', 'documents.view-originals', 'delivery.upload-docs']) ?? false);
        $consolidated = $this->consolidated->info($po);

        return [
            'can_upload' => $user?->can('uploadDocument', $po) ?? false,
            'can_submit' => ($user?->can('submitDocuments', $po) ?? false) && $this->documents->hasActive($po),
            'can_remove' => $user?->can('removeDocument', $po) ?? false,
            'can_reorder' => $user?->can('reorderDocuments', $po) ?? false,
            'can_view' => $user?->can('viewDocument', $po) ?? false,
            'can_view_consolidated' => $user?->can('viewConsolidated', $po) ?? false,
            // Step 5.3: opening one ORIGINAL file of a delivery (Admin and MMS Head, and the people who handle deliveries).
            'can_view_delivery_files' => $user?->canAny(['documents.view-originals', 'delivery.upload-docs', 'delivery.encode']) ?? false,
            'can_void' => $user?->can('voidDocument', $po) ?? false,
            'can_replace' => $user?->can('replaceDocument', $po) ?? false,
            'can_rebuild' => $user?->can('rebuildConsolidated', $po) ?? false,
            // Step 4.8j: after verification files can still be added as late papers, with a reason.
            'can_add_late' => $user?->can('addLateDocument', $po) ?? false,
            'locked_reason' => match (true) {
                $user?->can('addLateDocument', $po) ?? false => 'This PO is verified. You can still add a late paper with a reason. Nothing can be voided or replaced.',
                $user?->can('po.upload-files') ?? false => PoDocumentRule::addBlockReason($po),
                default => null,
            },
            'accept' => collect((array) config('mms.uploads.allowed_extensions'))->map(fn ($ext) => '.'.$ext)->implode(','),
            'max_mb' => PoDocumentService::maxMegabytes(),
            // Step 4.2c: the upload form (types of stage "po", limits) and the checklist indicator (information only).
            'max_files' => (int) config('mms.uploads.max_files_per_request'),
            'max_total_mb' => (int) floor(((int) config('mms.uploads.max_request_kb')) / 1024),
            'types' => PoDocumentChecklist::selectable(),
            'checklist' => PoDocumentChecklist::progress($po),
            'consolidated' => $consolidated,
            'rows' => $rows,
            // Step 4.8d: what is inside each file (page marks), for the Contents list, the editor and the checklist's Go-to buttons.
            'sections' => $this->sections->data($po, $user, $rows, $consolidated),
        ];
    }

    /**
     * Drives the Edit button. The reason is shown only to people who hold po.edit.
     * Hiding the button is for convenience; PurchaseOrderPolicy is the real protection.
     *
     * @return array{allowed: bool, reason: string|null}
     */
    private function editInfo(PurchaseOrder $po): array
    {
        if (! request()->user()?->can('po.edit')) {
            return ['allowed' => false, 'reason' => null];
        }

        $result = Gate::inspect('update', $po);

        return ['allowed' => $result->allowed(), 'reason' => $result->allowed() ? null : $result->message()];
    }

    /**
     * Drives the "Record extension" button (Schedule tab). The reason is shown only to
     * people who hold extension.manage. max_days and counting feed the modal's hints.
     *
     * @return array{allowed: bool, reason: string|null, max_days: int, counting: string}
     */
    private function extensionInfo(PurchaseOrder $po): array
    {
        $info = [
            'allowed' => false,
            'reason' => null,
            'max_days' => (int) config('mms.delivery.extension_max_days'),
            'counting' => (string) config('mms.delivery.extension_counting'),
        ];

        if (! request()->user()?->can('extension.manage')) {
            return $info;
        }

        $result = Gate::inspect('extend', $po);

        return [
            ...$info,
            'allowed' => $result->allowed(),
            'reason' => $result->allowed() ? null : $result->message(),
        ];
    }

    /**
     * Drives the Verify, Escalate and "Send back to Reviewer" buttons (step 3.6). Reasons go only
     * to people who hold the permission, and only while they matter: the review reason while the
     * PO is before verification, the send-back reason while the PO is escalated. Hiding a button is
     * for convenience; PurchaseOrderPolicy and PoReviewRule are the real protection.
     *
     * @return array{can_verify: bool, can_escalate: bool, can_send_back: bool, reason: string|null, send_back_reason: string|null}
     */
    private function reviewInfo(PurchaseOrder $po): array
    {
        $user = request()->user();

        $verify = $user?->can('po.review') ? Gate::inspect('verify', $po) : null;
        $escalate = $user?->can('po.escalate') ? Gate::inspect('escalate', $po) : null;
        $sendBack = $user?->can('po.edit') ? Gate::inspect('sendBack', $po) : null;

        $beforeVerification = in_array(
            $po->status,
            [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Uploaded, PurchaseOrderStatus::Escalated],
            true,
        );

        $reviewReason = null;

        if ($beforeVerification) {
            foreach ([$verify, $escalate] as $result) {
                if ($result !== null && ! $result->allowed() && $result->message()) {
                    $reviewReason = $result->message();

                    break;
                }
            }
        }

        $sendBackReason = $po->status === PurchaseOrderStatus::Escalated && $sendBack !== null && ! $sendBack->allowed()
            ? $sendBack->message()
            : null;

        return [
            'can_verify' => $verify?->allowed() ?? false,
            'can_escalate' => $escalate?->allowed() ?? false,
            'can_send_back' => $sendBack?->allowed() ?? false,
            'reason' => $reviewReason,
            'send_back_reason' => $sendBackReason,
        ];
    }

    /**
     * The quantity of each line per delivery column (step 3.3c), or null when the PO has no split.
     * The quantity maps are keyed by the id of the line (po_items.id). The first column, "within the
     * delivery term", is term_quantities; its heading number is delivery_term_days.
     *
     * @return array{columns: list<array{id: int, date: string, quantities: array<int, int>}>, term_quantities: array<int, int|null>}|null
     */
    private function splitData(PurchaseOrder $po): ?array
    {
        $hasTerm = $po->items->contains(fn (PoItem $item) => $item->term_quantity !== null);
        $hasCells = $po->schedules->contains(fn ($schedule) => $schedule->quantities->isNotEmpty());

        if (! $hasTerm && ! $hasCells) {
            return null;
        }

        return [
            'columns' => $po->schedules->map(fn ($schedule) => [
                'id' => $schedule->id,
                'date' => $schedule->scheduled_date->toDateString(),
                'quantities' => $schedule->quantities
                    ->mapWithKeys(fn ($cell) => [$cell->po_item_id => (int) $cell->quantity])
                    ->all(),
            ])->values()->all(),
            'term_quantities' => $po->items
                ->mapWithKeys(fn (PoItem $item) => [$item->id => $item->term_quantity])
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(PurchaseOrder $po): array
    {
        return [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier_id' => $po->supplier_id,
            'po_date' => $po->po_date?->toDateString(),
            'emailed_date' => $po->emailed_date?->toDateString(),
            'delivery_term_days' => $po->delivery_term_days,
            'pr_no' => $po->pr_no,
            'caf_no' => $po->caf_no,
            'mode_of_procurement' => $po->mode_of_procurement,
            'remarks' => $po->remarks,
            'status_label' => $po->status->label(),
            'items' => $po->items->map(fn (PoItem $item) => [
                'id' => $item->id,
                'item_id' => $item->item_id,
                'item_name' => $item->item?->name,
                'item_status' => $item->item === null ? 'missing' : ($item->item->is_active ? 'ok' : 'inactive'),
                'description' => $item->description,
                'category' => $item->category->name,
                'unit' => $item->unit->name,
                'unit_price' => $item->unit_price,
                'quantity_ordered' => $item->quantity_ordered,
                'stock_no' => $item->stock_no,
                'brand' => $item->brand,
                'manufacturer' => $item->manufacturer,
                'country_of_origin' => $item->country_of_origin,
                'specifications' => $item->specifications,
            ])->values(),
            'schedule_dates' => $po->schedules->map(fn ($s) => $s->scheduled_date->toDateString())->values(),
            'schedule_split' => $this->splitData($po),
            'extension_days' => $po->extensions->pluck('extra_days')->values(),
        ];
    }
}
