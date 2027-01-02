<?php

namespace App\Http\Controllers;

use App\Contracts\PropertyRepositoryInterface;
use App\Enums\DeliveryItemStatus;
use App\Enums\DeliveryProgress;
use App\Http\Requests\SaveDeliveryRequest;
use App\Http\Requests\VoidDeliveryRequest;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PropertyDecision;
use App\Models\PurchaseOrder;
use App\Policies\DeliveryPolicy;
use App\Services\DeliveryDocumentService;
use App\Services\DeliveryItemService;
use App\Services\DeliveryService;
use App\Services\PoConsolidatedPdfService;
use App\Support\DeliveryTotals;
use App\Support\NextStepRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 5.2: delivery batches (one IAR each). The section gate (routes/web.php) opens the pages;
 * DeliveryPolicy decides each action (delivery.encode + DeliveryRule); DeliveryService does the work.
 * Step 6.1e: on a fully delivered PO the record form gets the flag `fullyDelivered`; DeliveryRule can refuse it (config switch).
 * Step 6.1: the page also carries the delivered-items panel (DeliveryItemService); the update itself is DeliveryItemController.
 */
class DeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryService $service,
        private readonly DeliveryDocumentService $documents,
        private readonly PoConsolidatedPdfService $pdf,
        private readonly DeliveryItemService $items,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Delivery::class);

        $filters = $this->service->cleanFilters($request->query());
        $page = $this->service->paginate($filters);

        return Inertia::render('deliveries/index', [
            'deliveries' => [
                'data' => $page->items(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_url' => $page->previousPageUrl(),
                'next_url' => $page->nextPageUrl(),
            ],
            'filters' => $filters,
        ]);
    }

    /** The form needs the PO (?purchase_order=ID): a delivery always belongs to one. */
    public function create(Request $request): Response|RedirectResponse
    {
        $id = $request->integer('purchase_order');

        if ($id < 1) {
            return redirect('/purchase-orders');
        }

        $po = PurchaseOrder::query()->with('supplier')->findOrFail($id);

        Gate::authorize('create', [Delivery::class, $po]);

        return Inertia::render('deliveries/create', [
            'purchaseOrder' => $this->poSummary($po),
            'options' => $this->service->formOptions(),
            'items' => $this->mayEnterItems($request) ? $this->items->newDeliverySheet($po) : null,
            // Step 6.1e: true when the PO is already fully delivered (derived). The form then shows an amber banner. With the
            // switch off (allow_after_full = false) a Full PO never gets here: the Gate above answered 403.
            'fullyDelivered' => DeliveryTotals::progress($po->id) === DeliveryProgress::Full,
        ]);
    }

    /** JSON for the form: the next free IAR number of a series, for the year of the date received. */
    public function iarSuggestion(Request $request): JsonResponse
    {
        Gate::authorize('suggestIar', Delivery::class);

        return response()->json($this->service->suggestIar(
            (string) $request->query('series', ''),
            (string) $request->query('date', ''),
        ));
    }

    public function store(SaveDeliveryRequest $request): RedirectResponse
    {
        $po = PurchaseOrder::query()->findOrFail($request->integer('purchase_order_id'));

        Gate::authorize('create', [Delivery::class, $po]);

        // The quantities are optional. With them, the delivery and its lines are saved together or not at all.
        $lines = $request->validated('lines', []);
        $all = $request->boolean('all_lines_entered');
        $withItems = $request->isMethod('POST') && ($lines !== [] || $all);

        abort_if($withItems && ! $this->mayEnterItems($request), 403);

        $delivery = DB::transaction(function () use ($po, $request, $lines, $all, $withItems) {
            $delivery = $this->service->create($po, $request->validated());

            if ($withItems) {
                $this->items->record($delivery, $lines, $request->user(), $all, $request->validated('amount_remark'), atRecording: true);
            }

            return $delivery;
        });

        return redirect()
            ->to('/deliveries/'.$delivery->id)
            ->with('success', "Delivery recorded. IAR number {$delivery->iar_number}.");
    }

    /** Quantities on "Record delivery": the switch is on and the person may also update delivered items. */
    private function mayEnterItems(Request $request): bool
    {
        return (bool) config('mms.delivery.items_at_record') && (bool) $request->user()?->can(DeliveryPolicy::UPDATE_ITEMS);
    }

    public function show(Delivery $delivery): Response
    {
        Gate::authorize('view', $delivery);

        $delivery->loadMissing('purchaseOrder');

        $update = Gate::inspect('update', $delivery);
        $void = Gate::inspect('void', $delivery);
        $canEncode = (bool) request()->user()?->can(DeliveryPolicy::ENCODE);
        $documents = $this->documents->panel($delivery, request()->user());

        return Inertia::render('deliveries/show', [
            'delivery' => $this->service->detail($delivery),
            'can' => [
                'edit' => $update->allowed(),
                'void' => $void->allowed(),
                // Only people who could act are told why they cannot.
                'edit_reason' => ! $update->allowed() && $canEncode ? $update->message() : null,
                'void_reason' => ! $void->allowed() && $canEncode ? $void->message() : null,
            ],
            // Step 5.3: the documents panel (checklist, files, and the buttons this person may use).
            'documents' => $documents,
            // "Your next step" for the person looking at this delivery (App\Support\NextStepRule::forDelivery), or null.
            'next_step' => $this->nextStep($delivery, $documents),
            // Step 6.1: every PO line with its running totals, the history of this delivery, and the Update button.
            'items' => $this->items->panel($delivery, request()->user()),
        ]);
    }

    public function edit(Delivery $delivery): Response
    {
        Gate::authorize('update', $delivery);

        $delivery->loadMissing('purchaseOrder.supplier');

        return Inertia::render('deliveries/edit', [
            'delivery' => $this->service->detail($delivery),
            'purchaseOrder' => $this->poSummary($delivery->purchaseOrder),
            'options' => $this->service->formOptions(),
        ]);
    }

    public function update(SaveDeliveryRequest $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $this->service->update($delivery, $request->validated());

        return redirect()
            ->to('/deliveries/'.$delivery->id)
            ->with('success', "Delivery {$delivery->iar_number} saved.");
    }

    public function voidDelivery(VoidDeliveryRequest $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('void', $delivery);

        $this->service->void($delivery, (string) $request->validated('reason'));

        // Step 5.3: the delivery's files were voided with it, so they leave the PO's combined PDF.
        $rebuilt = $this->pdf->rebuild(PurchaseOrder::query()->findOrFail($delivery->purchase_order_id));
        $message = "Delivery voided. IAR number {$delivery->iar_number} stays recorded and cannot be used again.";

        if (! $rebuilt->ok) {
            $message .= ' The delivery was voided, but the PO\'s combined PDF could not be rebuilt ('.rtrim((string) $rebuilt->message, '.').'). Use "Rebuild combined PDF" on the PO to try again.';
        }

        return redirect()
            ->to('/deliveries/'.$delivery->id)
            ->with('success', $message);
    }

    /**
     * @param  array<string, mixed>  $documents  the documents panel (its buttons and checklist are the facts)
     * @return array<string, mixed>|null
     */
    private function nextStep(Delivery $delivery, array $documents): ?array
    {
        $user = request()->user();

        if ($user === null) {
            return null;
        }

        $canProperty = Gate::forUser($user)->allows('viewAny', PropertyDecision::class)
            && $user->canAny(['equipment.decide', 'par.generate', 'ics.generate']);

        return NextStepRule::forDelivery([
            'property_pending' => app(PropertyRepositoryInterface::class)->countPendingForDelivery($delivery->id),
            'can_property' => $canProperty,
            'iar_number' => $delivery->iar_number,
            'status' => $delivery->status->value,
            'can_upload' => (bool) $documents['can_upload'],
            'can_complete' => (bool) $documents['can_complete'],
            'missing' => $documents['checklist']['missing'],
            'can_update_items' => $user->can(DeliveryPolicy::UPDATE_ITEMS),
            'handles_documents' => $user->canAny([DeliveryPolicy::UPLOAD_DOCS, DeliveryPolicy::ENCODE]),
            'has_items' => DeliveryItem::query()->where('delivery_id', $delivery->id)->where('status', DeliveryItemStatus::Active->value)->exists(),
        ]);
    }

    /**
     * @return array{id: int, po_number: string, supplier: string|null, po_date: string|null}
     */
    private function poSummary(PurchaseOrder $po): array
    {
        return [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier' => $po->supplier?->name,
            'po_date' => $po->po_date?->toDateString(),
        ];
    }
}