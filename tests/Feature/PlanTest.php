<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_supervisor_creates_a_plan_from_templates_with_working_day_deadlines(): void
    {
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $it = $this->employee();
        $firstDay = $this->template('A first day');
        $itTemplate = $this->template('B IT', ['Before the start' => [['Order a laptop', (string) $it->id, -10]], 'First week' => [['Security training', 'employee', 5]]]);

        $this->actingAs($supervisor)->post(route('plans.store'), [
            'employee_name' => 'Nora Newcomer', 'employee_user_id' => $employee->id, 'job_title' => 'Accountant', 'team' => 'Finance',
            'start_date' => '2026-12-07', 'supervisor_id' => $supervisor->id, 'welcome_message' => 'Welcome!',
            'templates' => [$itTemplate->id, $firstDay->id],
        ])->assertSessionHasNoErrors();

        $plan = Plan::query()->sole();
        $this->assertSame(PlanStatus::Active, $plan->status);
        $this->assertSame('2026-12-07', $plan->start_date->toDateString());
        $this->assertSame($supervisor->id, $plan->created_by_id);
        $this->assertSame(['Welcome', 'Before the start', 'First week'], $plan->stages()->pluck('name')->all(), 'templates in name order');

        $due = $plan->tasks()->orderBy('title')->pluck('due_date', 'title')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $this->assertSame([
            'Order a laptop' => '2026-11-23',
            'Prepare the workstation' => '2026-12-03',
            'Read the handbook' => '2026-12-09',
            'Security training' => '2026-12-14',
            'Tour of the premises' => '2026-12-07',
        ], $due);

        $laptop = $plan->tasks()->where('title', 'Order a laptop')->sole();
        $this->assertSame(Responsible::User, $laptop->responsible);
        $this->assertSame($it->id, $laptop->responsible_user_id);
        $tour = $plan->tasks()->where('title', 'Tour of the premises')->sole();
        $this->assertSame(30, $tour->duration_minutes);
        $this->assertTrue($plan->tasks()->where('title', 'Read the handbook')->sole()->requires_confirmation);
    }

    public function test_plan_details_are_validated(): void
    {
        $supervisor = $this->supervisor();
        $valid = ['employee_name' => 'Nora', 'start_date' => '2026-12-07', 'supervisor_id' => $supervisor->id];
        $store = fn (array $input) => $this->actingAs($supervisor)->post(route('plans.store'), $input + $valid);

        $store(['employee_name' => ''])->assertSessionHasErrors('employee_name');
        $store(['start_date' => '7.12.2026'])->assertSessionHasErrors('start_date');
        $store(['start_date' => '2026-02-30'])->assertSessionHasErrors('start_date');
        $store(['employee_user_id' => 999])->assertSessionHasErrors('employee_user_id');
        $store(['welcome_message' => str_repeat('x', 2001)])->assertSessionHasErrors('welcome_message');
        $store(['templates' => ['abc']])->assertSessionHasErrors('templates.0');
        $this->assertSame(0, Plan::query()->count());

        $store([])->assertSessionHasNoErrors();
        $this->assertSame(0, Plan::query()->sole()->tasks()->count(), 'a plan can start without templates');
    }

    public function test_changing_the_start_date_moves_open_deadlines_only_when_asked(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $done = $plan->tasks()->where('title', 'Prepare the workstation')->sole();
        $done->forceFill(['completed_at' => now(), 'completed_by_id' => $supervisor->id])->save();
        $input = ['employee_name' => $plan->employee_name, 'supervisor_id' => $supervisor->id];

        $this->actingAs($supervisor)->put(route('plans.update', $plan), $input + ['start_date' => '2026-12-14', 'shift_deadlines' => '1'])
            ->assertRedirect(route('plans.show', $plan));
        $this->assertSame('2026-12-14', $plan->fresh()->start_date->toDateString());
        $this->assertSame('2026-12-14', $plan->tasks()->where('title', 'Tour of the premises')->sole()->due_date->toDateString());
        $this->assertSame('2026-12-03', $done->fresh()->due_date->toDateString(), 'completed tasks keep their deadline');

        $this->actingAs($supervisor)->put(route('plans.update', $plan), $input + ['start_date' => '2026-12-21'])->assertRedirect();
        $this->assertSame('2026-12-14', $plan->tasks()->where('title', 'Tour of the premises')->sole()->due_date->toDateString());
    }

    public function test_tasks_and_stages_are_added_edited_and_removed(): void
    {
        $supervisor = $this->supervisor();
        $mentor = $this->employee(['name' => 'Mia Mentor']);
        $plan = $this->plan($supervisor);
        $stage = $plan->stages()->sole();

        $this->actingAs($supervisor)->post(route('plans.stages.store', $plan), ['name' => 'Second month'])->assertRedirect();
        $second = $plan->stages()->where('name', 'Second month')->sole();

        $this->actingAs($supervisor)->post(route('plans.tasks.store', $plan), [
            'plan_stage_id' => $second->id, 'title' => 'Customer visit with a mentor', 'kind' => 'training', 'responsible' => 'user',
            'responsible_user_id' => $mentor->id, 'due_date' => '2027-01-11', 'scheduled_at' => '2027-01-11T09:30', 'location' => 'Customer site',
            'duration_minutes' => '180',
        ])->assertSessionHasNoErrors();
        $task = PlanTask::query()->where('title', 'Customer visit with a mentor')->sole();
        $this->assertSame('Mia Mentor', $task->responsibleName());
        $this->assertSame('2027-01-11 07:30', $task->scheduled_at->utc()->format('Y-m-d H:i'), 'local time is stored in UTC');
        $this->actingAs($supervisor)->get(route('plans.show', $plan))->assertSee('Customer visit with a mentor')->assertSee('11 Jan 2027 09:30', false);

        $this->actingAs($supervisor)->put(route('tasks.update', $task), [
            'plan_stage_id' => $stage->id, 'title' => 'Customer visit', 'kind' => 'task', 'responsible' => 'supervisor',
            'responsible_user_id' => $mentor->id, 'due_date' => '2027-01-12', 'scheduled_at' => '2027-01-11T09:30',
        ])->assertSessionHasNoErrors();
        $task->refresh();
        $this->assertSame($stage->id, $task->plan_stage_id);
        $this->assertNull($task->responsible_user_id);
        $this->assertNull($task->scheduled_at, 'a plain task has no time');

        $this->actingAs($supervisor)->delete(route('plan-stages.destroy', $stage))->assertSessionHasErrors('stage');
        $this->actingAs($supervisor)->delete(route('plan-stages.destroy', $second))->assertRedirect();
        $this->assertModelMissing($second);

        $this->actingAs($supervisor)->delete(route('tasks.destroy', $task))->assertRedirect();
        $this->assertModelMissing($task);
    }

    public function test_more_tasks_can_be_added_from_a_template(): void
    {
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $safety = $this->template('Safety', ['Safety' => [['Fire safety', 'supervisor', 1]]]);

        $this->actingAs($supervisor)->post(route('plans.add-template', $plan), ['template_id' => $safety->id])->assertRedirect();

        $this->assertSame(['Welcome', 'Safety'], $plan->stages()->pluck('name')->all());
        $this->assertSame('2026-12-08', $plan->tasks()->where('title', 'Fire safety')->sole()->due_date->toDateString());
    }

    public function test_the_plan_list_filters_by_status_and_search(): void
    {
        $supervisor = $this->supervisor();
        $this->plan($supervisor, null, ['employee_name' => 'Äijä Active', 'job_title' => 'Welder']);
        $done = $this->plan($supervisor, null, ['employee_name' => 'Done Person']);
        $done->forceFill(['status' => PlanStatus::Completed, 'completed_at' => now()])->save();

        $this->actingAs($supervisor)->get(route('plans.index'))->assertSee('Äijä Active')->assertDontSee('Done Person');
        $this->actingAs($supervisor)->get(route('plans.index', ['status' => 'completed']))->assertSee('Done Person')->assertDontSee('Äijä Active');
        $this->actingAs($supervisor)->get(route('plans.index', ['status' => 'all', 'q' => 'äIJÄ']))->assertSee('Äijä Active')->assertDontSee('Done Person');
        $this->actingAs($supervisor)->get(route('plans.index', ['status' => 'all', 'q' => 'weld']))->assertSee('Äijä Active');
        $this->actingAs($supervisor)->get(route('plans.index', ['status' => 'nonsense']))->assertSessionHasErrors('status');
    }
}
