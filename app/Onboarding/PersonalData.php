<?php

namespace App\Onboarding;

use App\Models\Plan;
use App\Models\PlanBooking;
use App\Models\PlanDocument;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonInterface;

/** Builds the machine-readable copies of the personal data the application holds about a plan or a user. */
final class PersonalData
{
    /** @return array<string, mixed> */
    public static function plan(Plan $plan): array
    {
        $plan->loadMissing(['stages.tasks.completedBy', 'stages.tasks.confirmedBy', 'stages.tasks.responsibleUser', 'supervisor', 'employee']);

        return [
            'id' => $plan->id,
            'employee_name' => $plan->employee_name,
            'employee_account' => $plan->employee?->email,
            'job_title' => $plan->job_title,
            'team' => $plan->team,
            'start_date' => $plan->start_date->toDateString(),
            'person_in_another_app' => $plan->source_id === null ? null : ['app' => $plan->source_app, 'id' => $plan->source_id, 'url' => $plan->source_url],
            'supervisor' => $plan->supervisor?->name,
            'welcome_message' => $plan->welcome_message,
            'status' => $plan->status->value,
            'completed_at' => self::time($plan->completed_at),
            'archived_at' => self::time($plan->archived_at),
            'created_at' => self::time($plan->created_at),
            'stages' => $plan->stages->map(fn ($stage) => [
                'name' => $stage->name,
                'tasks' => $stage->tasks->map(fn (PlanTask $task) => [
                    'title' => $task->title,
                    'kind' => $task->kind->value,
                    'responsible' => $task->responsible->value,
                    'responsible_user' => $task->responsibleUser?->name,
                    'due_date' => $task->due_date->toDateString(),
                    'scheduled_at' => self::time($task->scheduled_at),
                    'location' => $task->location,
                    'completed_at' => self::time($task->completed_at),
                    'completed_by' => $task->completedBy?->name,
                    'completion_note' => $task->completion_note,
                    'requires_confirmation' => $task->requires_confirmation,
                    'confirmed_at' => self::time($task->confirmed_at),
                    'confirmed_by' => $task->confirmedBy?->name,
                ])->all(),
            ])->all(),
            // Desks and rooms booked from Office Booking for the first days.
            'workspace_bookings' => $plan->bookings()->with('bookedBy')->get()->map(fn (PlanBooking $booking) => [
                'date' => $booking->date->toDateString(),
                'resource' => $booking->resource_name,
                'type' => $booking->resource_type,
                'status' => $booking->status,
                'booked_by' => $booking->bookedBy?->name,
                'url' => $booking->url,
            ])->all(),
            // The newcomer's expiring documents followed in Document Expiry Tracker.
            'expiring_documents' => $plan->documents()->with('addedBy')->get()->map(fn (PlanDocument $document) => [
                'title' => $document->title,
                'app' => $document->app,
                'status' => $document->status,
                'expiry_date' => $document->expiry_on?->toDateString(),
                'renewed_on' => $document->renewed_on?->toDateString(),
                'added_by' => $document->addedBy?->name,
                'added_at' => self::time($document->added_at),
                'url' => $document->url,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function user(User $user): array
    {
        $user = $user->fresh() ?? $user;
        $completed = PlanTask::query()->with('plan')->where('completed_by_id', $user->id)->orWhere('confirmed_by_id', $user->id)->get();

        return [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'language' => $user->locale,
                'active' => $user->is_active,
                'single_sign_on_subject' => $user->oidc_subject,
                'last_login_at' => self::time($user->last_login_at),
                'created_at' => self::time($user->created_at),
            ],
            'own_onboarding_plans' => $user->ownPlans()->get()->map(fn (Plan $plan) => self::plan($plan))->all(),
            'supervised_plans' => $user->supervisedPlans()->orderBy('start_date')->get()
                ->map(fn (Plan $plan) => ['id' => $plan->id, 'employee_name' => $plan->employee_name, 'start_date' => $plan->start_date->toDateString(), 'status' => $plan->status->value])->all(),
            'task_records' => $completed->map(fn (PlanTask $task) => [
                'plan_id' => $task->plan_id,
                'task' => $task->title,
                'completed_at' => $task->completed_by_id === $user->id ? self::time($task->completed_at) : null,
                'confirmed_at' => $task->confirmed_by_id === $user->id ? self::time($task->confirmed_at) : null,
            ])->values()->all(),
        ];
    }

    private static function time(?CarbonInterface $time): ?string
    {
        return $time?->toIso8601String();
    }
}
