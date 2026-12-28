<?php

namespace App\Services;

use App\Contracts\InspectorRepositoryInterface;
use App\Models\Inspector;
use App\Support\Audit;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class InspectorService
{
    private const FIELDS = ['name', 'position', 'area', 'groups'];

    public function __construct(
        private readonly InspectorRepositoryInterface $inspectors,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Inspector>
     */
    public function paginate(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->inspectors->paginateFiltered($filters, $perPage);
    }

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function create(array $data): Inspector
    {
        return DB::transaction(function () use ($data) {
            $values = Arr::only($data, self::FIELDS);

            $inspector = new Inspector($values);
            $inspector->is_active = true;
            $inspector->save();

            Audit::log(
                'created',
                $inspector,
                "Created inspector {$inspector->auditLabel()}",
                new: array_filter($values, fn ($value) => $value !== null),
            );

            return $inspector;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function update(Inspector $inspector, array $data): Inspector
    {
        return DB::transaction(function () use ($inspector, $data) {
            $inspector->fill(Arr::only($data, self::FIELDS));

            $new = $inspector->getDirty();
            $old = Arr::only($inspector->getOriginal(), array_keys($new));
            $inspector->save();

            if ($new !== []) {
                Audit::log('updated', $inspector, "Edited inspector {$inspector->auditLabel()}", old: $old, new: $new);
            }

            return $inspector;
        });
    }

    public function setActive(Inspector $inspector, bool $active): void
    {
        DB::transaction(function () use ($inspector, $active) {
            if ($inspector->is_active === $active) {
                return; // nothing changes, nothing to log
            }

            $inspector->is_active = $active;
            $inspector->save();

            Audit::log(
                event: $active ? 'activated' : 'deactivated',
                subject: $inspector,
                description: ($active ? 'Activated' : 'Deactivated')." inspector {$inspector->auditLabel()}",
                old: ['status' => $active ? 'Inactive' : 'Active'],
                new: ['status' => $active ? 'Active' : 'Inactive'],
            );
        });
    }
}
