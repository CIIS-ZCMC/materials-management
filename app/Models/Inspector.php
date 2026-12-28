<?php

namespace App\Models;

use App\Traits\Filterable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string|null $position
 * @property string|null $area
 * @property string|null $groups
 * @property bool $is_active
 */
#[Fillable(['name', 'position', 'area', 'groups', 'is_active'])]
class Inspector extends Model
{
    use Filterable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Readable name for the audit log. Used by App\Support\Audit. */
    public function auditLabel(): string
    {
        return $this->name;
    }

    /**
     * Filter hook used by Filterable::scopeFilter (key: "search"): name, area or supply group.
     *
     * @param  Builder<Inspector>  $query
     */
    public function filterBySearch(Builder $query, mixed $value): void
    {
        $like = '%'.addcslashes((string) $value, '%_\\').'%';

        $query->where(function (Builder $q) use ($like) {
            $q->where('name', 'like', $like)
                ->orWhere('area', 'like', $like)
                ->orWhere('groups', 'like', $like);
        });
    }
}
