<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_employees_only_reach_their_own_plan_and_tasks(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $own = $this->plan($supervisor, $employee);
        $other = $this->plan($supervisor, $this->employee());

        $this->actingAs($employee);
        $this->get(route('plans.show', $own))->assertOk();
        $this->get(route('plans.report', $own))->assertOk();
        $this->get(route('plans.show', $other))->assertForbidden();
        $this->get(route('plans.report', $other))->assertForbidden();
        $this->get(route('plans.index'))->assertForbidden();
        $this->get(route('plans.create'))->assertForbidden();
        $this->get(route('plans.edit', $own))->assertForbidden();
        $this->get(route('templates.index'))->assertForbidden();
        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('settings'))->assertForbidden();
        $this->get(route('plans.data', $own))->assertForbidden();
        $this->delete(route('plans.destroy', $own))->assertForbidden();
        $this->post(route('plans.archive', $own))->assertForbidden();
    }

    public function test_employees_complete_their_own_tasks_but_not_the_supervisors(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $employeeTask = $plan->tasks()->where('responsible', 'employee')->firstOrFail();
        $supervisorTask = $plan->tasks()->where('responsible', 'supervisor')->firstOrFail();

        $this->actingAs($employee)->post(route('tasks.complete', $supervisorTask))->assertForbidden();
        $this->actingAs($employee)->post(route('tasks.complete', $employeeTask))->assertRedirect();
        $this->assertNotNull($employeeTask->fresh()->completed_at);

        $this->actingAs($employee)->get(route('tasks.edit', $employeeTask))->assertForbidden();
        $this->actingAs($employee)->delete(route('tasks.destroy', $employeeTask))->assertForbidden();
        $this->actingAs($employee)->post(route('plans.tasks.store', $plan), ['title' => 'x'])->assertForbidden();
    }

    public function test_supervisors_see_and_manage_only_the_plans_they_supervise(): void
    {
        $mine = $this->supervisor();
        $theirs = $this->supervisor();
        $myPlan = $this->plan($mine, null, ['employee_name' => 'Mine Person']);
        $theirPlan = $this->plan($theirs, null, ['employee_name' => 'Their Person']);

        $this->actingAs($mine)->get(route('plans.index'))->assertOk()->assertSee('Mine Person')->assertDontSee('Their Person');
        $this->actingAs($mine)->get(route('plans.show', $theirPlan))->assertForbidden();
        $this->actingAs($mine)->put(route('plans.update', $theirPlan), ['employee_name' => 'X'])->assertForbidden();
        $this->actingAs($mine)->post(route('tasks.complete', $theirPlan->tasks()->firstOrFail()))->assertForbidden();
        $this->actingAs($mine)->get(route('plans.edit', $myPlan))->assertOk();
        $this->actingAs($mine)->get(route('templates.index'))->assertOk();
        $this->actingAs($mine)->get(route('users.index'))->assertForbidden();
        $this->actingAs($mine)->get(route('plans.data', $myPlan))->assertForbidden();
        $this->actingAs($mine)->delete(route('plans.destroy', $myPlan))->assertForbidden();
    }

    public function test_a_supervisor_cannot_hand_a_plan_to_another_supervisor_but_an_administrator_can(): void
    {
        $supervisor = $this->supervisor();
        $other = $this->supervisor();
        $input = ['employee_name' => 'New Person', 'start_date' => '2027-01-04', 'supervisor_id' => $other->id];

        $this->actingAs($supervisor)->post(route('plans.store'), $input)->assertSessionHasErrors('supervisor_id');
        $this->actingAs($this->admin())->post(route('plans.store'), $input)->assertSessionHasNoErrors();
        $this->assertSame($other->id, Plan::query()->sole()->supervisor_id);
    }

    public function test_administrators_see_every_plan(): void
    {
        $plan = $this->plan($this->supervisor(), null, ['employee_name' => 'Somebody Else']);

        $this->actingAs($this->admin())->get(route('plans.index'))->assertSee('Somebody Else');
        $this->actingAs($this->admin())->get(route('plans.show', $plan))->assertOk();
    }

    public function test_a_person_responsible_for_a_task_completes_it_without_seeing_the_plan(): void
    {
        $it = $this->employee(['name' => 'Ian IT']);
        $supervisor = $this->supervisor();
        $template = $this->template('IT', ['Accounts' => [['Create the account', (string) $it->id, -3]]]);
        $plan = $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer'], $template);
        $task = $plan->tasks()->sole();

        $this->actingAs($it)->get(route('tasks.mine'))->assertOk()->assertSee('Create the account')->assertSee('Nora Newcomer');
        $this->actingAs($it)->get(route('plans.show', $plan))->assertForbidden();
        $this->actingAs($it)->post(route('tasks.complete', $task))->assertRedirect(route('tasks.mine'));
        $this->assertSame($it->id, $task->fresh()->completed_by_id);
        $this->actingAs($it)->post(route('tasks.reopen', $task))->assertRedirect();
        $this->assertNull($task->fresh()->completed_at);
    }

    public function test_only_the_employee_confirms_unless_they_have_no_account(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $withAccount = $this->plan($supervisor, $employee);
        $withoutAccount = $this->plan($supervisor);

        foreach ([$withAccount, $withoutAccount] as $plan) {
            $task = $plan->tasks()->where('requires_confirmation', true)->sole();
            $this->actingAs($supervisor)->post(route('tasks.complete', $task))->assertRedirect();
        }

        $task = $withAccount->tasks()->where('requires_confirmation', true)->sole();
        $this->actingAs($supervisor)->post(route('tasks.confirm', $task))->assertForbidden();
        $this->actingAs($employee)->post(route('tasks.confirm', $task))->assertRedirect();
        $this->assertSame($employee->id, $task->fresh()->confirmed_by_id);
        $this->actingAs($employee)->post(route('tasks.confirm', $task))->assertForbidden();

        $task = $withoutAccount->tasks()->where('requires_confirmation', true)->sole();
        $this->actingAs($this->supervisor())->post(route('tasks.confirm', $task))->assertForbidden();
        $this->actingAs($supervisor)->post(route('tasks.confirm', $task))->assertRedirect();
        $this->assertSame($supervisor->id, $task->fresh()->confirmed_by_id);
    }

    public function test_archived_plans_are_read_only(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $this->actingAs($supervisor)->post(route('plans.archive', $plan))->assertRedirect();
        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);
        $task = PlanTask::query()->where('plan_id', $plan->id)->where('responsible', 'employee')->firstOrFail();

        $this->actingAs($supervisor)->get(route('plans.edit', $plan))->assertForbidden();
        $this->actingAs($supervisor)->post(route('tasks.complete', $task))->assertForbidden();
        $this->actingAs($employee)->post(route('tasks.complete', $task))->assertForbidden();
        $this->actingAs($supervisor)->get(route('plans.show', $plan))->assertOk()->assertSee(__('plans.archived_notice'));
        $this->actingAs($supervisor)->post(route('plans.restore', $plan))->assertRedirect();
        $this->assertSame(PlanStatus::Active, $plan->fresh()->status);
    }

    public function test_a_supervisor_who_becomes_an_employee_loses_access_to_management(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $supervisor->update(['role' => 'employee']);

        $this->actingAs($supervisor)->get(route('plans.show', $plan))->assertForbidden();
        $this->actingAs($supervisor)->get(route('templates.index'))->assertForbidden();
    }

    public function test_tasks_of_another_plan_cannot_be_moved_into_a_plan(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $foreignStage = $this->plan($this->supervisor())->stages()->firstOrFail();

        $this->actingAs($supervisor)->post(route('plans.tasks.store', $plan), [
            'plan_stage_id' => $foreignStage->id, 'title' => 'Sneaky', 'kind' => 'task', 'responsible' => 'employee', 'due_date' => '2026-12-08',
        ])->assertSessionHasErrors('plan_stage_id');
    }
}
