<?php

namespace App\Http\Controllers;

use App\Models\PlanTask;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The tasks a user is responsible for in all active plans, and what they have recently completed. */
class MyTasksController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('tasks.mine', [
            'open' => PlanTask::query()->assignedTo($user)->whereNull('completed_at')
                ->with(['plan.supervisor', 'responsibleUser'])->orderBy('due_date')->orderBy('id')->get(),
            'completed' => PlanTask::query()->where('completed_by_id', $user->id)->where('completed_at', '>=', now()->subDays(30))
                ->with('plan')->orderByDesc('completed_at')->limit(20)->get(),
            'today' => CarbonImmutable::today(),
            'dueSoonDays' => Setting::current()->due_soon_days,
        ]);
    }
}
