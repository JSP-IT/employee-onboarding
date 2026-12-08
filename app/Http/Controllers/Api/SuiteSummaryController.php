<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use App\Oidc\Settings;
use App\Onboarding\Progress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/suite/summary: the numbers that the JSP-IT Business Suite dashboard shows for this application (integration
 * contract 1). The caller sends the person's access token from the provider; the numbers are counted with the
 * person's own permissions, exactly as the dashboard and the My tasks page count them.
 */
class SuiteSummaryController extends SuiteController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->person($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        return $this->answer(['items' => $this->items($user, $this->locale($request))]);
    }

    /** @return list<array{id: string, label: string, value: int, tone: string, url: string}> */
    private function items(User $user, string $locale): array
    {
        $today = CarbonImmutable::today();
        // The same tasks as on the My tasks page: open tasks the person is responsible for in active plans.
        $mine = PlanTask::query()->assignedTo($user)->whereNull('completed_at');
        $open = (clone $mine)->count();
        $overdue = (clone $mine)->where('due_date', '<', $today->toDateString())->count();

        $base = Settings::baseUrl();
        $item = fn (string $id, int $value, string $tone, string $path) => [
            'id' => $id,
            'label' => __('sso.summary.'.$id, [], $locale),
            'value' => $value,
            'tone' => $value === 0 ? 'neutral' : $tone,
            'url' => $base.$path,
        ];
        $items = [
            $item('my_open_tasks', $open, 'neutral', route('tasks.mine', [], false)),
            $item('my_overdue_tasks', $overdue, 'danger', route('tasks.mine', [], false)),
        ];

        if (! $user->canSupervise()) {
            // The employee confirms the completed tasks of their own plan on their dashboard.
            $toConfirm = PlanTask::query()->whereNotNull('completed_at')->where('requires_confirmation', true)->whereNull('confirmed_at')
                ->whereHas('plan', fn (Builder $plan) => $plan->where('employee_user_id', $user->id)->where('status', '!=', PlanStatus::Archived->value))
                ->count();
            $items[] = $item('to_confirm', $toConfirm, 'warning', route('dashboard', [], false));

            return $items;
        }

        // The same plans and tasks as on the supervisor dashboard: the active plans the person may see.
        $active = Plan::query()->visibleTo($user)->status(PlanStatus::Active)->with('tasks')->get();
        $tasks = $active->flatMap(fn (Plan $plan) => $plan->tasks);
        $plans = route('plans.index', ['status' => 'active'], false);
        $items[] = $item('overdue_tasks', Progress::of($tasks, $today)->overdue, 'danger', $plans);
        $items[] = $item('active_plans', $active->count(), 'neutral', $plans);

        return $items;
    }
}
