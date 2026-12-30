<?php

namespace App\Services;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Enums\DvStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\ReplacementStage;
use App\Models\Delivery;
use App\Models\DisbursementVoucher;
use App\Models\PoAccessReopen;
use App\Models\User;
use App\Repositories\DashboardRepository;
use App\Support\DeliveryRule;
use App\Support\DeliveryTotals;
use App\Support\Money;
use App\Support\PoTiming;
use App\Support\PropertyDocumentRule;
use App\Support\RecentWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the dashboard (step 9.1). Everything is DERIVED from the existing tables each time the page loads
 * (decision 1.4: nothing is stored, no scheduler needed, decision 9).
 *
 * Access: the Dashboard page is open to every logged-in user, so THIS class is the gate. A widget the user may not
 * see is returned as null, and its data is never read. Hiding a card in React alone would still send the numbers.
 *
 *   po_status     po.view
 *   transactions  po.view
 *   overdue       delay.view
 *   suppliers     section.suppliers      (suppliers.view or suppliers.manage)
 *   property      section.property-documents
 *   pending_dvs   section.dv-finance (step 7.2b)
 *   dv_status, finance_returns, payment_pipeline   section.dv-finance (step 7.3b). The links to the DV list are drawn only when
 *                 the person may read DVs (can_open), like the overdue list.
 *   payment_age    (decision 91) section.dv-finance: unpaid deliveries near or past the payment limit
 *   termination_queue  (step 8.1b) section.cancellations: open termination requests by stage, oldest first
 *   replacement_queue  (step 8.2b) section.replacements: open replacement requests by stage, oldest first
 *   whats_new     (step 9.1d) po.view for new POs and deliveries, section.cancellations for new termination requests (8.1b), section.dv-finance for returned DVs, section.property-documents
 *                 for new lines to decide; null when the person has none of them. A kind the person may not see is never read.
 *   placeholders  the section of each placeholder in config/dashboard.php
 *
 * PROVISIONAL definitions (listed as open questions in docs/PHASE-9-PLAN.md):
 *   overdue       a VERIFIED, OPEN PO whose stored due date (extensions included) is before today and that is not
 *                 fully delivered. Open question: due date or last scheduled date (CONTEXT.md open questions).
 *   past grace    DeliveryTiming::fromDaysLate(): more days late than mms.delivery.grace_period_days (step 8.3a:
 *                 provisional default 7); while that is null nothing is "past grace". Both through App\Support\PoTiming.
 *   transaction   a delivery (one IAR) that is not voided, counted on its date received.
 *   low-performing supplier   ranked by how many of its verified POs are overdue right now, shown with the share of
 *                 its verified POs; needs dashboard.supplier_min_pos verified POs. Late deliveries of POs that are
 *                 already closed are NOT counted yet.
 */
class DashboardService
{
    public function __construct(private readonly DashboardRepository $repository) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $today = PoTiming::today();

        $showStatus = $user->can('po.view');
        $showOverdue = $user->can('delay.view');
        $showSuppliers = $user->can('section.suppliers');
        $showProperty = $user->can('section.property-documents');
        $showTransactions = $user->can('po.view');
        $showDvs = $user->can('section.dv-finance');
        $showTerminations = $user->can('section.cancellations');
        $showReplacements = $user->can('section.replacements');

        // The verified open POs feed three widgets: read them (and their delivery progress) once, and only when
        // at least one of those widgets is shown.
        $verified = ($showStatus || $showOverdue || $showSuppliers)
            ? $this->verifiedWithProgress()
            : collect();

        $overdueRows = ($showOverdue || $showSuppliers)
            ? $this->overdueRows($verified, $today)
            : collect();

        return [
            'as_of' => $today->format('F j, Y'),
            'po_status' => $showStatus ? $this->poStatus($verified) : null,
            'overdue' => $showOverdue ? $this->overdue($overdueRows, $user->can('po.view')) : null,
            'transactions' => $showTransactions ? $this->transactions($today) : null,
            'suppliers' => $showSuppliers ? $this->suppliers($overdueRows) : null,
            'property' => $showProperty ? $this->property() : null,
            'pending_dvs' => $showDvs ? $this->repository->pendingDvCounts() : null,
            'dv_status' => $showDvs ? $this->dvStatus($user) : null,
            'finance_returns' => $showDvs ? $this->financeReturns($user, $today) : null,
            'payment_pipeline' => $showDvs ? $this->paymentPipeline() : null,
            'payment_age' => $showDvs ? $this->paymentAge($user, $today) : null,
            'payment_age' => $showDvs ? $this->paymentAge($user, $today) : null,
            'termination_queue' => $showTerminations ? $this->terminationQueue($user) : null,
            'replacement_queue' => $showReplacements ? $this->replacementQueue($user) : null,
            'whats_new' => $this->whatsNew($user),
            'placeholders' => $this->placeholders($user),
        ];
    }

    /**
     * @return Collection<int, array{id: int, po_number: string, supplier_id: int, due_date: string|null, progress: DeliveryProgress}>
     */
    private function verifiedWithProgress(): Collection
    {
        $rows = $this->repository->verifiedOpenPos();
        $progress = DeliveryTotals::progressFor($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'po_number' => (string) $row->po_number,
            'supplier_id' => (int) $row->supplier_id,
            'due_date' => $row->due_date,
            'progress' => $progress[(int) $row->id] ?? DeliveryProgress::NotDelivered,
        ]);
    }

    /**
     * Overdue = past the due date and not fully delivered, newest problems (most days late) first.
     * Step 8.3a: the days and the timing come from App\Support\PoTiming, the same function as the PO list badge, the PO page
     * and the Delays page, so the numbers can never disagree.
     *
     * @param  Collection<int, array<string, mixed>>  $verified
     * @return Collection<int, array<string, mixed>>
     */
    private function overdueRows(Collection $verified, Carbon $today): Collection
    {
        $grace = PoTiming::graceDays();

        return $verified
            ->map(fn (array $po) => [...$po, 'timing' => PoTiming::compute($po['due_date'], $po['progress'], $today, $grace)])
            ->filter(fn (array $po) => $po['timing'] !== null && $po['timing']['timing'] !== DeliveryTiming::OnTime)
            ->map(fn (array $po) => [
                ...$po,
                'days_late' => $po['timing']['days_late'],
                'past_grace' => $po['timing']['timing'] === DeliveryTiming::PastGrace,
            ])
            ->sortByDesc('days_late')
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $verified
     * @return array<string, mixed>
     */
    private function poStatus(Collection $verified): array
    {
        $counts = $this->repository->openPoCountsByStatus();

        $statuses = array_map(fn (PurchaseOrderStatus $status) => [
            'value' => $status->value,
            'label' => $status->label(),
            'count' => $counts[$status->value] ?? 0,
        ], PurchaseOrderStatus::cases());

        $progress = array_map(fn (DeliveryProgress $case) => [
            'value' => $case->value,
            'label' => $case->label(),
            'count' => $verified->filter(fn (array $po) => $po['progress'] === $case)->count(),
        ], DeliveryProgress::cases());

        return [
            'statuses' => $statuses,
            'open_total' => array_sum($counts),
            'closed_total' => $this->repository->closedPoCount(),
            'verified_progress' => $progress,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $overdueRows
     * @return array<string, mixed>
     */
    private function overdue(Collection $overdueRows, bool $canOpen): array
    {
        $top = $overdueRows->take((int) config('dashboard.top_rows', 8));
        $names = $this->repository->supplierNames($top->pluck('supplier_id')->unique()->values()->all());
        // Step 8.3b: "Locked" on a row = DeliveryRule::isLocked (past grace and no reopen counting). One query for the shown rows.
        $reopened = PoAccessReopen::activePoIds($top->pluck('id')->map(fn ($id) => (int) $id)->all());

        return [
            'total' => $overdueRows->count(),
            'past_grace' => $overdueRows->where('past_grace', true)->count(),
            'grace_days' => PoTiming::graceDays(),
            'grace_provisional' => (bool) config('mms.delivery.grace_provisional', true),
            'can_open' => $canOpen,
            'rows' => $top->map(fn (array $po) => [
                'id' => $po['id'],
                'po_number' => $po['po_number'],
                'supplier' => $names[$po['supplier_id']] ?? '—',
                'due_date' => $po['due_date'],
                'days_late' => $po['days_late'],
                'past_grace' => $po['past_grace'],
                'locked' => DeliveryRule::isLocked($po['past_grace'], in_array((int) $po['id'], $reopened, true)),
                'progress' => $po['progress']->label(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transactions(Carbon $today): array
    {
        $days = max(1, (int) config('dashboard.transaction_days', 14));
        $from = $today->copy()->subDays($days - 1);
        $perDay = $this->repository->deliveryCountsByDay($from->toDateString(), $today->toDateString());

        $series = [];

        for ($day = $from->copy(); $day->lte($today); $day->addDay()) {
            $key = $day->toDateString();
            $series[] = ['date' => $key, 'label' => $day->format('M j'), 'count' => $perDay[$key] ?? 0];
        }

        return [
            'total' => $this->repository->deliveryCount(),
            'today' => $perDay[$today->toDateString()] ?? 0,
            'days' => $series,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $overdueRows
     * @return array<string, mixed>
     */
    private function suppliers(Collection $overdueRows): array
    {
        $minPos = max(1, (int) config('dashboard.supplier_min_pos', 3));
        $verifiedBySupplier = $this->repository->verifiedPoCountsBySupplier();

        $ranked = $overdueRows
            ->groupBy('supplier_id')
            ->map(fn (Collection $rows, $supplierId) => [
                'supplier_id' => (int) $supplierId,
                'overdue' => $rows->count(),
                'verified' => $verifiedBySupplier[(int) $supplierId] ?? 0,
            ])
            ->filter(fn (array $row) => $row['verified'] >= $minPos)
            ->map(fn (array $row) => [...$row, 'share' => (int) round($row['overdue'] / $row['verified'] * 100)])
            ->sortBy([['overdue', 'desc'], ['share', 'desc'], ['supplier_id', 'asc']])
            ->take((int) config('dashboard.supplier_top', 5))
            ->values();

        $names = $this->repository->supplierNames($ranked->pluck('supplier_id')->all());

        return [
            'min_pos' => $minPos,
            'rows' => $ranked->map(fn (array $row) => [
                'supplier_id' => $row['supplier_id'],
                'name' => $names[$row['supplier_id']] ?? '—',
                'overdue' => $row['overdue'],
                'verified' => $row['verified'],
                'share' => $row['share'],
            ])->all(),
        ];
    }

    /**
     * Step 7.3b, "DV processing status": how many DVs are in each status, in the order of the work. A voided DV is history: not counted.
     *
     * @return array{statuses: list<array{value: string, label: string, count: int}>, active_total: int, can_open: bool}
     */
    private function dvStatus(User $user): array
    {
        $counts = $this->repository->dvCountsByStatus();

        $statuses = array_map(fn (DvStatus $status) => [
            'value' => $status->value,
            'label' => $status->label(),
            'count' => $counts[$status->value] ?? 0,
        ], [DvStatus::Draft, DvStatus::ForFinanceProcessing, DvStatus::ReceivedByFinance, DvStatus::PaymentDisbursed, DvStatus::Returned]);

        return [
            'statuses' => $statuses,
            'active_total' => array_sum(array_column($statuses, 'count')),
            'can_open' => $user->can('viewAny', DisbursementVoucher::class),
        ];
    }

    /**
     * Step 7.3b, "Pending Finance returns": DVs that Finance returned and the DV Processor has not reopened yet, oldest first.
     * Days are whole days in the display timezone, like the overdue list. The remark is cut short here; the DV page has all of it.
     *
     * @return array{total: int, can_open: bool, rows: list<array<string, mixed>>}
     */
    private function financeReturns(User $user, Carbon $today): array
    {
        $timezone = $today->getTimezone()->getName();
        $rows = $this->repository->returnedDvs(max(1, (int) config('dashboard.top_rows', 8)));

        return [
            'total' => $this->repository->returnedDvCount(),
            'can_open' => $user->can('viewAny', DisbursementVoucher::class),
            'rows' => $rows->map(function ($row) use ($today, $timezone) {
                $returned = $row->returned_at ? Carbon::parse($row->returned_at)->setTimezone($timezone) : null;

                return [
                    'id' => (int) $row->id,
                    'number' => (string) $row->number,
                    'po_number' => $row->po_no,
                    'purchase_order_id' => (int) $row->purchase_order_id,
                    'payee' => $row->payee_name,
                    'returned_on' => $returned?->format('M j, Y'),
                    'days_waiting' => $returned ? max(0, intdiv($today->getTimestamp() - $returned->copy()->startOfDay()->getTimestamp(), 86400)) : 0,
                    'reason' => \Illuminate\Support\Str::limit((string) $row->return_reason, 120),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Step 7.3b, "PO and DV summary": the deliveries that need payment, split into no DV yet / on a DV not paid yet / paid (all time),
     * with their amounts. PROVISIONAL like the DV rules it reads (M1 of PHASE-7-PLAN: one DV per delivery set is how payment is tracked).
     *
     * @return array<string, array{count: int, amount: string}>
     */
    private function paymentPipeline(): array
    {
        $pipeline = $this->repository->paymentPipeline();

        return array_map(fn (array $cell) => ['count' => $cell['count'], 'amount' => Money::format($cell['cents'])], $pipeline);
    }

    /**
     * @return array<string, mixed>
     */
    private function property(): array
    {
        return [
            'pending_decision' => $this->repository->propertyPendingDecisionCount(),
            'pending_documents' => $this->repository->propertyPendingDocumentCount(),
            'provisional' => PropertyDocumentRule::isProvisional(),
        ];
    }

    /**
     * Step 8.1b: the termination requests that are still open (Flow A), oldest first. Counts by what needs doing: waiting for the
     * approving authority, approved and still to send to Legal, with Legal (waiting for the Notice of Termination).
     *
     * @return array{total: int, approval: int, to_legal: int, with_legal: int, can_open: bool, rows: list<array<string, mixed>>}
     */
    private function terminationQueue(User $user): array
    {
        $counts = $this->repository->terminationQueueCounts();
        $canOpen = $user->can('po.view');
        $rows = $counts['total'] === 0 ? collect() : $this->repository->terminationQueueRows((int) config('dashboard.top_rows', 8));

        return [
            ...$counts,
            'can_open' => $canOpen,
            'rows' => $rows->map(function ($row) {
                [$stage, $label] = match (true) {
                    $row->decision === 'approved' && $row->legal_requested_at !== null => ['with_legal', 'With Legal'],
                    $row->decision === 'approved' => ['approved', 'Approved, send to Legal'],
                    $row->sent_for_approval_at !== null => ['for_approval', 'Waiting for approval'],
                    default => ['preparing', 'Being prepared'],
                };

                return [
                    'id' => (int) $row->id,
                    'po_id' => (int) $row->purchase_order_id,
                    'po_number' => (string) $row->po_number,
                    'supplier' => $row->supplier ?? '—',
                    'stage' => $stage,
                    'stage_label' => $label,
                    'requested_on' => $row->requested_on !== null ? substr((string) $row->requested_on, 0, 10) : null,
                ];
            })->all(),
        ];
    }

    /**
     * Step 8.2b: the replacement requests that are still open (Flow B), oldest first, counted by the stage they wait at.
     *
     * @return array{total: int, open: int, notice_requested: int, pull_out: int, retrieved: int, can_open: bool, rows: list<array<string, mixed>>}
     */
    private function replacementQueue(User $user): array
    {
        $counts = $this->repository->replacementQueueCounts();
        $rows = $counts['total'] === 0 ? collect() : $this->repository->replacementQueueRows((int) config('dashboard.top_rows', 8));

        return [
            ...$counts,
            'can_open' => $user->can('po.view'),
            'rows' => $rows->map(function ($row) {
                [$stage, $label] = match (true) {
                    $row->supplier_retrieved_on !== null => ['retrieved', ReplacementStage::Retrieved->label()],
                    $row->pull_out_completed_at !== null => ['pull_out', ReplacementStage::PullOut->label()],
                    $row->advance_notice_requested_at !== null => ['notice_requested', ReplacementStage::NoticeRequested->label()],
                    default => ['open', ReplacementStage::Open->label()],
                };

                return [
                    'id' => (int) $row->id,
                    'po_id' => (int) $row->purchase_order_id,
                    'po_number' => (string) $row->po_number,
                    'supplier' => $row->supplier ?? '—',
                    'stage' => $stage,
                    'stage_label' => $label,
                    'contacted_on' => $row->supplier_contacted_on !== null ? substr((string) $row->supplier_contacted_on, 0, 10) : null,
                ];
            })->all(),
        ];
    }

    /**
     * Step 9.1d, "What's new": what appeared in the last `dashboard.recent_hours` hours, newest first, each with a link to the
     * record, plus the counts behind the "+N new" pills. Nothing is stored (no "last seen"). One count query and one row query per
     * kind the person may see; the rows are merged here, so the number of queries does not grow with the number of rows.
     *
     * @return array{hours: int, items: list<array<string, mixed>>, counts: array<string, int|bool>}|null
     */
    private function whatsNew(User $user): ?array
    {
        $showPo = $user->can('po.view');
        $showProperty = $user->can('section.property-documents');
        $showDv = $user->can('section.dv-finance');
        $showTermination = $user->can('section.cancellations');
        $showReplacement = $user->can('section.replacements');

        if (! $showPo && ! $showProperty && ! $showDv && ! $showTermination && ! $showReplacement) {
            return null;
        }

        $since = RecentWindow::since();
        $limit = max(1, (int) config('dashboard.feed_rows', 10));
        $entries = collect();
        $counts = ['pos' => 0, 'deliveries' => 0, 'property' => 0, 'dvs' => 0, 'terminations' => 0, 'replacements' => 0, 'returned' => 0];

        if ($showPo) {
            $counts['pos'] = $this->repository->recentPoCount($since);
            $counts['deliveries'] = $this->repository->recentDeliveryCount($since);

            if ($counts['pos'] > 0) {
                foreach ($this->repository->recentPos($since, $limit) as $row) {
                    $entries->push($this->entry('po-'.$row->id, 'po_added', 'PO '.$row->po_number.' added', PurchaseOrderStatus::from($row->status)->label(), $row->created_at, '/purchase-orders/'.$row->id));
                }
            }

            if ($counts['deliveries'] > 0) {
                foreach ($this->repository->recentDeliveries($since, $limit) as $row) {
                    // The PO page is open to everyone with po.view; the Deliveries section is not.
                    $entries->push($this->entry('delivery-'.$row->id, 'delivery_recorded', 'Delivery recorded for PO '.$row->po_number, 'IAR '.$row->iar_number, $row->created_at, '/purchase-orders/'.$row->purchase_order_id.'?tab=deliveries'));
                }
            }
        }

        // Step 4.8a: only Procurement (edits POs and uploads their files) is told that a PO came back.
        if ($showPo && $user->can('po.edit') && $user->can('po.upload-files')) {
            $returned = $this->repository->recentReturnedPos($since);
            $counts['returned'] = $returned->count();

            foreach ($returned->take($limit) as $row) {
                $entries->push($this->entry('returned-'.$row->id, 'po_returned', 'PO '.$row->po_number.' returned to you', 'Correct it and submit it again', $row->returned_at, '/purchase-orders/'.$row->id));
            }
        }

        if ($showProperty) {
            $counts['property'] = $this->repository->recentPropertyLineCount($since);

            if ($counts['property'] > 0) {
                foreach ($this->repository->recentPropertyLineRows($since, $limit) as $row) {
                    $entries->push($this->entry('line-'.$row->id, 'property_line', 'A delivered line needs an equipment decision', 'PO '.$row->po_number.' · IAR '.$row->iar_number, $row->created_at, '/property-documents/items/'.$row->id));
                }
            }
        }

        if ($showDv) {
            $counts['dvs'] = $this->repository->recentReturnedDvCount($since);

            if ($counts['dvs'] > 0) {
                $canOpen = $user->can('viewAny', DisbursementVoucher::class);

                foreach ($this->repository->recentReturnedDvs($since, $limit) as $row) {
                    $entries->push($this->entry('dv-'.$row->id, 'dv_returned', 'DV '.$row->number.' returned by Finance', $row->po_no ? 'PO '.$row->po_no : null, $row->returned_at, $canOpen ? '/dv-finance/vouchers/'.$row->id : null));
                }
            }
        }

        if ($showTermination) {
            $counts['terminations'] = $this->repository->recentTerminationCount($since);

            if ($counts['terminations'] > 0) {
                $canOpenPo = $user->can('po.view');

                foreach ($this->repository->recentTerminations($since, $limit) as $row) {
                    $entries->push($this->entry('termination-'.$row->id, 'termination', 'Recommendation to terminate PO '.$row->po_number, null, $row->created_at, $canOpenPo ? '/purchase-orders/'.$row->purchase_order_id.'?tab=termination' : null));
                }
            }
        }

        if ($showReplacement) {
            $counts['replacements'] = $this->repository->recentReplacementCount($since);

            if ($counts['replacements'] > 0) {
                $canOpenPo = $user->can('po.view');

                foreach ($this->repository->recentReplacements($since, $limit) as $row) {
                    $entries->push($this->entry('replacement-'.$row->id, 'replacement', 'Replacement requested for PO '.$row->po_number, null, $row->created_at, $canOpenPo ? '/purchase-orders/'.$row->purchase_order_id.'?tab=replacements' : null));
                }
            }
        }

        $items = $entries
            ->sortBy([['ts', 'desc'], ['key', 'asc']])
            ->take($limit)
            ->map(fn (array $entry) => collect($entry)->except('ts')->all())
            ->values()
            ->all();

        return [
            'hours' => RecentWindow::hours(),
            'items' => $items,
            // The Deliveries page needs the Deliveries section; the pill on "Deliveries today" links there only when allowed.
            'counts' => [...$counts, 'deliveries_can_open' => $user->can('section.deliveries')],
        ];
    }

    /**
     * @return array{key: string, kind: string, title: string, detail: string|null, ago: string, href: string|null, ts: int}
     */
    private function entry(string $key, string $kind, string $title, ?string $detail, mixed $at, ?string $href): array
    {
        $time = Carbon::parse($at);

        return [
            'key' => $key,
            'kind' => $kind,
            'title' => $title,
            'detail' => $detail,
            'ago' => $time->diffForHumans(),
            'href' => $href,
            'ts' => $time->getTimestamp(),
        ];
    }

    /**
     * Decision 91: unpaid deliveries near or past the payment limit, oldest first. A delivery is paid when a DV that holds
     * it is Payment disbursed; voided deliveries are left out. Derived on each load, nothing is stored.
     *
     * @return array<string, mixed>
     */
    private function paymentAge(User $user, Carbon $today): array
    {
        $limit = (int) config('dashboard.payment_limit_days', 60);
        $warn = (int) config('dashboard.payment_warn_days', 45);
        $day = Carbon::parse($today->toDateString());

        $query = Delivery::query()
            ->whereNull('voided_at')
            ->whereDate('date_received', '<=', $day->copy()->subDays($warn)->toDateString())
            ->whereNotIn('id', DB::table('dv_deliveries')
                ->join('disbursement_vouchers', 'disbursement_vouchers.id', '=', 'dv_deliveries.disbursement_voucher_id')
                ->where('disbursement_vouchers.status', DvStatus::PaymentDisbursed->value)
                ->select('dv_deliveries.delivery_id'));

        $total = (clone $query)->count();
        $late = (clone $query)->whereDate('date_received', '<', $day->copy()->subDays($limit)->toDateString())->count();

        $rows = $query->with('purchaseOrder:id,po_number')
            ->orderBy('date_received')->orderBy('id')
            ->limit(max(1, (int) config('dashboard.top_rows', 8)))
            ->get();

        return [
            'limit' => $limit,
            'warn' => $warn,
            'late' => $late,
            'near' => $total - $late,
            'total' => $total,
            'can_open' => $user->can('po.view'),
            'rows' => $rows->map(function (Delivery $delivery) use ($day, $limit) {
                $days = (int) round(Carbon::parse($delivery->date_received->toDateString())->diffInDays($day));

                return [
                    'id' => $delivery->id,
                    'purchase_order_id' => $delivery->purchase_order_id,
                    'po_number' => (string) $delivery->purchaseOrder?->po_number,
                    'iar_number' => (string) $delivery->iar_number,
                    'received_on' => $delivery->date_received->format('M j, Y'),
                    'days' => $days,
                    'late' => $days > $limit,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Cards for widgets whose step is not built yet, only for users who will see the real widget later.
     *
     * @return list<array{key: string, title: string, description: string, step: string}>
     */
    private function placeholders(User $user): array
    {
        return collect((array) config('dashboard.placeholders', []))
            ->filter(fn (array $card) => $user->can('section.'.$card['section']))
            ->map(fn (array $card) => [
                'key' => $card['key'],
                'title' => $card['title'],
                'description' => $card['description'],
                'step' => $card['step'],
            ])
            ->values()
            ->all();
    }
}