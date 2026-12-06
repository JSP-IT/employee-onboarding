<?php

namespace Tests;

use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\Template;
use App\Models\User;
use App\Onboarding\PlanBuilder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Pages render without built assets, so the tests do not depend on "npm run build".
        $this->withoutVite();
    }

    protected function admin(array $attributes = []): User
    {
        return User::factory()->admin()->create($attributes);
    }

    protected function supervisor(array $attributes = []): User
    {
        return User::factory()->supervisor()->create($attributes);
    }

    protected function employee(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    /**
     * A template with one stage per key of $stages; each task is [title, responsible, working-day offset, options].
     *
     * @param  array<string, list<array{0: string, 1: string, 2: int, 3?: array<string, mixed>}>>  $stages
     */
    protected function template(string $name = 'First day', array $stages = []): Template
    {
        $stages = $stages ?: ['Welcome' => [
            ['Prepare the workstation', 'supervisor', -2],
            ['Tour of the premises', 'supervisor', 0, ['kind' => TaskKind::Session, 'duration_minutes' => 30]],
            ['Read the handbook', 'employee', 2, ['requires_confirmation' => true]],
        ]];
        $template = Template::query()->create(['name' => $name, 'is_active' => true]);
        $position = 1;
        foreach ($stages as $stageName => $tasks) {
            $stage = $template->stages()->create(['name' => $stageName, 'position' => $position++]);
            foreach ($tasks as $task) {
                $responsible = Responsible::tryFrom($task[1]) ?? Responsible::User;
                $stage->tasks()->create(($task[3] ?? []) + [
                    'title' => $task[0],
                    'responsible' => $responsible,
                    'responsible_user_id' => $responsible === Responsible::User ? (int) $task[1] : null,
                    'due_offset' => $task[2],
                ]);
            }
        }

        return $template;
    }

    /** @param  array<string, mixed>  $attributes */
    protected function plan(User $supervisor, ?User $employee = null, array $attributes = [], ?Template $template = null): Plan
    {
        return (new PlanBuilder)->create($attributes + [
            'employee_name' => $employee->name ?? 'Nora Newcomer',
            'employee_user_id' => $employee?->id,
            'start_date' => '2026-12-07',
            'supervisor_id' => $supervisor->id,
        ], [$template ?? $this->template()], $supervisor);
    }
}
