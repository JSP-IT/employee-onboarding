<?php

namespace App\Onboarding;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Records completions and confirmations and keeps the plan status in step with its tasks. */
final class TaskCompletion
{
    public function complete(PlanTask $task, User $user, ?string $note = null): void
    {
        DB::transaction(function () use ($task, $user, $note) {
            $task->forceFill([
                'completed_at' => now(),
                'completed_by_id' => $user->id,
                'completion_note' => $note,
            ]);
            // The employee's own completion of a task that asks for confirmation is the confirmation.
            if ($task->requires_confirmation && $task->plan->employee_user_id === $user->id) {
                $task->forceFill(['confirmed_at' => now(), 'confirmed_by_id' => $user->id]);
            }
            $task->save();
            self::refreshStatus($task->plan);
        });
    }

    public function reopen(PlanTask $task): void
    {
        DB::transaction(function () use ($task) {
            $task->forceFill([
                'completed_at' => null,
                'completed_by_id' => null,
                'completion_note' => null,
                'confirmed_at' => null,
                'confirmed_by_id' => null,
            ])->save();
            self::refreshStatus($task->plan);
        });
    }

    public function confirm(PlanTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user) {
            $task->forceFill(['confirmed_at' => now(), 'confirmed_by_id' => $user->id])->save();
            self::refreshStatus($task->plan);
        });
    }

    /** An active plan becomes completed when every task is finished, and active again when a task is reopened or added. */
    public static function refreshStatus(Plan $plan): void
    {
        if ($plan->isArchived()) {
            return;
        }
        $complete = $plan->load('tasks')->progress()->isComplete();

        if ($complete && $plan->status === PlanStatus::Active) {
            $plan->forceFill(['status' => PlanStatus::Completed, 'completed_at' => now()])->save();
        } elseif (! $complete && $plan->status === PlanStatus::Completed) {
            $plan->forceFill(['status' => PlanStatus::Active, 'completed_at' => null])->save();
        }
    }
}
