<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\SupplierEvaluation;
use App\Services\SupplierEvaluationService;
use App\Support\Print\EvaluationForm;
use App\Support\Print\Paper;
use App\Support\Print\Renderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/** Decision 92. The route group is behind can:section.evaluations (evaluations.manage). */
class SupplierEvaluationController extends Controller
{
    public function __construct(private readonly SupplierEvaluationService $service) {}

    public function index(Request $request): Response
    {
        // Unknown values are ignored, never an error.
        $filters = [
            'search' => mb_substr(trim((string) $request->query('search', '')), 0, 100),
            'status' => in_array($request->query('status'), ['draft', 'final'], true) ? $request->query('status') : '',
            'rating' => array_key_exists((string) $request->query('rating'), config('supplier_evaluation.ratings')) ? $request->query('rating') : '',
            'sort' => in_array($request->query('sort'), ['highest', 'lowest'], true) ? $request->query('sort') : '',
        ];

        // The total and rating are worked out from each row, so they are filtered and sorted here (a few rows per period).
        $rows = SupplierEvaluation::query()
            ->with('supplier:id,name')
            ->when($filters['status'] !== '', fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['search'] !== '', fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('name', 'like', '%'.addcslashes($filters['search'], '%_\\').'%')))
            ->orderByDesc('id')
            ->get()
            ->map(fn (SupplierEvaluation $e) => [
                'id' => $e->id,
                'number' => $e->series_number,
                'supplier' => $e->supplier->name,
                'period' => $e->period_from->format('M j, Y').' to '.$e->period_to->format('M j, Y'),
                'evaluated_on' => Carbon::parse($e->details['evaluation_date'])->format('M j, Y'),
                'total' => $e->total(),
                'rating' => $e->rating(),
            ])
            ->when($filters['rating'] !== '', fn ($c) => $c->where('rating', $filters['rating']));

        if ($filters['sort'] !== '') {
            // Rows with no total yet stay at the end either way.
            $sign = $filters['sort'] === 'highest' ? -1 : 1;
            $rows = $rows->sortBy(fn (array $r) => $r['total'] === null ? PHP_INT_MAX : $sign * $r['total']);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = 15;

        return Inertia::render('evaluations/index', [
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name', 'is_active']),
            'evaluations' => new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
                'path' => $request->url(),
                'query' => array_filter($filters),
            ]),
            'filters' => $filters,
            'ratings' => array_keys(config('supplier_evaluation.ratings')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
        ]);

        $evaluation = $this->service->create(Supplier::query()->findOrFail($data['supplier_id']), $data['period_from'], $data['period_to'], $request->user());

        return to_route('evaluations.show', $evaluation->id)->with('success', 'Draft made from the records. Check it before finalizing.');
    }

    public function show(SupplierEvaluation $evaluation): Response
    {
        return Inertia::render('evaluations/show', [
            'evaluation' => [
                'id' => $evaluation->id,
                'number' => $evaluation->series_number,
                'final' => $evaluation->isFinal(),
                'supplier' => $evaluation->supplier->name,
                'period' => $evaluation->period_from->format('M j, Y').' to '.$evaluation->period_to->format('M j, Y'),
                'details' => $evaluation->details,
                'suggested' => $evaluation->suggested,
                'criteria' => $evaluation->criteria,
                'total' => $evaluation->total(),
                'rating' => $evaluation->rating(),
            ],
            'provisional' => (bool) config('supplier_evaluation.provisional'),
        ]);
    }

    public function update(Request $request, SupplierEvaluation $evaluation): RedirectResponse
    {
        $data = $request->validate([
            'contact_person' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact_no' => ['nullable', 'string', 'max:50'],
            'evaluation_date' => ['required', 'date', 'before_or_equal:'.\App\Support\PoTiming::today()->toDateString()],
            'choices' => ['required', 'array'],
            'choices.*' => ['nullable', 'string', 'max:2'],
            'remarks' => ['nullable', 'array'],
            'remarks.*' => ['nullable', 'string', 'max:300'],
            'improvement' => ['boolean'],
            'blacklisting' => ['boolean'],
            'evaluator_name' => ['nullable', 'string', 'max:150'],
            'designation' => ['nullable', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:150'],
        ]);

        $this->service->update($evaluation, $data);

        return back()->with('success', 'Evaluation saved.');
    }

    public function finalize(Request $request, SupplierEvaluation $evaluation): RedirectResponse
    {
        $this->service->finalize($evaluation, $request->user());

        return back()->with('success', "Finalized as {$evaluation->series_number}.");
    }

    public function destroy(SupplierEvaluation $evaluation): RedirectResponse
    {
        $this->service->delete($evaluation);

        return to_route('evaluations.index')->with('success', 'Draft deleted.');
    }

    public function print(SupplierEvaluation $evaluation, Renderer $renderer): \Illuminate\Http\Response
    {
        $html = EvaluationForm::html($evaluation->load('supplier'), str_replace('\\', '/', public_path('images')));
        $pdf = $renderer->toPdf($html, Paper::get('a4'))['pdf'];
        $name = ($evaluation->series_number ?? 'evaluation-draft-'.$evaluation->id).'.pdf';

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'"', 'Cache-Control' => 'private, no-store']);
    }
}
