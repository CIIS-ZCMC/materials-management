<?php

namespace App\Policies;

use App\Models\Inspector;
use App\Models\User;

/**
 * The people who record deliveries keep the inspector list (delivery.encode). Anyone else
 * needs inspectors.manage, which opens the list without the right to record deliveries.
 * Auto-discovered: App\Models\Inspector -> App\Policies\InspectorPolicy.
 */
class InspectorPolicy
{
    private function manages(User $actor): bool
    {
        return $actor->canAny(['inspectors.manage', 'delivery.encode']);
    }

    public function viewAny(User $actor): bool
    {
        return $this->manages($actor);
    }

    public function create(User $actor): bool
    {
        return $this->manages($actor);
    }

    public function update(User $actor, Inspector $inspector): bool
    {
        return $this->manages($actor);
    }

    public function toggleActive(User $actor, Inspector $inspector): bool
    {
        return $this->manages($actor);
    }
}
