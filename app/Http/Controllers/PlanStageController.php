<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\PlanStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PlanStageController extends Controller
{
    public function store(Request $request, Plan $plan): RedirectResponse
    {
        Gate::authorize('update', $plan);
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:1000']]);
        $stage = $plan->stages()->create($data + ['position' => $plan->nextStagePosition()]);

        return redirect()->to(route('plans.show', $plan).'#stage-'.$stage->id)->with('status', __('plans.stages.created'));
    }

    public function update(Request $request, PlanStage $stage): RedirectResponse
    {
        Gate::authorize('update', $stage->plan);
        $stage->update($request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:1000']]));

        return redirect()->to(route('plans.show', $stage->plan).'#stage-'.$stage->id)->with('status', __('plans.stages.updated'));
    }

    public function destroy(PlanStage $stage): RedirectResponse
    {
        Gate::authorize('update', $stage->plan);
        if ($stage->tasks()->exists()) {
            throw ValidationException::withMessages(['stage' => __('plans.stages.not_empty')]);
        }
        $stage->delete();

        return redirect()->route('plans.show', $stage->plan)->with('status', __('plans.stages.deleted'));
    }
}
