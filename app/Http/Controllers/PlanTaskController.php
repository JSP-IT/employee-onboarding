<?php

namespace App\Http\Controllers;

use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use App\Onboarding\TaskCompletion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlanTaskController extends Controller
{
    public function create(Request $request, Plan $plan): View
    {
        Gate::authorize('update', $plan);
        $task = new PlanTask([
            'kind' => TaskKind::Task,
            'responsible' => Responsible::Employee,
            'due_date' => $plan->start_date,
            'plan_stage_id' => $request->integer('stage') ?: null,
        ]);
        $task->setRelation('plan', $plan);

        return view('plans.task-form', ['plan' => $plan, 'task' => $task] + $this->options($plan));
    }

    public function store(Request $request, Plan $plan): RedirectResponse
    {
        Gate::authorize('update', $plan);
        $data = $this->validated($request, $plan);

        DB::transaction(function () use ($plan, $data) {
            $task = new PlanTask($data);
            $task->plan_id = $plan->id;
            $task->save();
            TaskCompletion::refreshStatus($plan);
        });

        return redirect()->to(route('plans.show', $plan).'#stage-'.$data['plan_stage_id'])->with('status', __('plans.tasks.created'));
    }

    public function edit(PlanTask $task): View
    {
        Gate::authorize('update', $task);

        return view('plans.task-form', ['plan' => $task->plan, 'task' => $task] + $this->options($task->plan));
    }

    public function update(Request $request, PlanTask $task): RedirectResponse
    {
        Gate::authorize('update', $task);
        $data = $this->validated($request, $task->plan);

        DB::transaction(function () use ($task, $data) {
            $task->update($data);
            // A task that no longer asks for confirmation does not wait for one.
            if (! $task->requires_confirmation && $task->confirmed_at !== null) {
                $task->forceFill(['confirmed_at' => null, 'confirmed_by_id' => null])->save();
            }
            TaskCompletion::refreshStatus($task->plan);
        });

        return redirect()->to(route('plans.show', $task->plan).'#task-'.$task->id)->with('status', __('plans.tasks.updated'));
    }

    public function destroy(PlanTask $task): RedirectResponse
    {
        Gate::authorize('delete', $task);
        $plan = $task->plan;
        DB::transaction(function () use ($task, $plan) {
            $task->delete();
            TaskCompletion::refreshStatus($plan);
        });

        return redirect()->route('plans.show', $plan)->with('status', __('plans.tasks.deleted'));
    }

    public function complete(Request $request, PlanTask $task, TaskCompletion $completion): RedirectResponse
    {
        Gate::authorize('complete', $task);
        $note = $request->validate(['completion_note' => ['nullable', 'string', 'max:500']])['completion_note'] ?? null;
        $completion->complete($task, $request->user(), $note);

        return $this->back($request, $task, __('plans.tasks.completed'));
    }

    public function reopen(Request $request, PlanTask $task, TaskCompletion $completion): RedirectResponse
    {
        Gate::authorize('reopen', $task);
        $completion->reopen($task);

        return $this->back($request, $task, __('plans.tasks.reopened'));
    }

    public function confirm(Request $request, PlanTask $task, TaskCompletion $completion): RedirectResponse
    {
        Gate::authorize('confirm', $task);
        $completion->confirm($task, $request->user());

        return $this->back($request, $task, __('plans.tasks.confirmed'));
    }

    /** Back to the page the action was started from (the plan, the dashboard or My tasks), at the task. */
    private function back(Request $request, PlanTask $task, string $message): RedirectResponse
    {
        $target = match ($request->input('return')) {
            'dashboard' => route('dashboard'),
            'mine' => route('tasks.mine'),
            default => Gate::allows('view', $task->plan) ? route('plans.show', $task->plan).'#task-'.$task->id : route('tasks.mine'),
        };

        return redirect()->to($target)->with('status', $message);
    }

    /** @return array<string, mixed> */
    private function options(Plan $plan): array
    {
        return [
            'stages' => $plan->stages()->pluck('name', 'id'),
            'users' => User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Plan $plan): array
    {
        $data = $request->validate([
            'plan_stage_id' => ['required', 'integer', Rule::exists('plan_stages', 'id')->where('plan_id', $plan->id)],
            'title' => ['required', 'string', 'max:200'],
            'kind' => ['required', Rule::enum(TaskKind::class)],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'resource_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'responsible' => ['required', Rule::enum(Responsible::class)],
            'responsible_user_id' => ['nullable', 'required_if:responsible,user', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'due_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'scheduled_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'location' => ['nullable', 'string', 'max:200'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'requires_confirmation' => ['boolean'],
        ]);
        $data['requires_confirmation'] = $request->boolean('requires_confirmation');
        if ($data['responsible'] !== Responsible::User->value) {
            $data['responsible_user_id'] = null;
        }
        if ($data['kind'] === TaskKind::Task->value) {
            $data['scheduled_at'] = $data['location'] = $data['duration_minutes'] = null;
        }

        return $data;
    }
}
