<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanStatus;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/suite/feed: the person's day for the "Today" feed of the JSP Business Suite dashboard (integration
 * contract 1). Agenda: the open tasks the person is responsible for (as on the My tasks page) that are due on the day
 * or scheduled during it, and the first days of the new employees whose plans the person can open. Activity: the
 * tasks completed during the day in the plans the person can open.
 */
class SuiteFeedController extends SuiteController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $day = $this->day($request);
        if ($day instanceof JsonResponse) {
            return $day;
        }

        $locale = $this->locale($request);

        return $this->feed($day, [...$this->tasks($user, $day, $locale), ...$this->starts($user, $day, $locale), ...$this->completed($user, $day, $locale)]);
    }

    /**
     * The person's open tasks in active plans that are due on the day (all day) or scheduled during it (at their time).
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function tasks(User $user, CarbonImmutable $day, string $locale): array
    {
        $date = $day->toDateString();
        $during = [self::stored($day), self::stored($day->addDay()->subSecond())];

        return PlanTask::query()->assignedTo($user)->whereNull('completed_at')
            ->where(fn (Builder $q) => $q->where('due_date', $date)->orWhereBetween('scheduled_at', $during))
            ->with('plan')->orderBy('id')->get()
            ->map(function (PlanTask $task) use ($user, $day, $date, $locale) {
                $due = $task->due_date->toDateString() === $date;
                $scheduled = $task->scheduled_at !== null && $task->scheduled_at->betweenIncluded($day, $day->addDay()->subSecond());
                $start = $scheduled ? $task->scheduled_at->setTimezone($day->getTimezone()) : $day;
                $title = $scheduled
                    ? __('sso.feed.'.($task->kind === TaskKind::Training ? 'training' : 'session'), ['title' => $task->title], $locale)
                    : __('sso.feed.due', ['title' => $task->title], $locale);

                return [
                    'sort' => [$start->getTimestamp(), 0, $task->plan->employee_name, $task->id],
                    'item' => $this->feedItem(
                        'task:'.$task->id,
                        'agenda',
                        $start,
                        ! $scheduled,
                        $title,
                        implode(' · ', array_filter([$scheduled ? $task->location : null, __('sso.feed.onboarding', ['name' => $task->plan->employee_name], $locale)])),
                        $due ? 'warning' : 'neutral',
                        $this->taskPath($user, $task),
                        $scheduled && $task->duration_minutes !== null ? $start->addMinutes($task->duration_minutes) : null,
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The new employees who start on the day, in the plans the person can open.
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function starts(User $user, CarbonImmutable $day, string $locale): array
    {
        return Plan::query()->visibleTo($user)
            ->where('start_date', $day->toDateString())
            ->where('status', '!=', PlanStatus::Archived->value)
            ->orderBy('employee_name')->orderBy('id')->get()
            ->filter(fn (Plan $plan) => Gate::forUser($user)->allows('view', $plan))
            ->map(fn (Plan $plan) => [
                'sort' => [$day->getTimestamp(), 1, $plan->employee_name, $plan->id],
                'item' => $this->feedItem(
                    'plan:'.$plan->id.':start',
                    'agenda',
                    $day,
                    true,
                    __('sso.feed.starts', ['name' => $plan->employee_name], $locale),
                    implode(' · ', array_filter([$plan->job_title, $plan->team])),
                    'neutral',
                    route('plans.show', $plan, false),
                ),
            ])
            ->values()
            ->all();
    }

    /**
     * The tasks completed during the day, up to now, in the plans the person can open, with who completed them.
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function completed(User $user, CarbonImmutable $day, string $locale): array
    {
        $passed = self::passed($day);
        if ($passed === null) {
            return [];
        }

        return PlanTask::query()
            ->whereBetween('completed_at', $passed)
            ->whereHas('plan', fn (Builder $plan) => $plan->visibleTo($user))
            ->with(['plan', 'completedBy'])
            ->orderBy('completed_at')->orderBy('id')
            ->limit(self::MAX_FEED_ITEMS)
            ->get()
            ->filter(fn (PlanTask $task) => Gate::forUser($user)->allows('view', $task->plan))
            ->map(function (PlanTask $task) use ($day, $locale) {
                $at = ($task->completed_at ?? $day)->setTimezone($day->getTimezone());

                return [
                    'sort' => [$at->getTimestamp(), 0, $task->plan->employee_name, $task->id],
                    'item' => $this->feedItem(
                        'task:'.$task->id.':done',
                        'activity',
                        $at,
                        false,
                        __('sso.feed.done', ['title' => $task->title], $locale),
                        implode(' · ', array_filter([
                            __('sso.feed.onboarding', ['name' => $task->plan->employee_name], $locale),
                            $task->completedBy === null ? null : __('sso.feed.done_by', ['name' => $task->completedBy->name], $locale),
                        ])),
                        'good',
                        route('plans.show', $task->plan, false),
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /** The task's plan, or the My tasks page for a person who may not open the plan (a task assigned to them). */
    private function taskPath(User $user, PlanTask $task): string
    {
        return Gate::forUser($user)->allows('view', $task->plan) ? route('plans.show', $task->plan, false) : route('tasks.mine', [], false);
    }
}
