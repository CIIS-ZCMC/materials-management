<?php

namespace App\Services;

use App\Models\ReplacementRequest;
use App\Repositories\ReplacementRepository;
use App\Support\ReplacementRule;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Step 8.2b: the Replacements page under "Exceptions" (Flow B). Read-only list of every replacement request, newest first;
 * the actions stay on the PO page (Replacements tab), so a rule lives in one place (ReplacementRule).
 */
class ReplacementListService
{
    public const PER_PAGE = 15;

    public function __construct(private readonly ReplacementRepository $repository) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array{search: string, stage: string}
     */
    public function cleanFilters(array $query): array
    {
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 100) : '';
        $stage = is_string($query['stage'] ?? null) && in_array($query['stage'], ReplacementRepository::STAGES, true) ? $query['stage'] : '';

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
        $paginator->through(fn (ReplacementRequest $r) => $this->row($r));

        return [
            'rows' => $paginator->withQueryString(),
            'counts' => $this->repository->counts($filters['search']),
        ];
    }

    /** @return array<string, mixed> */
    public function row(ReplacementRequest $r): array
    {
        $stage = ReplacementRule::stage($r);
        $po = $r->purchaseOrder;

        return [
            'id' => $r->id,
            'po_id' => $po?->id,
            'po_number' => $po?->po_number ?? '—',
            'supplier' => $po?->supplier?->name ?? '—',
            'items' => (int) ($r->items_count ?? 0),
            'reason' => Str::limit((string) $r->reason, 90),
            'contacted_on' => $r->supplier_contacted_on?->toDateString(),
            'stage' => ['value' => $stage->value, 'label' => $stage->label(), 'open' => $stage->isOpen()],
        ];
    }
}
