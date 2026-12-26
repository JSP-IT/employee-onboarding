<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanStatus;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The agenda items of the feed (one day) and of the agenda endpoint (a range of days), so that both give the same
 * items with the same ids: the open tasks the person is responsible for (as on the My tasks page) that are due on
 * one of the days or scheduled during them, and the first days of the new employees whose plans the person can open.
 *
 * With everything (`scope=all`, and always in the feed) also what the app counts for the person besides: the others' open
 * tasks in the onboardings on the supervisor dashboard, and the done tasks that wait for the person's confirmation. The
 * summary counts with the same queries (PlanTask::assignedTo, followedBy and toBeConfirmedBy).
 *
 * A task is one item, with the id `task:<id>`, on the day it is due or at its time when it is scheduled during the
 * same day. A task scheduled on another day than its deadline is at its time with that id, and its deadline is an
 * all-day item `task:<id>:due`, so the ids stay unique over the days.
 *
 * @phpstan-require-extends SuiteController
 */
trait AgendaItems
{
    /**
     * The agenda of the days from $from to $to (the starts of the days, in the requested time zone).
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    protected function agenda(User $user, CarbonImmutable $from, CarbonImmutable $to, string $locale, bool $everything): array
    {
        return [
            ...$this->tasks($user, $from, $to, $locale, $everything),
            ...$this->starts($user, $from, $to, $locale),
            ...($everything ? $this->confirmations($user, $from, $to, $locale) : []),
        ];
    }

    /**
     * The person's open tasks in active plans, or with $everything also the others' that the person follows, that are due
     * on one of the days (all day) or scheduled during them (at their time). An open task stays on its day, as `danger`
     * when the day has passed.
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function tasks(User $user, CarbonImmutable $from, CarbonImmutable $to, string $locale, bool $everything): array
    {
        $zone = $from->getTimezone();
        $first = $from->toDateString();
        $last = $to->toDateString();
        $during = [self::stored($from), self::stored($to->addDay()->subSecond())];
        $tasks = PlanTask::query()->whereNull('completed_at')
            ->where(fn (Builder $q) => $q->assignedTo($user)->when($everything, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->followedBy($user))))
            ->where(fn (Builder $q) => $q->whereBetween('due_date', [$first, $last])->orWhereBetween('scheduled_at', $during))
            ->with(['plan.supervisor', 'responsibleUser'])->orderBy('id')->get();

        $today = CarbonImmutable::today()->toDateString();
        $rows = [];
        foreach ($tasks as $task) {
            $due = $task->due_date->toDateString();
            $scheduled = $task->scheduled_at?->setTimezone($zone);
            $on = $scheduled?->toDateString();
            $mine = $task->responsibleUserId() === $user->id;
            $onboarding = __('sso.feed.onboarding', ['name' => $task->plan->employee_name], $locale);
            if (! $mine) {
                $onboarding .= ' · '.__('sso.feed.responsible', ['name' => $task->responsibleName($locale)], $locale);
            }
            $deadline = $due < $today ? 'danger' : 'warning';
            $path = $this->taskPath($user, $task);

            if ($scheduled !== null && $on >= $first && $on <= $last) {
                $rows[] = [
                    'sort' => [$scheduled->getTimestamp(), 0, $task->plan->employee_name, $task->id],
                    'item' => $this->feedItem(
                        'task:'.$task->id,
                        'agenda',
                        $scheduled,
                        false,
                        __('sso.feed.'.($task->kind === TaskKind::Training ? 'training' : 'session'), ['title' => $task->title], $locale),
                        implode(' · ', array_filter([$task->location, $onboarding])),
                        $on === $due ? $deadline : 'neutral',
                        $path,
                        $mine,
                        $task->duration_minutes !== null ? $scheduled->addMinutes($task->duration_minutes) : null,
                    ),
                ];
            }
            if ($due >= $first && $due <= $last && $on !== $due) {
                $day = CarbonImmutable::parse($due, $zone)->startOfDay();
                $rows[] = [
                    'sort' => [$day->getTimestamp(), 0, $task->plan->employee_name, $task->id],
                    'item' => $this->feedItem(
                        'task:'.$task->id.($scheduled === null ? '' : ':due'),
                        'agenda',
                        $day,
                        true,
                        __('sso.feed.due', ['title' => $task->title], $locale),
                        $onboarding,
                        $deadline,
                        $path,
                        $mine,
                    ),
                ];
            }
        }

        return $rows;
    }

    /**
     * The new employees who start on one of the days, in the plans the person can open.
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function starts(User $user, CarbonImmutable $from, CarbonImmutable $to, string $locale): array
    {
        return Plan::query()->visibleTo($user)
            ->whereBetween('start_date', [$from->toDateString(), $to->toDateString()])
            ->where('status', '!=', PlanStatus::Archived->value)
            ->orderBy('start_date')->orderBy('employee_name')->orderBy('id')->get()
            ->filter(fn (Plan $plan) => Gate::forUser($user)->allows('view', $plan))
            ->map(function (Plan $plan) use ($user, $from, $locale) {
                $day = CarbonImmutable::parse($plan->start_date->toDateString(), $from->getTimezone())->startOfDay();

                return [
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
                        in_array($user->id, [$plan->employee_user_id, $plan->supervisor_id], true),
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The done tasks that wait for the person's confirmation, all day on the day they were marked done.
     *
     * @return list<array{sort: array<int, int|string>, item: array<string, mixed>}>
     */
    private function confirmations(User $user, CarbonImmutable $from, CarbonImmutable $to, string $locale): array
    {
        return PlanTask::query()->toBeConfirmedBy($user)
            ->whereBetween('completed_at', [self::stored($from), self::stored($to->addDay()->subSecond())])
            ->with(['plan', 'completedBy'])->orderBy('id')->get()
            ->map(function (PlanTask $task) use ($user, $from, $locale) {
                $day = ($task->completed_at ?? $from)->setTimezone($from->getTimezone())->startOfDay();

                return [
                    'sort' => [$day->getTimestamp(), 0, $task->plan->employee_name, $task->id],
                    'item' => $this->feedItem(
                        'task:'.$task->id.':confirm',
                        'agenda',
                        $day,
                        true,
                        __('sso.feed.confirm', ['title' => $task->title], $locale),
                        implode(' · ', array_filter([
                            __('sso.feed.onboarding', ['name' => $task->plan->employee_name], $locale),
                            $task->completedBy === null ? null : __('sso.feed.done_by', ['name' => $task->completedBy->name], $locale),
                        ])),
                        'warning',
                        $this->taskPath($user, $task),
                        true,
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
