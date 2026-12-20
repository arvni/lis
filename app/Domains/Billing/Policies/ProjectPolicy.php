<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\Project;
use App\Domains\User\Models\User;

class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('Billing.Projects.List Projects');
    }

    public function view(User $user, ?Project $project = null): bool
    {
        return $user->can('Billing.Projects.View Project');
    }

    public function create(User $user): bool
    {
        return $user->can('Billing.Projects.Create Project');
    }

    public function update(User $user, ?Project $project = null): bool
    {
        return $user->can('Billing.Projects.Edit Project');
    }

    public function delete(User $user, ?Project $project = null): bool
    {
        return $user->can('Billing.Projects.Delete Project');
    }

    /**
     * Pick a project by name. Reception chooses one while registering an acceptance, without
     * having access to the projects screens themselves.
     */
    public function select(User $user): bool
    {
        return $this->viewAny($user)
            || $user->can('Reception.Acceptances.Create Acceptance')
            || $user->can('Reception.Acceptances.Edit Acceptance');
    }
}
