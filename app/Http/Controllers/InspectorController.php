<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveInspectorRequest;
use App\Models\Inspector;
use App\Services\InspectorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InspectorController extends Controller
{
    public function __construct(private readonly InspectorService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Inspector::class);

        $search = trim((string) $request->query('search', ''));
        $paginator = $this->service->paginate(['search' => $search]);

        return Inertia::render('inspectors/index', [
            'inspectors' => [
                'data' => $paginator->getCollection()
                    ->map(fn (Inspector $inspector) => $this->row($inspector))
                    ->values(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'prev_page_url' => $paginator->previousPageUrl(),
                'next_page_url' => $paginator->nextPageUrl(),
            ],
            'filters' => ['search' => $search],
            'canManage' => $request->user()->can('create', Inspector::class),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Inspector::class);

        return Inertia::render('inspectors/create');
    }

    public function store(SaveInspectorRequest $request): RedirectResponse
    {
        $this->service->create($request->validated());

        return to_route('inspectors.index')->with('success', 'Inspector added.');
    }

    public function edit(Inspector $inspector): Response
    {
        Gate::authorize('update', $inspector);

        return Inertia::render('inspectors/edit', [
            'inspector' => $this->row($inspector),
        ]);
    }

    public function update(SaveInspectorRequest $request, Inspector $inspector): RedirectResponse
    {
        $this->service->update($inspector, $request->validated());

        return to_route('inspectors.index')->with('success', 'Inspector updated.');
    }

    public function toggleActive(Request $request, Inspector $inspector): RedirectResponse
    {
        Gate::authorize('toggleActive', $inspector);

        $active = $request->boolean('active');
        $this->service->setActive($inspector, $active);

        return back()->with('success', $active ? 'Inspector activated.' : 'Inspector deactivated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Inspector $inspector): array
    {
        return [
            'id' => $inspector->id,
            'name' => $inspector->name,
            'position' => $inspector->position,
            'area' => $inspector->area,
            'groups' => $inspector->groups,
            'is_active' => $inspector->is_active,
        ];
    }
}
