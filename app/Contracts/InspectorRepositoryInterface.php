<?php

namespace App\Contracts;

use App\Models\Inspector;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepositoryInterface<Inspector>
 */
interface InspectorRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Paginated, filtered list (search), ordered by name.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Inspector>
     */
    public function paginateFiltered(array $filters, int $perPage = 15): LengthAwarePaginator;
}
