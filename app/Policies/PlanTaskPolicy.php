<?php

namespace App\Policies;

use App\Models\PlanTask;
use App\Models\User;

class PlanTaskPolicy
{
    public function __construct(private readonly PlanPolicy $plans) {}

    /** The person responsible for the task, the plan's supervisor and administrators. */
    public function complete(User $user, PlanTask $task): bool
    {
        return ! $task->plan->isArchived() && ! $task->isCompleted()
            && ($this->plans->manages($user, $task->plan) || $task->responsibleUserId() === $user->id);
    }

    public function reopen(User $user, PlanTask $task): bool
    {
        return ! $task->plan->isArchived() && $task->isCompleted()
            && ($this->plans->manages($user, $task->plan) || $task->completed_by_id === $user->id);
    }

    /** The employee confirms; for an employee without an account, the supervisor records the confirmation. */
    public function confirm(User $user, PlanTask $task): bool
    {
        if ($task->plan->isArchived() || ! $task->needsConfirmation()) {
            return false;
        }

        return $task->plan->employee_user_id === null
            ? $this->plans->manages($user, $task->plan)
            : $task->plan->employee_user_id === $user->id;
    }

    public function update(User $user, PlanTask $task): bool
    {
        return $this->plans->update($user, $task->plan);
    }

    public function delete(User $user, PlanTask $task): bool
    {
        return $this->plans->update($user, $task->plan);
    }
}
