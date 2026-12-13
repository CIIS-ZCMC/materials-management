<?php

namespace App\Services;

use App\Models\TerminationRequest;
use App\Repositories\CancellationRepository;
use App\Support\TerminationRule;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Step 8.1b: the Cancellations page under "Exceptions" (Flow A). Read-only list of every termination request, newest first;
 * the actions stay on the PO page (Termination tab), so a rule lives in one place (TerminationRule).
 */
class CancellationService
{
    public const PER_PAGE = 15;

    public function __construct(private readonly CancellationRepository $repository) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array{search: string, stage: string}
     */
    public function cleanFilters(array $query): array
    {
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 100) : '';
        $stage = is_string($query['stage'] ?? null) && in_array($query['stage'], CancellationRepository::STAGES, true) ? $query['stage'] : '';

        return ['search' => $search, 'stage' => $stage];
    }

    /**
     * @param  array{search: string, stage: string}  $filters
     * @return array{rows: LengthAwarePaginator, counts: array<string, int>}
     */
    public function page(array $filters, int $page, string $path): array
    {
        $paginator = $this->repository->page($filters['stage'], $filters['search'], self::PER_PAGE, max(1, $page));
        $paginator->setPath($path);
        $paginator->through(fn (TerminationRequest $r) => $this->row($r));

        return [
            'rows' => $paginator->withQueryString(),
            'counts' => $this->repository->counts($filters['search']),
        ];
    }

    /** @return array<string, mixed> */
    public function row(TerminationRequest $r): array
    {
        $stage = TerminationRule::stage($r);
        $po = $r->purchaseOrder;

        return [
            'id' => $r->id,
            'po_id' => $po?->id,
            'po_number' => $po?->po_number ?? '—',
            'supplier' => $po?->supplier?->name ?? '—',
            'requested_on' => $r->requested_on?->toDateString(),
            'stage' => ['value' => $stage->value, 'label' => $stage->label(), 'open' => $stage->isOpen()],
            'outcome' => $r->outcome,
            'po_status' => $po?->status?->label(),
        ];
    }
}
