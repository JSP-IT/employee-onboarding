<?php

namespace App\Onboarding;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanStage;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Tasks that other apps of JSP-IT Business Suite send into onboarding plans (POST /api/suite/tasks), for example the
 * action items of a meeting. A task goes into a plan exactly as if the person had added it on the plan's page: into
 * the plan's current stage, as an ordinary task without a confirmation, with a deadline and a responsible person.
 */
final class SuiteTasks
{
    public const MAX_TARGETS = 100;

    /**
     * The onboardings in progress that the person may add tasks to, as on the plan's page: for administrators every
     * active plan, for supervisors the active plans they supervise, for employees none. The person's own supervised
     * plans come first, then the latest start dates.
     *
     * @return Collection<int, Plan>
     */
    public function targets(User $user): Collection
    {
        if (! $user->canSupervise()) {
            return new Collection;
        }

        return Plan::query()->status(PlanStatus::Active)
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('supervisor_id', $user->id))
            ->with(['stages', 'tasks'])
            ->orderByRaw('case when supervisor_id = ? then 0 else 1 end', [$user->id])
            ->orderByDesc('start_date')->orderBy('employee_name')->orderBy('id')
            ->limit(self::MAX_TARGETS)->get();
    }

    /** Whether the person may add a task to the plan now: it is in progress and they manage it. */
    public function accepts(User $user, Plan $plan): bool
    {
        return $plan->status === PlanStatus::Active && Gate::forUser($user)->allows('update', $plan);
    }

    /**
     * The stage a new task goes into: the first stage that still has unfinished tasks, otherwise the last stage with
     * tasks, otherwise the first stage. Null when the plan has no stages.
     */
    public static function currentStage(Plan $plan): ?PlanStage
    {
        $tasks = $plan->tasks->groupBy('plan_stage_id');
        $withTasks = $plan->stages->filter(fn (PlanStage $stage) => $tasks->has($stage->id));

        return $withTasks->first(fn (PlanStage $stage) => $tasks[$stage->id]->contains(fn (PlanTask $task) => ! $task->isFinished()))
            ?? $withTasks->last()
            ?? $plan->stages->first();
    }

    /** The task that the person sent earlier with the same idempotency key, if it still exists. */
    public function earlier(User $user, string $key): ?PlanTask
    {
        return PlanTask::query()->where('idempotency_user_id', $user->id)->where('idempotency_key', $key)->first();
    }

    /**
     * Adds the task to the plan. The responsible person is the active user with the email address $assignee, or the
     * caller when there is no such user (people of the example data only for a plan of the example data). A person
     * who is the plan's employee or supervisor gets the task in that role, so that it follows the plan like the
     * tasks of its templates; anyone else is named. Without $due, the deadline is today, or the start date of a plan
     * that has not started yet. A plan without stages gets one, named $stageName.
     *
     * @param  array{app: string, title: ?string, url: ?string}|null  $source
     */
    public function create(User $caller, Plan $plan, string $title, ?string $detail, ?CarbonImmutable $due, ?string $assignee, ?array $source, ?string $key, string $stageName): PlanTask
    {
        return DB::transaction(function () use ($caller, $plan, $title, $detail, $due, $assignee, $source, $key, $stageName) {
            $plan->load(['stages', 'tasks']);
            $stage = self::currentStage($plan) ?? $plan->stages()->create(['name' => $stageName, 'position' => $plan->nextStagePosition()]);
            $person = $this->assignee($plan, $assignee) ?? $caller;
            $responsible = match ($person->id) {
                $plan->employee_user_id => Responsible::Employee,
                $plan->supervisor_id => Responsible::Supervisor,
                default => Responsible::User,
            };

            $task = new PlanTask([
                'plan_stage_id' => $stage->id,
                'title' => $title,
                'instructions' => $detail,
                'kind' => TaskKind::Task,
                'responsible' => $responsible,
                'responsible_user_id' => $responsible === Responsible::User ? $person->id : null,
                'due_date' => $due ?? CarbonImmutable::today()->max($plan->start_date),
                'requires_confirmation' => false,
            ]);
            $task->plan_id = $plan->id;
            $task->forceFill([
                'source_app' => $source['app'] ?? null,
                'source_title' => $source['title'] ?? null,
                'source_url' => $source['url'] ?? null,
                'idempotency_key' => $key,
                'idempotency_user_id' => $key === null ? null : $caller->id,
            ])->save();
            TaskCompletion::refreshStatus($plan);

            return $task->setRelation('plan', $plan);
        });
    }

    /** The email address of the user responsible for the task, or null when it has no user. */
    public static function assigneeEmail(PlanTask $task): ?string
    {
        $id = $task->responsibleUserId();

        return $id === null ? null : User::query()->whereKey($id)->value('email');
    }

    /** The active user with the address, if the plan may have them: people of the example data only in example plans. */
    private function assignee(Plan $plan, ?string $email): ?User
    {
        if ($email === null) {
            return null;
        }
        $user = User::query()->where('is_active', true)->whereRaw('lower(email) = ?', [Str::lower($email)])->first();
        if ($user === null || (! $plan->demo && ($user->demo || Str::endsWith(Str::lower($user->email), '@demo.invalid')))) {
            return null;
        }

        return $user;
    }
}
