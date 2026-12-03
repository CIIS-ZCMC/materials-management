<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SetDvCounterRequest;
use App\Services\DvNumberService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Step 7.2: the DV number counters (Admin). The section gate (section.dv-numbers) opens the page; SetDvCounterRequest checks dv.manage-numbers. */
class DvNumberController extends Controller
{
    public function __construct(private readonly DvNumberService $numbers) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('dv.manage-numbers'), 403);

        $search = trim((string) $request->query('search', ''));

        return Inertia::render('admin/dv-numbers/index', [
            'series' => $this->numbers->seriesOverview(),
            'voided' => $this->numbers->voidedNumbers($search),
            'filters' => ['search' => $search],
            'currentYear' => $this->numbers->currentYear(),
        ]);
    }

    public function setCounter(SetDvCounterRequest $request): RedirectResponse
    {
        $changed = $this->numbers->setCounter((int) $request->validated('year'), (int) $request->validated('next_number'));

        return back()->with('success', $changed ? 'DV counter set.' : 'The counter already had that value.');
    }
}
