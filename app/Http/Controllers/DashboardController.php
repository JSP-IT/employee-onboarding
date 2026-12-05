<?php

namespace App\Http\Controllers;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Onboarding\Progress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $today = CarbonImmutable::today();
        $dueSoonDays = Setting::current()->due_soon_days;

        $myTasks = PlanTask::query()->assignedTo($user)->whereNull('completed_at')
            ->with(['plan.supervisor', 'responsibleUser'])->orderBy('due_date')->limit(8)->get();
        $ownPlans = $user->ownPlans()->where('status', '!=', PlanStatus::Archived->value)->with(['tasks.responsibleUser', 'tasks.completedBy', 'tasks.confirmedBy', 'supervisor'])->orderByDesc('start_date')->get();

        if (! $user->canSupervise()) {
            return view('dashboard.employee', compact('ownPlans', 'myTasks', 'today', 'dueSoonDays'));
        }

        $active = Plan::query()->visibleTo($user)->status(PlanStatus::Active)
            ->with(['tasks', 'supervisor'])->orderBy('start_date')->get();
        $allTasks = $active->flatMap(fn (Plan $plan) => $plan->tasks->each(fn (PlanTask $task) => $task->setRelation('plan', $plan)));
        $totals = Progress::of($allTasks, $today);
        $awaiting = $allTasks->filter(fn (PlanTask $task) => $task->needsConfirmation())->count();

        return view('dashboard.supervisor', [
            'active' => $active,
            // The sidebar shows the five most urgent; the rest are in My tasks.
            'myTasks' => $myTasks->take(5),
            'ownPlans' => $ownPlans,
            'today' => $today,
            'dueSoonDays' => $dueSoonDays,
            'stats' => [
                'active' => $active->count(),
                'overdue' => $totals->overdue,
                'awaiting' => $awaiting,
                'starting' => $active->filter(fn (Plan $plan) => $plan->start_date->betweenIncluded($today, $today->addDays(30)))->count(),
            ],
            'recentlyCompleted' => Plan::query()->visibleTo($user)->status(PlanStatus::Completed)
                ->orderByDesc('completed_at')->limit(5)->get(),
        ]);
    }
}
