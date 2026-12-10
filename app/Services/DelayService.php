<?php

namespace App\Services;

use App\Enums\DeliveryProgress;
use App\Enums\DeliveryTiming;
use App\Repositories\DelayRepository;
use App\Support\DeliveryTotals;
use App\Support\PoTiming;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 8.3a: the Delays page (Flow C). Lists the POs that are late right now, most days late first.
 *
 * "Late" is App\Support\PoTiming, the same function as the dashboard and the PO list badge (verified, open, stored due date
 * before today, not fully delivered; past grace after mms.delivery.grace_period_days). Nothing is stored.
 *
 * Queries: one for the candidates and two for their delivery progress (DeliveryTotals::progressFor), whatever the number of rows.
 * The days late are derived, so filtering, counting, sorting and paging happen here in PHP; the late POs are a small set.
 * No action buttons yet: 8.3b adds the reopen, 8.3c "Request Notice to Terminate".
 */
class DelayService
{
    public const FILTERS = ['overdue', 'past_grace'];

    public const PER_PAGE = 15;

    public function __construct(private readonly DelayRepository $repository) {}

    /**
     * @param  array<string, mixed>  $query  the request query
     * @return array{search: string, filter: string}
     */
    public function cleanFilters(array $query): array
    {
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 100) : '';
        $filter = is_string($query['filter'] ?? null) && in_array($query['filter'], self::FILTERS, true) ? $query['filter'] : '';

        return ['search' => $search, 'filter' => $filter];
    }

    /**
     * @param  array{search: string, filter: string}  $filters
     * @return array{rows: LengthAwarePaginator, counts: array{all: int, overdue: int, past_grace: int}, grace_days: int|null, grace_provisional: bool}
     */
    public function page(array $filters, int $page, string $path): array
    {
        $today = PoTiming::today();
        $grace = PoTiming::graceDays();

        $late = $this->lateRows($today->toDateString(), $filters['search'], $today, $grace);

        $counts = [
            'all' => $late->count(),
            'overdue' => $late->where('timing', DeliveryTiming::Overdue->value)->count(),
            'past_grace' => $late->where('timing', DeliveryTiming::PastGrace->value)->count(),
        ];

        $shown = $filters['filter'] === '' ? $late : $late->where('timing', $filters['filter'])->values();

        $page = max(1, $page);
        $paginator = new LengthAwarePaginator(
            $shown->forPage($page, self::PER_PAGE)->values(),
            $shown->count(),
            self::PER_PAGE,
            $page,
            ['path' => $path, 'pageName' => 'page'],
        );

        return [
            'rows' => $paginator->withQueryString(),
            'counts' => $counts,
            'grace_days' => $grace,
            'grace_provisional' => (bool) config('mms.delivery.grace_provisional', true),
        ];
    }

    /**
     * Late POs, most days late first (then PO number).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function lateRows(string $todayDate, string $search, Carbon $today, ?int $grace): Collection
    {
        $candidates = $this->repository->lateCandidates($todayDate, $search);

        if ($candidates->isEmpty()) {
            return collect();
        }

        $progress = DeliveryTotals::progressFor($candidates->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $candidates
            ->map(function ($row) use ($progress, $today, $grace) {
                $poProgress = $progress[(int) $row->id] ?? DeliveryProgress::NotDelivered;
                $result = PoTiming::compute((string) $row->due_date, $poProgress, $today, $grace);
                $badge = PoTiming::badge($result);

                if ($badge === null) {
                    return null; // fully delivered, or not late after all
                }

                return [
                    'id' => (int) $row->id,
                    'po_number' => (string) $row->po_number,
                    'supplier' => $row->supplier ?? '—',
                    'due_date' => substr((string) $row->due_date, 0, 10),
                    'po_date' => $row->po_date !== null ? substr((string) $row->po_date, 0, 10) : null,
                    'days_late' => $badge['days_late'],
                    'timing' => $badge['value'],
                    'badge' => $badge,
                    'progress' => ['value' => $poProgress->value, 'label' => $poProgress->label()],
                ];
            })
            ->filter()
            ->sortBy([['days_late', 'desc'], ['po_number', 'asc']])
            ->values();
    }
}
