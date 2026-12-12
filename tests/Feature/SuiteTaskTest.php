<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/tasks/targets and POST /api/suite/tasks: tasks sent from other apps of JSP-IT Business Suite. */
class SuiteTaskTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private const SOURCE = ['app' => 'meeting-minutes', 'title' => 'Weekly meeting 7.12.2026', 'url' => 'https://meetings.example.test/meetings/12'];

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-08 at 9.00 in the application's time zone. The default template's plan starts on Monday
        // 2026-12-07 and has one stage, "Welcome", with three open tasks.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
    }

    private function install(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
    }

    private function tokenFor(User $user, ?string $role = null): string
    {
        return $this->provider->sign($this->provider->person('sub-'.$user->id, $user->email, $role ?? $user->role->value));
    }

    /** @return array<string, string> */
    private function headers(?string $token, ?string $language = null, ?string $key = null): array
    {
        return array_filter([
            'Accept' => 'application/json',
            'Authorization' => $token === null ? null : 'Bearer '.$token,
            'Accept-Language' => $language,
            'Idempotency-Key' => $key,
        ]);
    }

    private function targets(?string $token, ?string $language = null): TestResponse
    {
        return $this->getJson('/api/suite/tasks/targets', $this->headers($token, $language));
    }

    /** @param array<string, mixed> $body */
    private function send(?string $token, array $body, ?string $key = null, ?string $language = null): TestResponse
    {
        return $this->postJson('/api/suite/tasks', $body, $this->headers($token, $language, $key));
    }

    /** @return array<string, mixed> */
    private function body(Plan $plan, array $fields = []): array
    {
        return $fields + [
            'target' => 'plan:'.$plan->id,
            'title' => 'Order the access card',
            'detail' => 'Agreed in the weekly meeting.',
            'due' => '2026-12-15',
            'assignee' => null,
            'source' => self::SOURCE,
        ];
    }

    private function sentTask(TestResponse $response): PlanTask
    {
        $id = (string) $response->json('task.id');
        $this->assertMatchesRegularExpression('/^task:\d+$/', $id);

        return PlanTask::query()->findOrFail((int) substr($id, 5));
    }

    public function test_the_endpoints_are_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->targets('anything')->assertNotFound();
        $this->send('anything', ['target' => 'plan:1', 'title' => 'Task'])->assertNotFound();
        $this->statusOf('anything', 'task:1')->assertNotFound();
    }

    private function statusOf(?string $token, ?string $ids): TestResponse
    {
        return $this->getJson('/api/suite/tasks'.($ids === null ? '' : '?ids='.urlencode($ids)), $this->headers($token));
    }

    private function taskNamed(Plan $plan, string $title): PlanTask
    {
        return $plan->tasks()->where('title', $title)->sole();
    }

    public function test_the_status_tells_open_done_and_cancelled_in_the_order_of_the_ids(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $employee = $this->employee(['email' => 'nora@example.com']);
        $plan = $this->plan($supervisor, $employee);
        $prepare = $this->taskNamed($plan, 'Prepare the workstation');
        $tour = $this->taskNamed($plan, 'Tour of the premises');
        $handbook = $this->taskNamed($plan, 'Read the handbook');

        // Done without a confirmation: done at completion.
        $prepare->forceFill(['completed_at' => now()->subHour(), 'completed_by_id' => $supervisor->id])->save();
        // Done, but the employee has not confirmed it yet: still open.
        $handbook->forceFill(['completed_at' => now()->subHours(2), 'completed_by_id' => $supervisor->id])->save();

        $token = $this->tokenFor($supervisor);
        $ids = 'task:'.$handbook->id.',task:'.$prepare->id.',task:'.$tour->id.',task:'.$prepare->id;
        $response = $this->statusOf($token, $ids)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $response->headers->getCookies(), 'The endpoint is stateless.');
        $url = fn (PlanTask $task) => FakeOidcProvider::BASE_URL.'/plans/'.$plan->id.'#task-'.$task->id;
        $response->assertExactJson([
            'contract' => 1,
            'app' => self::CLIENT_ID,
            'tasks' => [
                ['id' => 'task:'.$handbook->id, 'title' => 'Read the handbook', 'url' => $url($handbook), 'assignee' => 'nora@example.com', 'status' => 'open', 'doneAt' => null],
                ['id' => 'task:'.$prepare->id, 'title' => 'Prepare the workstation', 'url' => $url($prepare), 'assignee' => 'sanna@example.com', 'status' => 'done',
                    'doneAt' => CarbonImmutable::parse('2026-12-08 08:00:00')->utc()->format('Y-m-d\TH:i:s\Z')],
                ['id' => 'task:'.$tour->id, 'title' => 'Tour of the premises', 'url' => $url($tour), 'assignee' => 'sanna@example.com', 'status' => 'open', 'doneAt' => null],
            ],
        ]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $response->json('tasks.1.doneAt'));

        // Once confirmed, the task is done at the confirmation.
        $handbook->forceFill(['confirmed_at' => now()->subMinutes(30), 'confirmed_by_id' => $employee->id])->save();
        $this->statusOf($token, 'task:'.$handbook->id)->assertOk()
            ->assertJsonPath('tasks.0.status', 'done')
            ->assertJsonPath('tasks.0.doneAt', CarbonImmutable::parse('2026-12-08 08:30:00')->utc()->format('Y-m-d\TH:i:s\Z'));

        // An archived onboarding cancels what was not finished; what was finished stays done.
        $plan->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();
        $archived = $this->statusOf($token, 'task:'.$tour->id.',task:'.$prepare->id)->assertOk();
        $this->assertSame(['cancelled', 'done'], collect($archived->json('tasks'))->pluck('status')->all());
        $this->assertNull($archived->json('tasks.0.doneAt'));

        // Only archiving cancels: restored to another status, the unfinished task is open again.
        $plan->forceFill(['status' => PlanStatus::Completed, 'archived_at' => null, 'completed_at' => now()])->save();
        $this->assertSame('open', $this->statusOf($token, 'task:'.$tour->id)->json('tasks.0.status'));
    }

    public function test_the_status_leaves_out_tasks_that_are_gone_or_that_the_person_may_not_see(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $other = $this->supervisor(['email' => 'other@example.com']);
        $employee = $this->employee(['email' => 'nora@example.com']);
        $colleague = $this->employee(['email' => 'maija@example.com']);
        $admin = $this->admin(['email' => 'admin@example.com']);
        $plan = $this->plan($supervisor, $employee);
        $elsewhere = $this->plan($other, null, ['employee_name' => 'Elsewhere Example']);
        $own = $this->taskNamed($plan, 'Read the handbook');
        $foreign = $this->taskNamed($elsewhere, 'Read the handbook');
        $deleted = $this->taskNamed($plan, 'Tour of the premises');
        $deleted->delete();
        $ids = implode(',', ['task:'.$foreign->id, 'task:'.$deleted->id, 'task:'.$own->id, 'task:999999', 'checklist-981', 'plan:'.$plan->id, 'task:0']);

        $this->assertSame(['task:'.$own->id], collect($this->statusOf($this->tokenFor($supervisor), $ids)->assertOk()->json('tasks'))->pluck('id')->all());
        // Any role may ask: the employee sees the tasks of their own onboarding.
        $this->assertSame(['task:'.$own->id], collect($this->statusOf($this->tokenFor($employee), $ids)->assertOk()->json('tasks'))->pluck('id')->all());
        $this->assertSame([], $this->statusOf($this->tokenFor($colleague), $ids)->assertOk()->json('tasks'));
        $this->assertSame(['task:'.$foreign->id], collect($this->statusOf($this->tokenFor($other), $ids)->assertOk()->json('tasks'))->pluck('id')->all());
        $this->assertSame(['task:'.$foreign->id, 'task:'.$own->id], collect($this->statusOf($this->tokenFor($admin), $ids)->assertOk()->json('tasks'))->pluck('id')->all());
    }

    public function test_the_status_needs_a_token_and_1_to_50_valid_ids(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $token = $this->tokenFor($supervisor);

        $this->statusOf(null, 'task:1')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->statusOf('not.a.token', 'task:1')->assertUnauthorized();
        $noRole = $this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'editor'));
        $this->statusOf($noRole, 'task:1')->assertForbidden();

        $fifty = implode(',', array_map(fn (int $n) => 'task:'.$n, range(1, 50)));
        foreach ([null, '', ',', 'task:1,', 'task 1', 'task:1;task:2', str_repeat('k', 81), 'ääkkönen', $fifty.',task:51'] as $invalid) {
            $response = $this->statusOf($token, $invalid)->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private');
            $this->assertIsString($response->json('message'));
        }
        $this->getJson('/api/suite/tasks?ids[]=task:1', $this->headers($token))->assertStatus(400);

        // Fifty ids are fine, and repeated ids count once.
        $this->statusOf($token, $fifty)->assertOk()->assertJsonPath('tasks', []);
        $this->statusOf($token, $fifty.',task:1,task:50')->assertOk();
    }

    public function test_a_missing_or_invalid_token_gets_401_and_a_person_without_a_role_or_deactivated_gets_403(): void
    {
        $this->install();
        $plan = $this->plan($this->supervisor());

        $this->targets(null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')->assertHeader('Cache-Control', 'no-store, private');
        $this->send(null, $this->body($plan))->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->targets('not.a.token')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $this->send('not.a.token', $this->body($plan))->assertUnauthorized();
        $expired = $this->provider->sign(['exp' => now()->getTimestamp() - 120] + $this->provider->person('sub-a', 'a@example.com', 'admin'));
        $this->send($expired, $this->body($plan))->assertUnauthorized();

        $noRole = $this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'editor'));
        $this->targets($noRole)->assertForbidden();
        $this->send($noRole, $this->body($plan))->assertForbidden();

        $gone = $this->admin(['email' => 'gone@example.com', 'is_active' => false]);
        $this->targets($this->tokenFor($gone))->assertForbidden();
        $this->send($this->tokenFor($gone), $this->body($plan))->assertForbidden();

        $this->assertSame(3, PlanTask::query()->count());
    }

    public function test_an_employee_has_no_targets_and_cannot_send_tasks(): void
    {
        $this->install();
        $employee = $this->employee(['email' => 'nora@example.com']);
        $plan = $this->plan($this->supervisor(), $employee);
        $token = $this->tokenFor($employee);

        $this->targets($token, 'en')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['contract' => 1, 'app' => self::CLIENT_ID, 'name' => 'Employee Onboarding', 'targets' => []]);
        $this->send($token, $this->body($plan))->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
        // Even with a valid key and body nothing is created.
        $this->send($token, $this->body($plan), 'meeting-minutes:action:1:employee-onboarding')->assertForbidden();
        $this->assertSame(3, $plan->tasks()->count());
    }

    public function test_a_supervisor_gets_the_onboardings_in_progress_they_supervise(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $other = $this->supervisor();
        $older = $this->plan($supervisor, null, ['employee_name' => 'Aino Example', 'job_title' => 'Accountant', 'start_date' => '2026-11-02']);
        $newer = $this->plan($supervisor, null, ['employee_name' => 'Ben Example', 'start_date' => '2026-12-14']);
        $this->plan($other, null, ['employee_name' => 'Not Theirs']);
        $completed = $this->plan($supervisor, null, ['employee_name' => 'Completed Example']);
        $completed->forceFill(['status' => PlanStatus::Completed, 'completed_at' => now()])->save();
        $archived = $this->plan($supervisor, null, ['employee_name' => 'Archived Example']);
        $archived->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();
        // A supervisor who is being onboarded can open their own plan, but not add tasks to it.
        $this->plan($other, $supervisor, ['employee_name' => $supervisor->name]);

        $response = $this->targets($this->tokenFor($supervisor), 'en')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $response->headers->getCookies(), 'The endpoint is stateless.');
        $response->assertExactJson([
            'contract' => 1,
            'app' => self::CLIENT_ID,
            'name' => 'Employee Onboarding',
            'targets' => [
                ['id' => 'plan:'.$newer->id, 'title' => 'Ben Example', 'detail' => 'Start date 14 Dec 2026 · Stage: Welcome'],
                ['id' => 'plan:'.$older->id, 'title' => 'Aino Example', 'detail' => 'Accountant · Start date 2 Nov 2026 · Stage: Welcome'],
            ],
        ]);

        $finnish = $this->targets($this->tokenFor($supervisor), 'fi')->assertOk();
        $finnish->assertJsonPath('name', 'Perehdytys');
        $finnish->assertJsonPath('targets.1.detail', 'Accountant · Aloituspäivä 2.11.2026 · Vaihe: Welcome');
        foreach ($finnish->json('targets') as $target) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.:-]{1,80}$/', $target['id']);
        }
    }

    public function test_an_administrator_gets_every_onboarding_in_progress_with_their_own_first(): void
    {
        $this->install();
        $admin = $this->admin(['email' => 'admin@example.com']);
        $supervisor = $this->supervisor();
        $theirs = $this->plan($supervisor, null, ['employee_name' => 'Supervised Elsewhere', 'start_date' => '2026-12-21']);
        $own = $this->plan($admin, null, ['employee_name' => 'Own Plan', 'start_date' => '2026-11-02']);

        $ids = collect($this->targets($this->tokenFor($admin))->assertOk()->json('targets'))->pluck('id')->all();
        $this->assertSame(['plan:'.$own->id, 'plan:'.$theirs->id], $ids);
    }

    public function test_the_detail_names_the_stage_that_a_new_task_goes_into(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $template = $this->template('Two stages', [
            'Before the first day' => [['Order a laptop', 'supervisor', -3]],
            'First week' => [['Meet the team', 'employee', 2]],
        ]);
        $plan = $this->plan($supervisor, null, [], $template);
        $plan->tasks()->where('title', 'Order a laptop')->update(['completed_at' => now(), 'completed_by_id' => $supervisor->id]);
        $token = $this->tokenFor($supervisor);

        $this->targets($token, 'en')->assertJsonPath('targets.0.detail', 'Start date 7 Dec 2026 · Stage: First week');
        $task = $this->sentTask($this->send($token, $this->body($plan))->assertCreated());
        $this->assertSame('First week', $task->stage->name);
    }

    public function test_a_task_goes_into_the_plan_like_a_task_added_on_the_plan_page(): void
    {
        $this->install();
        Mail::fake();
        Notification::fake();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $colleague = $this->employee(['email' => 'Maija.Virtanen@Example.com', 'name' => 'Maija Virtanen']);
        $plan = $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer']);

        $response = $this->send($this->tokenFor($supervisor), $this->body($plan, ['assignee' => 'maija.virtanen@example.com', 'unknown' => ['ignored' => true]]))
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $task = $this->sentTask($response);
        $response->assertExactJson([
            'contract' => 1,
            'app' => self::CLIENT_ID,
            'task' => [
                'id' => 'task:'.$task->id,
                'title' => 'Order the access card',
                'url' => FakeOidcProvider::BASE_URL.'/plans/'.$plan->id.'#task-'.$task->id,
                'assignee' => 'Maija.Virtanen@Example.com',
            ],
        ]);

        $this->assertSame($plan->id, $task->plan_id);
        $this->assertSame('Welcome', $task->stage->name);
        $this->assertSame(TaskKind::Task, $task->kind);
        $this->assertSame('Agreed in the weekly meeting.', $task->instructions);
        $this->assertSame([Responsible::User, $colleague->id], [$task->responsible, $task->responsible_user_id]);
        $this->assertSame('2026-12-15', $task->due_date->toDateString());
        $this->assertFalse($task->requires_confirmation);
        $this->assertNull($task->completed_at);
        $this->assertNull($task->scheduled_at);
        $this->assertSame(['meeting-minutes', 'Weekly meeting 7.12.2026', 'https://meetings.example.test/meetings/12'], [$task->source_app, $task->source_title, $task->source_url]);
        $this->assertNull($task->idempotency_key);
        $this->assertSame(PlanStatus::Active, $plan->refresh()->status);

        // The task is the colleague's like any other: in their own lists, numbers and agenda.
        $this->actingAs($colleague)->get(route('tasks.mine'))->assertOk()->assertSee('Order the access card');
        $summary = collect($this->getJson('/api/suite/summary', $this->headers($this->tokenFor($colleague)))->json('items'))->keyBy('id');
        $this->assertSame(1, $summary['my_open_tasks']['value']);
        $agenda = $this->getJson('/api/suite/agenda?from=2026-12-15&to=2026-12-15&tz=Europe/Helsinki', $this->headers($this->tokenFor($colleague)))->assertOk();
        $this->assertSame(['task:'.$task->id], collect($agenda->json('items'))->pluck('id')->all());
        $this->assertSame('Task due: Order the access card', $this->getJson('/api/suite/feed?date=2026-12-15&tz=Europe/Helsinki', $this->headers($this->tokenFor($colleague), 'en'))->json('items.0.title'));

        // Employee Onboarding sends no email or notifications, also not for these tasks.
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_the_source_is_shown_on_the_task_in_both_languages(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com', 'locale' => 'en']);
        $plan = $this->plan($supervisor);
        $task = $this->sentTask($this->send($this->tokenFor($supervisor), $this->body($plan, ['title' => 'Order <b>keys</b>']))->assertCreated());

        $page = $this->actingAs($supervisor)->get(route('plans.show', $plan))->assertOk();
        $page->assertSee('From Meeting Minutes: Weekly meeting 7.12.2026');
        $page->assertSee('href="https://meetings.example.test/meetings/12" target="_blank" rel="noopener noreferrer"', false);
        $page->assertSee('Order &lt;b&gt;keys&lt;/b&gt;', false);
        $this->get(route('tasks.edit', $task))->assertOk()->assertSee('From Meeting Minutes: Weekly meeting 7.12.2026');

        $supervisor->forceFill(['locale' => 'fi'])->save();
        $this->actingAs($supervisor->refresh())->get(route('plans.show', $plan))->assertOk()->assertSee('Sovelluksesta Meeting Minutes: Weekly meeting 7.12.2026');

        // Without a title the app is named; an app that Employee Onboarding does not know is named by its id; without
        // an address there is no link.
        $this->send($this->tokenFor($supervisor), $this->body($plan, ['title' => 'Second', 'source' => ['app' => 'business-checklists']]))->assertCreated();
        $this->send($this->tokenFor($supervisor), $this->body($plan, ['title' => 'Third', 'source' => ['app' => 'some-new-app', 'title' => 'Item <i>7</i>']]))->assertCreated();
        $page = $this->get(route('plans.show', $plan))->assertOk();
        $page->assertSee('Sovelluksesta Business Checklists');
        $page->assertSee('Sovelluksesta some-new-app: Item &lt;i&gt;7&lt;/i&gt;', false);

        // A task without a source shows none.
        $this->assertStringNotContainsString('data-task-source', (string) $this->get(route('tasks.edit', $plan->tasks()->where('title', 'Read the handbook')->sole()))->getContent());
    }

    public function test_the_assignee_is_an_active_user_matched_by_email_or_else_the_caller(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $admin = $this->admin(['email' => 'admin@example.com']);
        $employee = $this->employee(['email' => 'nora@example.com']);
        $this->employee(['email' => 'inactive@example.com', 'is_active' => false]);
        $plan = $this->plan($supervisor, $employee);
        $token = $this->tokenFor($supervisor);

        $cases = [
            // The plan's employee and supervisor get the task in their role, so it follows the plan.
            'the employee' => ['NORA@example.com', Responsible::Employee, null, 'nora@example.com'],
            'the supervisor' => ['sanna@example.com', Responsible::Supervisor, null, 'sanna@example.com'],
            'someone else' => ['admin@example.com', Responsible::User, $admin->id, 'admin@example.com'],
            // Not found, deactivated, or no assignee: the caller, who supervises the plan.
            'unknown' => ['nobody@example.com', Responsible::Supervisor, null, 'sanna@example.com'],
            'deactivated' => ['inactive@example.com', Responsible::Supervisor, null, 'sanna@example.com'],
            'none' => [null, Responsible::Supervisor, null, 'sanna@example.com'],
            'empty' => ['', Responsible::Supervisor, null, 'sanna@example.com'],
        ];
        foreach ($cases as $name => [$assignee, $responsible, $userId, $email]) {
            $response = $this->send($token, $this->body($plan, ['title' => $name, 'assignee' => $assignee]))->assertCreated();
            $task = $this->sentTask($response);
            $this->assertSame([$responsible, $userId], [$task->responsible, $task->responsible_user_id], $name);
            $this->assertSame($email, $response->json('task.assignee'), $name);
        }

        // An administrator who does not supervise the plan is named when the task falls back to them.
        $response = $this->send($this->tokenFor($admin), $this->body($plan, ['title' => 'Admin fallback', 'assignee' => 'nobody@example.com']))->assertCreated();
        $task = $this->sentTask($response);
        $this->assertSame([Responsible::User, $admin->id], [$task->responsible, $task->responsible_user_id]);
        $response->assertJsonPath('task.assignee', 'admin@example.com');
    }

    public function test_people_of_the_example_data_are_matched_only_in_example_plans(): void
    {
        $this->install();
        $admin = $this->admin(['email' => 'admin@example.com']);
        $token = $this->tokenFor($admin);
        $demoPerson = $this->employee(['email' => 'maija.virtanen@demo.invalid']);
        $demoPerson->forceFill(['demo' => true])->save();
        $real = $this->plan($admin);
        $example = $this->plan($admin, null, ['employee_name' => 'Example Person']);
        $example->forceFill(['demo' => true])->save();

        $this->send($token, $this->body($real, ['assignee' => 'maija.virtanen@demo.invalid']))->assertCreated()->assertJsonPath('task.assignee', 'admin@example.com');
        $task = $this->sentTask($this->send($token, $this->body($example, ['assignee' => 'maija.virtanen@demo.invalid']))->assertCreated()->assertJsonPath('task.assignee', 'maija.virtanen@demo.invalid'));
        $this->assertSame($demoPerson->id, $task->responsible_user_id);
    }

    public function test_the_same_idempotency_key_from_the_same_person_gives_the_same_task(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $admin = $this->admin(['email' => 'admin@example.com']);
        $plan = $this->plan($supervisor);
        $key = 'meeting-minutes:action:42:employee-onboarding';
        $before = PlanTask::query()->count();

        $first = $this->send($this->tokenFor($supervisor), $this->body($plan), $key)->assertCreated();
        $again = $this->send($this->tokenFor($supervisor), $this->body($plan, ['title' => 'Changed in the meantime']), $key)->assertOk();
        $this->assertSame($first->json(), $again->json());
        $this->assertSame($before + 1, PlanTask::query()->count());
        $task = $this->sentTask($first);
        $this->assertSame([$key, $supervisor->id], [$task->idempotency_key, $task->idempotency_user_id]);

        // The key is kept when the task is edited on the plan's page.
        $this->actingAs($supervisor)->put(route('tasks.update', $task), [
            'plan_stage_id' => $task->plan_stage_id, 'title' => 'Order the access card today', 'kind' => 'task',
            'responsible' => 'employee', 'due_date' => '2026-12-16',
        ])->assertRedirect();
        $edited = $this->send($this->tokenFor($supervisor), $this->body($plan), $key)->assertOk();
        $this->assertSame(['task:'.$task->id, 'Order the access card today', null], [$edited->json('task.id'), $edited->json('task.title'), $edited->json('task.assignee')]);
        $this->assertSame(['meeting-minutes', $key], [$task->refresh()->source_app, $task->idempotency_key]);

        // Another person's key is their own.
        $this->send($this->tokenFor($admin), $this->body($plan), $key)->assertCreated();
        $this->assertSame($before + 2, PlanTask::query()->count());

        // Once the task is deleted, the key gives a new one.
        $this->actingAs($supervisor)->delete(route('tasks.destroy', $task))->assertRedirect();
        $new = $this->sentTask($this->send($this->tokenFor($supervisor), $this->body($plan), $key)->assertCreated());
        $this->assertNotSame($task->id, $new->id);
        $this->assertSame($before + 2, PlanTask::query()->count());

        // The earlier task is given even when the plan no longer takes tasks.
        $plan->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();
        $this->send($this->tokenFor($supervisor), $this->body($plan), $key)->assertOk()->assertJsonPath('task.id', 'task:'.$new->id);

        $count = PlanTask::query()->count();
        foreach (['', 'has space', str_repeat('k', 81), 'ääkkönen', 'semi;colon'] as $invalid) {
            $this->postJson('/api/suite/tasks', $this->body($plan), ['Authorization' => 'Bearer '.$this->tokenFor($supervisor), 'Idempotency-Key' => $invalid])
                ->assertStatus(400);
        }
        $this->assertSame($count, PlanTask::query()->count());
    }

    public function test_an_invalid_body_gets_400_with_a_short_reason(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $plan = $this->plan($supervisor);
        $token = $this->tokenFor($supervisor);
        $before = PlanTask::query()->count();

        $invalid = [
            'no target' => ['target' => null],
            'target not text' => ['target' => 12],
            'target with other characters' => ['target' => 'plan '.$plan->id],
            'no title' => ['title' => null],
            'blank title' => ['title' => "  \n "],
            'title too long' => ['title' => str_repeat('a', 161)],
            'title not text' => ['title' => ['a']],
            'detail too long' => ['detail' => str_repeat('a', 2001)],
            'detail not text' => ['detail' => 5],
            'due not a date' => ['due' => '15.12.2026'],
            'due not a day' => ['due' => '2026-02-30'],
            'due out of range' => ['due' => '2100-01-01'],
            'assignee not an address' => ['assignee' => 'maija'],
            'assignee not text' => ['assignee' => true],
            'source not an object' => ['source' => 'meeting-minutes'],
            'source without app' => ['source' => ['title' => 'Weekly meeting']],
            'source app with capitals' => ['source' => ['app' => 'Meeting-Minutes']],
            'source title too long' => ['source' => ['app' => 'meeting-minutes', 'title' => str_repeat('a', 201)]],
            'source url not web' => ['source' => ['app' => 'meeting-minutes', 'url' => 'javascript:alert(1)']],
            'source url relative' => ['source' => ['app' => 'meeting-minutes', 'url' => '/meetings/12']],
            'source url too long' => ['source' => ['app' => 'meeting-minutes', 'url' => 'https://meetings.example.test/'.str_repeat('a', 480)]],
        ];
        foreach ($invalid as $name => $fields) {
            $response = $this->send($token, $this->body($plan, $fields));
            $this->assertSame(400, $response->status(), $name);
            $this->assertIsString($response->json('message'), $name);
            $response->assertHeader('Cache-Control', 'no-store, private');
        }

        $raw = fn (string $type, string $content) => $this->call('POST', '/api/suite/tasks', [], [], [], [
            'CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], $content);
        $this->assertSame(400, $raw('text/plain', (string) json_encode($this->body($plan)))->status());
        $this->assertSame(400, $raw('application/json', '{"target":')->status());
        $this->assertSame(400, $raw('application/json', '["plan:'.$plan->id.'"]')->status());
        $this->assertSame(400, $raw('application/json', '')->status());
        $this->assertSame($before, PlanTask::query()->count());

        // The limits themselves are fine, and text is trimmed.
        $task = $this->sentTask($this->send($token, $this->body($plan, [
            'title' => '  '.str_repeat('t', 160).'  ', 'detail' => str_repeat('d', 2000), 'due' => null,
            'source' => ['app' => 'meeting-minutes', 'title' => str_repeat('s', 200), 'url' => 'http://meetings.example.test/'.str_repeat('a', 471)],
        ]))->assertCreated());
        $this->assertSame([160, 2000, 500], [mb_strlen($task->title), mb_strlen((string) $task->instructions), mb_strlen((string) $task->source_url)]);
        $this->sentTask($this->send($token, ['target' => 'plan:'.$plan->id, 'title' => 'Only the required fields'])->assertCreated());
    }

    public function test_an_unknown_target_gets_404_and_a_plan_that_takes_no_tasks_403(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $token = $this->tokenFor($supervisor);
        $elsewhere = $this->plan($this->supervisor());
        $completed = $this->plan($supervisor, null, ['employee_name' => 'Completed Example']);
        $completed->forceFill(['status' => PlanStatus::Completed, 'completed_at' => now()])->save();
        $archived = $this->plan($supervisor, null, ['employee_name' => 'Archived Example']);
        $archived->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();
        // The supervisor's own onboarding: they can open it, but not add tasks to it.
        $own = $this->plan($this->supervisor(), $supervisor);
        $before = PlanTask::query()->count();

        foreach (['new', 'plan:999999', 'plan:0', 'plan:abc', 'task:1'] as $target) {
            $this->send($token, ['target' => $target, 'title' => 'Task'])->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        }
        // Another supervisor's plan is not known to this supervisor.
        $this->send($token, ['target' => 'plan:'.$elsewhere->id, 'title' => 'Task'])->assertNotFound();
        foreach ([$completed, $archived, $own] as $plan) {
            $this->send($token, ['target' => 'plan:'.$plan->id, 'title' => 'Task'])->assertForbidden();
        }
        $this->assertSame($before, PlanTask::query()->count());
    }

    public function test_without_a_due_date_the_task_is_due_today_or_on_the_first_day(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $token = $this->tokenFor($supervisor);
        $started = $this->plan($supervisor);
        $upcoming = $this->plan($supervisor, null, ['employee_name' => 'Later Example', 'start_date' => '2027-01-04']);

        $this->assertSame('2026-12-08', $this->sentTask($this->send($token, $this->body($started, ['due' => null]))->assertCreated())->due_date->toDateString());
        $this->assertSame('2027-01-04', $this->sentTask($this->send($token, $this->body($upcoming, ['due' => null]))->assertCreated())->due_date->toDateString());
    }

    public function test_a_plan_without_stages_gets_one_for_the_task(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['email' => 'sanna@example.com']);
        $plan = $this->plan($supervisor);
        $plan->tasks()->delete();
        $plan->stages()->delete();

        $this->targets($this->tokenFor($supervisor), 'en')->assertJsonPath('targets.0.detail', 'Start date 7 Dec 2026');
        $task = $this->sentTask($this->send($this->tokenFor($supervisor), $this->body($plan), null, 'fi')->assertCreated());
        $this->assertSame('Muut tehtävät', $task->stage->name);
        $this->assertSame(1, $plan->stages()->count());
    }
}
