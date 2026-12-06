<?php

namespace App\Services;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Enums\PurchaseOrderStatus;
use App\Models\User;
use App\Repositories\DashboardRepository;
use App\Support\DeliveryTotals;
use App\Support\PropertyDocumentRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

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
 *   placeholders  the section of each placeholder in config/dashboard.php
 *
 * PROVISIONAL definitions (listed as open questions in docs/PHASE-9-PLAN.md):
 *   overdue       a VERIFIED, OPEN PO whose stored due date (extensions included) is before today and that is not
 *                 fully delivered. Open question: due date or last scheduled date (CONTEXT.md open questions).
 *   past grace    DeliveryTiming::fromDaysLate(): more days late than mms.delivery.grace_period_days; while that is
 *                 null nothing is "past grace".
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
        $timezone = (string) config('mms.display_timezone', 'Asia/Manila');
        $today = Carbon::now($timezone)->startOfDay();

        $showStatus = $user->can('po.view');
        $showOverdue = $user->can('delay.view');
        $showSuppliers = $user->can('section.suppliers');
        $showProperty = $user->can('section.property-documents');
        $showTransactions = $user->can('po.view');
        $showDvs = $user->can('section.dv-finance');

        // The verified open POs feed three widgets: read them (and their delivery progress) once, and only when
        // at least one of those widgets is shown.
        $verified = ($showStatus || $showOverdue || $showSuppliers)
            ? $this->verifiedWithProgress()
            : collect();

        $overdueRows = ($showOverdue || $showSuppliers)
            ? $this->overdueRows($verified, $today, $timezone)
            : collect();

        return [
            'as_of' => $today->format('F j, Y'),
            'po_status' => $showStatus ? $this->poStatus($verified) : null,
            'overdue' => $showOverdue ? $this->overdue($overdueRows, $user->can('po.view')) : null,
            'transactions' => $showTransactions ? $this->transactions($today) : null,
            'suppliers' => $showSuppliers ? $this->suppliers($overdueRows) : null,
            'property' => $showProperty ? $this->property() : null,
            'pending_dvs' => $showDvs ? $this->repository->pendingDvCounts() : null,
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
     *
     * @param  Collection<int, array<string, mixed>>  $verified
     * @return Collection<int, array<string, mixed>>
     */
    private function overdueRows(Collection $verified, Carbon $today, string $timezone): Collection
    {
        $grace = config('mms.delivery.grace_period_days'); // null = not decided yet

        return $verified
            ->filter(fn (array $po) => $po['due_date'] !== null && $po['progress'] !== DeliveryProgress::Full)
            ->map(function (array $po) use ($today, $timezone, $grace) {
                $due = Carbon::parse($po['due_date'], $timezone)->startOfDay();

                // Whole days: both dates are midnight in the same timezone.
                $daysLate = intdiv($today->getTimestamp() - $due->getTimestamp(), 86400);

                // The same enum the Flow C indicator uses, so the PO list badge (8.3) and this page cannot disagree.
                $timing = DeliveryTiming::fromDaysLate($daysLate, $grace === null ? null : (int) $grace);

                return [...$po, 'days_late' => $daysLate, 'past_grace' => $timing === DeliveryTiming::PastGrace];
            })
            ->filter(fn (array $po) => $po['days_late'] > 0)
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

        return [
            'total' => $overdueRows->count(),
            'past_grace' => $overdueRows->where('past_grace', true)->count(),
            'grace_days' => config('mms.delivery.grace_period_days'),
            'can_open' => $canOpen,
            'rows' => $top->map(fn (array $po) => [
                'id' => $po['id'],
                'po_number' => $po['po_number'],
                'supplier' => $names[$po['supplier_id']] ?? '—',
                'due_date' => $po['due_date'],
                'days_late' => $po['days_late'],
                'past_grace' => $po['past_grace'],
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