<?php

namespace Tests\Feature;

use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use App\Onboarding\PlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/notifications for the bell of the JSP-IT Business Suite dashboard (integration contract 1). */
class SuiteNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // The plans are made on Tuesday 2026-12-01 at 10.00 (Europe/Helsinki). The default template's plan starting on
        // Monday 2026-12-07 has supervisor tasks due on 2026-12-03 ("Prepare the workstation") and 2026-12-07 ("Tour of
        // the premises"), and an employee task due on 2026-12-09 ("Read the handbook", to be confirmed).
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
    }

    /** Tuesday 2026-12-08 at 9.00, when the tests ask. */
    private function toTheDay(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    }

    /** @param array<string, mixed> $query */
    private function notifications(?string $token, array $query = [], ?string $language = 'en'): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($language !== null) {
            $headers['Accept-Language'] = $language;
        }

        return $this->get('/api/suite/notifications'.($query === [] ? '' : '?'.http_build_query($query)), $headers);
    }

    private function tokenFor(User $user): string
    {
        return $this->provider->sign($this->provider->person('sub-'.$user->id, $user->email, $user->role->value));
    }

    /** @return list<array<string, mixed>> */
    private function items(User $user, array $query = [], string $language = 'en'): array
    {
        return $this->notifications($this->tokenFor($user), $query, $language)->assertOk()->json('items');
    }

    /** @return list<array<string, mixed>> */
    private function ofKind(User $user, string $kind): array
    {
        return array_values(array_filter($this->items($user), fn (array $item) => $item['kind'] === $kind));
    }

    private function task(Plan $plan, string $title): PlanTask
    {
        return $plan->tasks()->where('title', $title)->sole();
    }

    private function planUrl(Plan $plan): string
    {
        return FakeOidcProvider::BASE_URL.'/plans/'.$plan->id;
    }

    /** A task added to the plan later, given by name to $user. */
    private function addTask(Plan $plan, User $user, string $title, string $due = '2026-12-31'): PlanTask
    {
        return $plan->tasks()->create([
            'plan_stage_id' => $plan->stages()->value('id'),
            'title' => $title,
            'responsible' => Responsible::User,
            'responsible_user_id' => $user->id,
            'due_date' => $due,
        ]);
    }

    public function test_the_endpoint_is_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->notifications('anything')->assertNotFound();
    }

    public function test_errors_follow_the_interoperability_standard(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        $this->notifications(null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['error' => 'unauthorized', 'message' => 'missing bearer token']);
        $this->notifications('not.a.token')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"')
            ->assertExactJson(['error' => 'invalid_token', 'message' => 'invalid token']);
        $this->notifications($this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'editor')))->assertForbidden()
            ->assertExactJson(['error' => 'forbidden', 'message' => 'no access']);

        $this->employee(['email' => 'gone@example.com', 'is_active' => false]);
        $this->notifications($this->provider->sign($this->provider->person('sub-gone', 'gone@example.com', 'employee')))->assertForbidden();
    }

    public function test_an_invalid_since_gets_400(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->tokenFor($this->employee());

        foreach (['yesterday', '2026-12-01', '2026-12-01T08:00:00', '2026-12-01 08:00:00Z', '2026-02-30T08:00:00Z', '2026-12-01T24:00:00Z',
            '2026-12-01T08:00:00+24:00', '1764576000', ['2026-12-01T08:00:00Z']] as $since) {
            $this->notifications($token, ['since' => $since])->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private')
                ->assertExactJson(['error' => 'validation', 'message' => 'since must be a date and time in RFC 3339 format, such as 2026-11-12T08:00:00Z.']);
        }
        $this->notifications($token, ['since' => '2026-12-01T08:00:00Z'], 'fi')->assertOk();
        $this->notifications($token, ['since' => '2026-12-01t08:00:00.123456+02:00'])->assertOk();
        $this->notifications($token, ['since' => '2026-12-01T08:00:00-05:30'])->assertOk();
        // A "+" that the caller did not encode arrives as a space.
        $this->get('/api/suite/notifications?since=2026-12-01T08:00:00+02:00', ['Authorization' => 'Bearer '.$token])->assertOk();
    }

    public function test_tasks_due_soon_and_late_go_to_the_people_responsible(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee(['name' => 'Nora Newcomer']);
        $plan = $this->plan($supervisor, $employee);
        $this->toTheDay();

        $response = $this->notifications($this->tokenFor($supervisor))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('contract', 1)->assertJsonPath('app', self::CLIENT_ID);
        $this->assertSame([
            [
                'id' => 'task:'.$this->task($plan, 'Tour of the premises')->id.':overdue',
                'kind' => 'task_overdue',
                'severity' => 'danger',
                'title' => 'Task overdue, it was due 7 Dec 2026: Tour of the premises',
                'detail' => 'Onboarding: Nora Newcomer',
                'time' => '2026-12-08T00:00:00+02:00',
                'url' => $this->planUrl($plan),
            ],
            [
                'id' => 'task:'.$this->task($plan, 'Prepare the workstation')->id.':overdue',
                'kind' => 'task_overdue',
                'severity' => 'danger',
                'title' => 'Task overdue, it was due 3 Dec 2026: Prepare the workstation',
                'detail' => 'Onboarding: Nora Newcomer',
                'time' => '2026-12-04T00:00:00+02:00',
                'url' => $this->planUrl($plan),
            ],
        ], $response->json('items'), 'The supervisor made the plan, so it is not new to them.');

        $this->assertSame([
            [
                'id' => 'task:'.$this->task($plan, 'Read the handbook')->id.':due',
                'kind' => 'task_due',
                'severity' => 'warning',
                'title' => 'Task due 9 Dec 2026: Read the handbook',
                'detail' => 'Onboarding: Nora Newcomer',
                'time' => '2026-12-06T00:00:00+02:00',
                'url' => $this->planUrl($plan),
            ],
            [
                'id' => 'plan:'.$plan->id.':new',
                'kind' => 'new_onboarding',
                'severity' => 'info',
                'title' => 'Your onboarding plan is ready',
                'detail' => 'Start date 7 Dec 2026',
                'time' => '2026-12-01T10:00:00+02:00',
                'url' => $this->planUrl($plan),
            ],
        ], $this->items($employee));

        // Another supervisor and an administrator get nothing of it.
        $this->assertSame([], $this->items($this->supervisor()));
        $this->assertSame([], $this->items($this->admin()));
    }

    public function test_a_reminder_keeps_its_id_and_time_until_the_task_is_late(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $handbook = $this->task($plan, 'Read the handbook');
        $at = fn () => collect($this->items($employee))->whereIn('kind', ['task_due', 'task_overdue'])->map(fn (array $i) => [$i['id'], $i['severity'], $i['time']])->values()->all();

        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(23, 59));
        $this->assertSame([], $at());
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(8, 0));
        $this->assertSame([['task:'.$handbook->id.':due', 'warning', '2026-12-06T00:00:00+02:00']], $at());
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(16, 0));
        $this->assertSame([['task:'.$handbook->id.':due', 'warning', '2026-12-06T00:00:00+02:00']], $at());
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(8, 0));
        $this->assertSame([['task:'.$handbook->id.':overdue', 'danger', '2026-12-10T00:00:00+02:00']], $at());

        // A task added after its reminder day reminds from when it was added; a done task does not remind.
        $late = $this->addTask($plan, $employee, 'Sign the contract', '2026-12-11');
        $this->assertSame(['task:'.$late->id.':due', 'warning', '2026-12-10T08:00:00+02:00'], $at()[0]);
        $handbook->forceFill(['completed_at' => now(), 'completed_by_id' => $employee->id, 'confirmed_at' => now()])->save();
        $late->forceFill(['completed_at' => now(), 'completed_by_id' => $employee->id])->save();
        $this->assertSame([], $at());
    }

    public function test_a_task_given_by_name_by_someone_else(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $it = $this->employee();
        $template = $this->template('IT', ['Setup' => [
            ['Order the laptop', (string) $it->id, 5],
            ['Plan the first week', (string) $supervisor->id, 5],
        ]]);
        $plan = $this->plan($supervisor, null, [], $template);
        $laptop = $this->task($plan, 'Order the laptop');

        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));
        $badge = $this->addTask($plan, $it, 'Make the access badge');
        $this->addTask($plan, $supervisor, 'Book the welcome lunch');
        $this->addTask($plan, $it, 'Sent by themselves')->forceFill(['idempotency_user_id' => $it->id, 'idempotency_key' => 'key-1'])->save();
        $this->addTask($plan, $it, 'Already done')->forceFill(['completed_at' => now(), 'completed_by_id' => $it->id])->save();
        $this->travelTo(now()->setTime(12, 5));
        $sent = $this->addTask($plan, $it, 'Sent by the supervisor');
        $sent->forceFill(['idempotency_user_id' => $supervisor->id, 'idempotency_key' => 'key-2'])->save();
        $this->toTheDay();

        $this->assertSame([
            ['task:'.$sent->id.':assigned', 'info', 'New task for you: Sent by the supervisor', '2026-12-03T12:05:00+02:00', FakeOidcProvider::BASE_URL.'/my-tasks'],
            ['task:'.$badge->id.':assigned', 'info', 'New task for you: Make the access badge', '2026-12-03T12:00:00+02:00', FakeOidcProvider::BASE_URL.'/my-tasks'],
            ['task:'.$laptop->id.':assigned', 'info', 'New task for you: Order the laptop', '2026-12-01T10:00:00+02:00', FakeOidcProvider::BASE_URL.'/my-tasks'],
        ], array_map(fn (array $i) => [$i['id'], $i['severity'], $i['title'], $i['time'], $i['url']], $this->ofKind($it, 'task_assigned')));
        $this->assertSame([], $this->ofKind($supervisor, 'task_assigned'), 'Their own plan: given by themselves, or added by someone who manages it.');

        // A plan that is not in progress gives no tasks.
        $plan->forceFill(['status' => 'completed'])->save();
        $this->assertSame([], $this->items($it));
    }

    public function test_tasks_waiting_for_the_persons_confirmation(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor(['name' => 'Sam Supervisor']);
        $employee = $this->employee(['name' => 'Nora Newcomer']);
        $plan = $this->plan($supervisor, $employee);
        $handbook = $this->task($plan, 'Read the handbook');
        $handbook->forceFill(['completed_at' => now()->setDate(2026, 12, 7)->setTime(15, 30), 'completed_by_id' => $supervisor->id])->save();
        $withoutAccount = $this->plan($supervisor, null, ['employee_name' => 'Otto Offline']);
        $offline = $this->task($withoutAccount, 'Read the handbook');
        $offline->forceFill(['completed_at' => now()->setDate(2026, 12, 4)->setTime(12, 0), 'completed_by_id' => $supervisor->id])->save();
        $this->toTheDay();

        $this->assertSame([[
            'id' => 'task:'.$handbook->id.':confirm',
            'kind' => 'task_to_confirm',
            'severity' => 'warning',
            'title' => 'Confirm that this is done: Read the handbook',
            'detail' => 'Onboarding: Nora Newcomer · Marked done by Sam Supervisor',
            'time' => '2026-12-07T15:30:00+02:00',
            'url' => $this->planUrl($plan),
        ]], $this->ofKind($employee, 'task_to_confirm'));
        // For an employee without an account the supervisor records the confirmation, even when they marked it done.
        $this->assertSame([], $this->ofKind($supervisor, 'task_to_confirm'));
        $offline->forceFill(['completed_by_id' => null])->save();
        $this->assertSame(['task:'.$offline->id.':confirm'], array_column($this->ofKind($supervisor, 'task_to_confirm'), 'id'));
        $this->assertSame([], $this->ofKind($this->admin(), 'task_to_confirm'));

        // Confirmed, or done by the employee, or in an archived plan: nothing to confirm.
        $handbook->forceFill(['completed_by_id' => $employee->id])->save();
        $this->assertSame([], $this->ofKind($employee, 'task_to_confirm'));
        $handbook->forceFill(['completed_by_id' => $supervisor->id, 'confirmed_at' => now(), 'confirmed_by_id' => $employee->id])->save();
        $this->assertSame([], $this->ofKind($employee, 'task_to_confirm'));
        $withoutAccount->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->assertSame([], $this->ofKind($supervisor, 'task_to_confirm'));
    }

    public function test_a_new_onboarding_for_the_employee_and_the_supervisor(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $admin = $this->admin();
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = (new PlanBuilder)->create(['employee_name' => 'Nora Newcomer', 'employee_user_id' => $employee->id, 'job_title' => 'Designer', 'team' => 'Web',
            'start_date' => '2026-12-07', 'supervisor_id' => $supervisor->id], [$this->template()], $admin);
        $this->toTheDay();

        $expected = fn (string $title) => [[
            'id' => 'plan:'.$plan->id.':new',
            'kind' => 'new_onboarding',
            'severity' => 'info',
            'title' => $title,
            'detail' => 'Start date 7 Dec 2026 · Designer · Web',
            'time' => '2026-12-01T10:00:00+02:00',
            'url' => $this->planUrl($plan),
        ]];
        $this->assertSame($expected('New onboarding to supervise: Nora Newcomer'), $this->ofKind($supervisor, 'new_onboarding'));
        $this->assertSame($expected('Your onboarding plan is ready'), $this->ofKind($employee, 'new_onboarding'));
        $this->assertSame([], $this->ofKind($admin, 'new_onboarding'), 'The administrator made it.');

        // A plan from an import has no maker: it is new to both.
        $plan->forceFill(['created_by_id' => null])->save();
        $this->assertCount(1, $this->ofKind($supervisor, 'new_onboarding'));
        $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->assertSame([], $this->ofKind($supervisor, 'new_onboarding'));
        $this->assertSame([], $this->items($employee));
    }

    public function test_since_leaves_out_older_notifications(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor);
        $this->toTheDay();
        $tour = $this->task($plan, 'Tour of the premises');

        $this->assertCount(2, $this->items($supervisor));
        $this->assertSame(['task:'.$tour->id.':overdue'], array_column($this->items($supervisor, ['since' => '2026-12-07T22:00:00Z']), 'id'));
        $this->assertSame(['task:'.$tour->id.':overdue'], array_column($this->items($supervisor, ['since' => '2026-12-08T00:00:00+02:00']), 'id'));
        $this->assertSame([], $this->items($supervisor, ['since' => '2026-12-08T00:00:01+02:00']));
        $this->assertSame([], $this->items($supervisor, ['since' => '2027-01-01T00:00:00Z']));

        // Without since: the last 30 days.
        $this->travelTo(now()->setDate(2027, 1, 3)->setTime(9, 0));
        $this->assertSame(['task:'.$tour->id.':overdue'], array_column($this->items($supervisor), 'id'));
    }

    public function test_kinds_and_texts_are_translated(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $this->plan($supervisor);
        $this->toTheDay();

        $response = $this->notifications($this->tokenFor($supervisor), [], 'fi')->assertOk();
        $this->assertSame([
            ['id' => 'task_assigned', 'label' => 'Sinulle annetut tehtävät'],
            ['id' => 'task_due', 'label' => 'Pian erääntyvät tehtävät'],
            ['id' => 'task_overdue', 'label' => 'Myöhässä olevat tehtävät'],
            ['id' => 'task_to_confirm', 'label' => 'Vahvistustasi odottavat tehtävät'],
            ['id' => 'new_onboarding', 'label' => 'Uudet perehdytykset'],
        ], $response->json('kinds'));
        $this->assertSame([
            ['Tehtävä myöhässä, eräpäivä oli 7.12.2026: Tour of the premises', 'Perehdytys: Nora Newcomer'],
            ['Tehtävä myöhässä, eräpäivä oli 3.12.2026: Prepare the workstation', 'Perehdytys: Nora Newcomer'],
        ], array_map(fn (array $i) => [$i['title'], $i['detail']], $response->json('items')));

        $this->assertSame('Tasks given to you', $this->notifications($this->tokenFor($supervisor), [], 'en')->json('kinds.0.label'));
        // Every kind is listed even without notifications, so that the person can turn kinds off beforehand.
        $this->assertCount(5, $this->notifications($this->tokenFor($this->employee()))->json('kinds'));
    }

    public function test_at_most_100_notifications_newest_first(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $it = $this->employee();
        $plan = $this->plan($supervisor);
        foreach (range(1, 110) as $i) {
            $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0)->addMinutes($i));
            $this->addTask($plan, $it, trim(str_repeat('Long title ', 18)));
        }
        $this->toTheDay();

        $items = $this->items($it);

        $this->assertCount(100, $items);
        $times = array_map(fn (array $i) => strtotime($i['time']), $items);
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);
        $this->assertSame('2026-12-01T11:50:00+02:00', $items[0]['time']);
        $this->assertSame(100, count(array_unique(array_column($items, 'id'))));
        foreach ($items as $item) {
            $this->assertLessThanOrEqual(160, mb_strlen($item['title']));
        }
    }
}
