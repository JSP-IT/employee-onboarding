<?php

namespace App\Onboarding;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\Template;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Creates a plan and copies the stages and tasks of the chosen templates into it. */
final class PlanBuilder
{
    /**
     * @param  array{employee_name: string, employee_user_id?: int|null, job_title?: string|null, team?: string|null, start_date: string|CarbonImmutable, supervisor_id: int|null, welcome_message?: string|null}  $attributes
     * @param  iterable<Template>  $templates  in the order their stages are added
     * @param  array{source_app: string, source_id: string, source_url: string|null}|null  $source  the person of Staff Manager, who has one plan at most
     */
    public function create(array $attributes, iterable $templates, ?User $createdBy, ?array $source = null): Plan
    {
        return DB::transaction(function () use ($attributes, $templates, $createdBy, $source) {
            $plan = new Plan($attributes);
            $plan->status = PlanStatus::Active;
            $plan->created_by_id = $createdBy?->id;
            $plan->forceFill($source ?? []);
            $plan->save();

            foreach ($templates as $template) {
                $this->addTemplate($plan, $template);
            }

            return $plan;
        });
    }

    /** Copies a template's stages and tasks to the end of a plan, with deadlines from the plan's start date. */
    public function addTemplate(Plan $plan, Template $template): void
    {
        $template->loadMissing('stages.tasks');
        $position = $plan->nextStagePosition();

        foreach ($template->stages as $templateStage) {
            $stage = $plan->stages()->create([
                'name' => $templateStage->name,
                'description' => $templateStage->description,
                'position' => $position++,
            ]);

            // The stage's tasks are inserted with one statement.
            $now = $stage->freshTimestampString();
            $rows = [];
            foreach ($templateStage->tasks as $task) {
                $planTask = $stage->tasks()->make([
                    'title' => $task->title,
                    'instructions' => $task->instructions,
                    'resource_url' => $task->resource_url,
                    'kind' => $task->kind,
                    'responsible' => $task->responsible,
                    'responsible_user_id' => $task->responsible === Responsible::User ? $task->responsible_user_id : null,
                    'due_date' => WorkingDays::shift($plan->start_date, $task->due_offset),
                    'duration_minutes' => $task->duration_minutes,
                    'requires_confirmation' => $task->requires_confirmation,
                ]);
                $planTask->plan_id = $plan->id;
                // A specific person who has since been removed: the supervisor takes the task over.
                if ($planTask->responsible === Responsible::User && $planTask->responsible_user_id === null) {
                    $planTask->responsible = Responsible::Supervisor;
                }
                $rows[] = ['created_at' => $now, 'updated_at' => $now] + $planTask->getAttributes();
            }
            if ($rows !== []) {
                PlanTask::query()->insert($rows);
            }
        }
    }
}
