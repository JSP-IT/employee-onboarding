<?php

namespace App\Policies;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;

/**
 * Administrators see every plan. Supervisors see and manage the plans they supervise. Employees see their own plan.
 * Other users see only the tasks assigned to them, on the My tasks page.
 */
class PlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canSupervise();
    }

    public function view(User $user, Plan $plan): bool
    {
        return $user->isAdmin() || $this->supervises($user, $plan) || $plan->employee_user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return $user->canSupervise();
    }

    public function update(User $user, Plan $plan): bool
    {
        return ! $plan->isArchived() && $this->manages($user, $plan);
    }

    public function archive(User $user, Plan $plan): bool
    {
        return $this->update($user, $plan);
    }

    public function restore(User $user, Plan $plan): bool
    {
        return $plan->status === PlanStatus::Archived && $this->manages($user, $plan);
    }

    public function report(User $user, Plan $plan): bool
    {
        return $this->view($user, $plan);
    }

    /** Exporting and permanently deleting personal data is reserved for administrators. */
    public function export(User $user, Plan $plan): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Plan $plan): bool
    {
        return $user->isAdmin();
    }

    public function manages(User $user, Plan $plan): bool
    {
        return $user->isAdmin() || $this->supervises($user, $plan);
    }

    private function supervises(User $user, Plan $plan): bool
    {
        return $user->canSupervise() && $plan->supervisor_id === $user->id;
    }
}
