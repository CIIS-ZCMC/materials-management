<?php

namespace App\Http\Controllers;

use App\Services\CancellationService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 8.1b: the Cancellations page (Flow A). The route keeps the section gate (can:section.cancellations); the list is
 * read-only, and each row links to the PO (Termination tab), where the actions are.
 */
class CancellationController extends Controller
{
    public function __construct(private readonly CancellationService $service) {}

    public function index(Request $request): Response
    {
        $filters = $this->service->cleanFilters($request->query());
        $data = $this->service->page($filters, (int) $request->query('page', 1), $request->url());
        $paginator = $data['rows'];

        return Inertia::render('exceptions/cancellations/index', [
            'requests' => [
                'data' => $paginator->items(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'prev_page_url' => $paginator->previousPageUrl(),
                'next_page_url' => $paginator->nextPageUrl(),
            ],
            'counts' => $data['counts'],
            'filters' => $filters,
            'canOpenPo' => (bool) $request->user()?->can('po.view'),
        ]);
    }
}
