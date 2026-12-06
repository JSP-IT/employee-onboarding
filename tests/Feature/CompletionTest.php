<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Enums\TaskStatus;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_completing_every_task_completes_the_plan_and_reopening_reactivates_it(): void
    {
        $this->travelTo('2026-12-10 12:00');
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $tasks = $plan->tasks()->get()->keyBy('title');

        $this->actingAs($supervisor)->post(route('tasks.complete', $tasks['Prepare the workstation']), ['completion_note' => 'Desk 12'])->assertRedirect();
        $this->actingAs($supervisor)->post(route('tasks.complete', $tasks['Tour of the premises']))->assertRedirect();
        $this->assertSame(PlanStatus::Active, $plan->fresh()->status);

        // The employee completes a task that asks for confirmation: their own completion confirms it.
        $this->actingAs($employee)->post(route('tasks.complete', $tasks['Read the handbook']))->assertRedirect();
        $handbook = $tasks['Read the handbook']->fresh();
        $this->assertSame($employee->id, $handbook->confirmed_by_id);
        $this->assertSame(TaskStatus::Done, $handbook->status());

        $plan->refresh();
        $this->assertSame(PlanStatus::Completed, $plan->status);
        $this->assertNotNull($plan->completed_at);
        $this->assertSame('Desk 12', $tasks['Prepare the workstation']->fresh()->completion_note);
        $this->assertSame(100, $plan->progress()->percent());

        $this->actingAs($supervisor)->post(route('tasks.reopen', $tasks['Tour of the premises']))->assertRedirect();
        $this->assertSame(PlanStatus::Active, $plan->fresh()->status);
        $this->assertNull($plan->fresh()->completed_at);
        $this->assertNull($tasks['Tour of the premises']->fresh()->completed_by_id);
    }

    public function test_a_completion_waits_for_the_employees_confirmation(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        foreach ($plan->tasks as $task) {
            $this->actingAs($supervisor)->post(route('tasks.complete', $task))->assertRedirect();
        }

        $plan->refresh();
        $this->assertSame(PlanStatus::Active, $plan->status, 'the handbook still needs the employee\'s confirmation');
        $this->assertSame(1, $plan->progress()->awaitingConfirmation);
        $this->assertSame(66, $plan->progress()->percent());
        $this->actingAs($employee)->get(route('plans.show', $plan))->assertSee(__('plans.tasks.confirm_text'));

        $this->actingAs($employee)->post(route('tasks.confirm', $plan->tasks()->where('requires_confirmation', true)->sole()))->assertRedirect();
        $this->assertSame(PlanStatus::Completed, $plan->fresh()->status);
    }

    public function test_a_task_cannot_be_completed_twice_and_notes_are_limited(): void
    {
        $supervisor = $this->supervisor();
        $task = $this->plan($supervisor)->tasks()->firstOrFail();

        $this->actingAs($supervisor)->post(route('tasks.complete', $task), ['completion_note' => str_repeat('x', 501)])->assertSessionHasErrors('completion_note');
        $this->actingAs($supervisor)->post(route('tasks.complete', $task))->assertRedirect();
        $first = $task->fresh()->completed_at;
        $this->travel(1)->hours();
        $this->actingAs($supervisor)->post(route('tasks.complete', $task))->assertForbidden();
        $this->assertEquals($first, $task->fresh()->completed_at);
    }

    public function test_adding_a_task_to_a_completed_plan_makes_it_active_again(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, null, [], $this->template('Short', ['Only' => [['Single task', 'supervisor', 0]]]));
        $this->actingAs($supervisor)->post(route('tasks.complete', $plan->tasks()->sole()));
        $this->assertSame(PlanStatus::Completed, $plan->fresh()->status);

        $this->actingAs($supervisor)->post(route('plans.tasks.store', $plan), [
            'plan_stage_id' => $plan->stages()->sole()->id, 'title' => 'Follow-up', 'kind' => 'task', 'responsible' => 'supervisor', 'due_date' => '2027-02-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame(PlanStatus::Active, $plan->fresh()->status);
    }

    public function test_archiving_and_restoring_keep_the_completion(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, null, [], $this->template('Short', ['Only' => [['Single task', 'supervisor', 0]]]));
        $this->actingAs($supervisor)->post(route('tasks.complete', $plan->tasks()->sole()));

        $this->actingAs($supervisor)->post(route('plans.archive', $plan))->assertRedirect();
        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);
        $this->assertNotNull($plan->fresh()->archived_at);
        $this->actingAs($supervisor)->get(route('dashboard'))->assertDontSee($plan->employee_name);

        $this->actingAs($supervisor)->post(route('plans.restore', $plan))->assertRedirect();
        $this->assertSame(PlanStatus::Completed, $plan->fresh()->status);
        $this->assertNull($plan->fresh()->archived_at);
    }

    public function test_dashboard_and_my_tasks_show_the_work_in_progress(): void
    {
        $this->travelTo('2026-12-09 08:00');
        $supervisor = $this->supervisor();
        $employee = $this->employee(['name' => 'Nora Newcomer']);
        $plan = $this->plan($supervisor, $employee, ['welcome_message' => 'Great to have you here!']);

        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()
            ->assertSee('Nora Newcomer')
            ->assertSee('Prepare the workstation')
            ->assertSee(__('plans.overdue_count', ['count' => 2]));

        $this->actingAs($employee)->get(route('dashboard'))->assertOk()
            ->assertSee('Great to have you here!')
            ->assertSee('Read the handbook')
            ->assertSee(__('dashboard.employee.view_plan'));

        $this->actingAs($employee)->get(route('tasks.mine'))->assertOk()->assertSee('Read the handbook')->assertDontSee('Prepare the workstation');
        $this->actingAs($employee)->post(route('tasks.complete', $plan->tasks()->where('title', 'Read the handbook')->sole()), ['return' => 'mine'])
            ->assertRedirect(route('tasks.mine'));
        $this->actingAs($employee)->get(route('tasks.mine'))->assertSee(__('plans.my_tasks.completed'))->assertSee('Read the handbook');
    }

    public function test_the_employee_dashboard_without_a_plan(): void
    {
        $this->actingAs($this->employee())->get(route('dashboard'))->assertOk()->assertSee(__('dashboard.employee.no_plan'));
        $this->assertSame(0, Plan::query()->count());
    }
}
