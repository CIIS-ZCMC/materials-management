<?php

namespace App\Policies;

use App\Models\Inspector;
use App\Models\User;

/**
 * The people who record deliveries keep the inspector list (delivery.encode).
 * Auto-discovered: App\Models\Inspector -> App\Policies\InspectorPolicy.
 */
class InspectorPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('delivery.encode');
    }

    public function create(User $actor): bool
    {
        return $actor->can('delivery.encode');
    }

    public function update(User $actor, Inspector $inspector): bool
    {
        return $actor->can('delivery.encode');
    }

    public function toggleActive(User $actor, Inspector $inspector): bool
    {
        return $actor->can('delivery.encode');
    }
}
