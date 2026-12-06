<?php

namespace Tests\Feature;

use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Template;
use App\Models\TemplateTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_supervisor_builds_a_template_with_stages_and_tasks(): void
    {
        $supervisor = $this->supervisor();
        $this->actingAs($supervisor)->post(route('templates.store'), ['name' => 'Warehouse start', 'description' => 'For warehouse staff', 'is_active' => '1'])
            ->assertRedirect();
        $template = Template::query()->sole();
        $this->assertSame($supervisor->id, $template->created_by_id);
        $this->assertCount(1, $template->stages, 'a new template starts with one stage');

        $this->actingAs($supervisor)->post(route('templates.stages.store', $template), ['name' => 'Safety'])->assertRedirect();
        $stage = $template->stages()->where('name', 'Safety')->sole();
        $this->assertSame(2, $stage->position);

        $this->actingAs($supervisor)->post(route('templates.tasks.store', $template), [
            'template_stage_id' => $stage->id, 'title' => 'Forklift training', 'kind' => 'training', 'responsible' => 'supervisor',
            'due_offset' => '3', 'duration_minutes' => '120', 'requires_confirmation' => '1', 'resource_url' => 'https://intranet.example.com/forklift',
            'instructions' => 'Practical training with the safety officer.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $task = TemplateTask::query()->sole();
        $this->assertSame(TaskKind::Training, $task->kind);
        $this->assertSame(3, $task->due_offset);
        $this->assertSame(120, $task->duration_minutes);
        $this->assertTrue($task->requires_confirmation);
        $this->actingAs($supervisor)->get(route('templates.show', $template))->assertOk()->assertSee('Forklift training')->assertSee(__('templates.offset.after', ['day' => 4]));
    }

    public function test_template_tasks_are_validated(): void
    {
        $supervisor = $this->supervisor();
        $template = $this->template();
        $stage = $template->stages()->firstOrFail();
        $otherStage = $this->template('Other')->stages()->firstOrFail();
        $valid = ['template_stage_id' => $stage->id, 'title' => 'Task', 'kind' => 'task', 'responsible' => 'employee', 'due_offset' => '0'];

        $store = fn (array $input) => $this->actingAs($supervisor)->post(route('templates.tasks.store', $template), $input + $valid);
        $store(['resource_url' => 'javascript:alert(1)'])->assertSessionHasErrors('resource_url');
        $store(['resource_url' => 'ftp://example.com/file'])->assertSessionHasErrors('resource_url');
        $store(['due_offset' => '-61'])->assertSessionHasErrors('due_offset');
        $store(['due_offset' => '261'])->assertSessionHasErrors('due_offset');
        $store(['kind' => 'party'])->assertSessionHasErrors('kind');
        $store(['responsible' => 'user'])->assertSessionHasErrors('responsible_user_id');
        $store(['template_stage_id' => $otherStage->id])->assertSessionHasErrors('template_stage_id');
        $store(['title' => str_repeat('x', 201)])->assertSessionHasErrors('title');

        // A task (not training) has no duration, and a specific person is kept only for "a specific person".
        $store(['duration_minutes' => '30', 'responsible_user_id' => $supervisor->id])->assertSessionHasNoErrors();
        $task = TemplateTask::query()->where('title', 'Task')->sole();
        $this->assertNull($task->duration_minutes);
        $this->assertNull($task->responsible_user_id);
    }

    public function test_stages_are_reordered_and_deleted_with_their_tasks(): void
    {
        $supervisor = $this->supervisor();
        $template = $this->template('Programme', ['One' => [['A', 'employee', 0]], 'Two' => [['B', 'employee', 1]], 'Three' => []]);
        [$one, $two, $three] = $template->stages()->get()->all();

        $this->actingAs($supervisor)->post(route('template-stages.move', $three), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['One', 'Three', 'Two'], $template->stages()->pluck('name')->all());
        $this->actingAs($supervisor)->post(route('template-stages.move', $one), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(['One', 'Three', 'Two'], $template->stages()->pluck('name')->all(), 'the first stage stays first');

        $this->actingAs($supervisor)->delete(route('template-stages.destroy', $two))->assertRedirect();
        $this->assertModelMissing($two);
        $this->assertSame(['A'], TemplateTask::query()->pluck('title')->all());
    }

    public function test_a_template_is_duplicated_with_its_stages_and_tasks(): void
    {
        $supervisor = $this->supervisor();
        $template = $this->template();

        $this->actingAs($supervisor)->post(route('templates.duplicate', $template))->assertRedirect();

        $copy = Template::query()->whereKeyNot($template->id)->sole();
        $this->assertSame(__('templates.copy_of', ['name' => $template->name]), $copy->name);
        $this->assertSame(
            $template->tasks()->orderBy('title')->pluck('title')->all(),
            $copy->tasks()->orderBy('title')->pluck('title')->all(),
        );
        $this->assertSame($template->stages()->pluck('name')->all(), $copy->stages()->pluck('name')->all());
        $this->assertSame($supervisor->id, $copy->created_by_id);
    }

    public function test_changing_or_deleting_a_template_never_changes_existing_plans(): void
    {
        $supervisor = $this->supervisor();
        $template = $this->template();
        $plan = $this->plan($supervisor, null, [], $template);
        $titles = $plan->tasks()->orderBy('title')->pluck('title')->all();

        $task = $template->tasks()->firstOrFail();
        $this->actingAs($supervisor)->put(route('template-tasks.update', $task), [
            'template_stage_id' => $task->template_stage_id, 'title' => 'Changed', 'kind' => 'task', 'responsible' => 'employee', 'due_offset' => '9',
        ])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->delete(route('templates.destroy', $template))->assertRedirect(route('templates.index'));

        $this->assertModelMissing($template);
        $this->assertSame($titles, $plan->tasks()->orderBy('title')->pluck('title')->all());
    }

    public function test_inactive_templates_are_not_offered_for_new_plans(): void
    {
        $supervisor = $this->supervisor();
        $this->template('Current');
        $old = $this->template('Outdated');
        $this->actingAs($supervisor)->put(route('templates.update', $old), ['name' => 'Outdated', 'is_active' => '0'])->assertRedirect();

        $this->actingAs($supervisor)->get(route('plans.create'))->assertSee('Current')->assertDontSee('Outdated');
        $this->actingAs($supervisor)->post(route('plans.store'), [
            'employee_name' => 'X', 'start_date' => '2027-01-04', 'supervisor_id' => $supervisor->id, 'templates' => [$old->id],
        ])->assertSessionHasErrors('templates.0');
    }

    public function test_a_removed_responsible_person_is_replaced_by_the_supervisor_in_new_plans(): void
    {
        $it = $this->employee();
        $template = $this->template('IT', ['Accounts' => [['Create the account', (string) $it->id, -3]]]);
        TemplateTask::query()->update(['responsible_user_id' => null]);

        $plan = $this->plan($this->supervisor(), null, [], $template->fresh());

        $this->assertSame(Responsible::Supervisor, $plan->tasks()->sole()->responsible);
    }
}
