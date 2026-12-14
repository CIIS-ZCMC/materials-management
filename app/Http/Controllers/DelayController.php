<?php

namespace App\Http\Controllers;

use App\Services\DelayService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 8.3a: the Delays page under "Exceptions" (Flow C). The route keeps the section gate (can:section.delays, which also opens
 * for delay.request-termination); the LIST itself needs delay.view, checked here on the server.
 */
class DelayController extends Controller
{
    public function __construct(private readonly DelayService $service) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()?->can('delay.view'), 403, 'You do not have permission to see the delay list.');

        $filters = $this->service->cleanFilters($request->query());
        $data = $this->service->page($filters, (int) $request->query('page', 1), $request->url());
        $paginator = $data['rows'];

        return Inertia::render('exceptions/delays/index', [
            'delays' => [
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
            'grace' => ['days' => $data['grace_days'], 'provisional' => $data['grace_provisional']],
            'canOpenPo' => (bool) $request->user()?->can('po.view'),
            // Step 8.3b: the Reopen button on a locked row (the Form Request and the Service still check everything).
            'canReopen' => (bool) $request->user()?->can('po.reopen') && (bool) $request->user()?->can('po.view'),
            'canRequest' => (bool) $request->user()?->can('delay.request-termination') && (bool) $request->user()?->can('po.view'),
            'reopenDays' => max(1, (int) config('mms.delivery.reopen_days', 7)),
        ]);
    }
}
