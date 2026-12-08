<?php

namespace App\Http\Controllers\Api;

use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/suite/feed: the person's day for the "Today" feed of the JSP-IT Business Suite dashboard (integration
 * contract 1). Agenda (see AgendaItems, shared with the agenda endpoint): the open tasks the person is responsible for
 * (as on the My tasks page) that are due on the day or scheduled during it, and the first days of the new employees
 * whose plans the person can open. Activity: the tasks completed during the day in the plans the person can open.
 */
class SuiteFeedController extends SuiteController
{
    use AgendaItems;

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

        return $this->feed($day, [...$this->agenda($user, $day, $day, $locale), ...$this->completed($user, $day, $locale)]);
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
}
