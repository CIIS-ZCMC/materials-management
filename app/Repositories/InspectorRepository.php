<?php

namespace App\Repositories;

use App\Contracts\InspectorRepositoryInterface;
use App\Models\Inspector;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepository<Inspector>
 */
class InspectorRepository extends BaseRepository implements InspectorRepositoryInterface
{
    public function __construct(Inspector $inspector)
    {
        parent::__construct($inspector);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Inspector>
     */
    public function paginateFiltered(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->model->newQuery()
            ->filter($filters)
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
