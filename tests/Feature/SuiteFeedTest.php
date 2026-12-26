<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/feed for the "Today" feed of the JSP-IT Business Suite dashboard (integration contract 1). */
class SuiteFeedTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-08 at 9.00 in the application's time zone, Europe/Helsinki. The default template's plan
        // starting on Monday 2026-12-07 has supervisor tasks due on 2026-12-03 ("Prepare the workstation") and
        // 2026-12-07 ("Tour of the premises", a session), and an employee task due on 2026-12-09 ("Read the handbook").
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(9, 0));
    }

    /** @param array<string, mixed> $query */
    private function feed(?string $token, array $query = [], ?string $language = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($language !== null) {
            $headers['Accept-Language'] = $language;
        }

        return $this->get('/api/suite/feed'.($query === [] ? '' : '?'.http_build_query($query)), $headers);
    }

    private function tokenFor(User $user): string
    {
        return $this->provider->sign($this->provider->person('sub-'.$user->id, $user->email, $user->role->value));
    }

    /** @return array<string, array<string, mixed>> */
    private function items(TestResponse $response): array
    {
        return collect($response->assertOk()->json('items'))->keyBy('id')->all();
    }

    private function task(Plan $plan, string $title): PlanTask
    {
        return $plan->tasks()->where('title', $title)->sole();
    }

    public function test_the_endpoint_is_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->feed('anything')->assertNotFound();
    }

    public function test_a_missing_or_invalid_token_gets_401(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $admin = $this->provider->person('sub-admin', 'admin@example.com', 'admin');

        $this->feed(null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')->assertHeader('Cache-Control', 'no-store, private');
        $this->feed('not.a.token')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $this->feed($this->provider->signWithWrongKey($admin))->assertUnauthorized();
        $this->feed($this->provider->sign(['aud' => ['suite-portal']] + $admin))->assertUnauthorized();
        $this->feed($this->provider->sign(['exp' => now()->getTimestamp() - 120] + $admin))->assertUnauthorized();
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_person_without_a_role_or_a_deactivated_user_gets_403(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        $this->feed($this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'editor')))->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');

        $this->employee(['email' => 'gone@example.com', 'is_active' => false]);
        $this->feed($this->provider->sign($this->provider->person('sub-gone', 'gone@example.com', 'employee')))->assertForbidden();
    }

    public function test_an_invalid_date_or_time_zone_gets_400(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->tokenFor($this->employee());

        foreach (['2026-02-30', '2026-12-8', 'today', '08.12.2026', '2026-12-08T00:00:00'] as $date) {
            $this->feed($token, ['date' => $date])->assertStatus(400)->assertJsonPath('message', 'invalid date')->assertHeader('Cache-Control', 'no-store, private');
        }
        foreach (['Mars/Olympus', '+02:00', 'EET2', 'europe/helsinki'] as $zone) {
            $this->feed($token, ['date' => '2026-12-08', 'tz' => $zone])->assertStatus(400)->assertJsonPath('message', 'invalid tz');
        }
        $this->feed($token, ['date' => ['2026-12-08']])->assertStatus(400);
        $this->feed($token, ['date' => '2026-12-08', 'tz' => 'Europe/Helsinki'])->assertOk();
    }

    public function test_the_persons_tasks_and_the_first_days_of_the_day_are_agenda_items(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer', 'job_title' => 'Designer', 'team' => 'Web']);
        $tour = $this->task($plan, 'Tour of the premises');
        $workstation = $this->task($plan, 'Prepare the workstation');
        $token = $this->tokenFor($supervisor);

        $response = $this->feed($token, ['date' => '2026-12-07', 'tz' => 'Europe/Helsinki'], 'en')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('contract', 1)->assertJsonPath('app', self::CLIENT_ID)->assertJsonPath('date', '2026-12-07');
        $this->assertSame([], $response->headers->getCookies(), 'The endpoint is stateless.');
        $planUrl = FakeOidcProvider::BASE_URL.'/plans/'.$plan->id;
        $this->assertSame([
            [
                'id' => 'task:'.$tour->id,
                'kind' => 'agenda',
                'time' => '2026-12-07T00:00:00+02:00',
                'allDay' => true,
                'title' => 'Task due: Tour of the premises',
                'detail' => 'Onboarding: Nora Newcomer',
                'tone' => 'danger',
                'url' => $planUrl,
                'mine' => true,
            ],
            [
                'id' => 'plan:'.$plan->id.':start',
                'kind' => 'agenda',
                'time' => '2026-12-07T00:00:00+02:00',
                'allDay' => true,
                'title' => 'First day: Nora Newcomer',
                'detail' => 'Designer · Web',
                'tone' => 'neutral',
                'url' => $planUrl,
                'mine' => true,
            ],
        ], $response->json('items'));

        // A scheduled session is at its time, with its end and place; a task due on another day is not there.
        $tour->forceFill(['scheduled_at' => '2026-12-07 10:00:00', 'location' => 'Lobby'])->save();
        $workstation->forceFill(['due_date' => '2026-12-04', 'scheduled_at' => '2026-12-07 08:00:00'])->save();
        $items = $this->items($this->feed($token, ['date' => '2026-12-07', 'tz' => 'UTC'], 'en'));
        $this->assertSame(['plan:'.$plan->id.':start', 'task:'.$workstation->id, 'task:'.$tour->id], array_keys($items));
        $this->assertSame([
            'id' => 'task:'.$tour->id,
            'kind' => 'agenda',
            'time' => '2026-12-07T08:00:00+00:00',
            'end' => '2026-12-07T08:30:00+00:00',
            'allDay' => false,
            'title' => 'Orientation session: Tour of the premises',
            'detail' => 'Lobby · Onboarding: Nora Newcomer',
            'tone' => 'danger',
            'url' => $planUrl,
            'mine' => true,
        ], $items['task:'.$tour->id]);
        // Scheduled for the day but due on another: not a deadline of the day.
        $this->assertSame(['2026-12-07T06:00:00+00:00', false, 'neutral'], [$items['task:'.$workstation->id]['time'], $items['task:'.$workstation->id]['allDay'], $items['task:'.$workstation->id]['tone']]);
        $this->assertSame('2026-12-07T00:00:00+00:00', $items['plan:'.$plan->id.':start']['time']);

        // Nothing on another day; done tasks are not on the agenda.
        $this->assertSame([], $this->feed($token, ['date' => '2026-12-10'])->json('items'));
        $tour->forceFill(['completed_at' => '2026-12-04 12:00:00', 'completed_by_id' => $supervisor->id])->save();
        $this->assertArrayNotHasKey('task:'.$tour->id, $this->items($this->feed($token, ['date' => '2026-12-07'])));
    }

    public function test_without_a_date_the_feed_is_for_today_in_the_applications_time_zone(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, null, ['start_date' => '2026-12-08']);

        $response = $this->feed($this->tokenFor($supervisor))->assertOk()->assertJsonPath('date', '2026-12-08');

        $this->assertSame(['task:'.$this->task($plan, 'Tour of the premises')->id, 'plan:'.$plan->id.':start'], array_keys($this->items($response)));
        $this->assertSame('2026-12-08T00:00:00+02:00', $response->json('items.0.time'));
    }

    public function test_the_feed_respects_the_persons_permissions(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee(['name' => 'Eeva Employee']);
        $helper = $this->employee();
        $template = $this->template('First day', ['Welcome' => [
            ['Tour of the premises', 'supervisor', 0],
            ['Sign the contract', 'employee', 0],
            ['Hand over the laptop', (string) $helper->id, 0],
        ]]);
        $plan = $this->plan($supervisor, $employee, [], $template);
        $other = $this->plan($this->supervisor(), null, ['employee_name' => 'Other Person'], $template);
        $ids = fn (User $user) => array_keys($this->items($this->feed($this->tokenFor($user), ['date' => '2026-12-07'])));

        // The supervisor has every task of the onboarding, as on the dashboard, and none of another supervisor's.
        $tasks = fn (Plan $plan) => $plan->tasks()->pluck('id')->map(fn (int $id) => 'task:'.$id)->all();
        $this->assertEqualsCanonicalizing([...$tasks($plan), 'plan:'.$plan->id.':start'], $ids($supervisor));
        // The employee has their own task and their own first day.
        $this->assertSame(['task:'.$this->task($plan, 'Sign the contract')->id, 'plan:'.$plan->id.':start'], $ids($employee));
        // An administrator sees every plan.
        $this->assertEqualsCanonicalizing([...$tasks($plan), ...$tasks($other), 'plan:'.$plan->id.':start', 'plan:'.$other->id.':start'], $ids($this->admin()));

        // A person with a task in a plan they cannot open gets the task, with a link to My tasks.
        $items = $this->items($this->feed($this->tokenFor($helper), ['date' => '2026-12-07']));
        $laptop = $this->task($plan, 'Hand over the laptop');
        $this->assertSame(['task:'.$laptop->id, 'task:'.$this->task($other, 'Hand over the laptop')->id], array_keys($items));
        $this->assertSame(FakeOidcProvider::BASE_URL.'/my-tasks', $items['task:'.$laptop->id]['url']);
        $this->actingAs($helper->refresh())->get(route('plans.show', $plan))->assertForbidden();
        $this->actingAs($helper)->get(route('tasks.mine'))->assertOk()->assertSee('Hand over the laptop');

        // An employee who is still named as a plan's supervisor does not see that plan, as in the application.
        $other->forceFill(['supervisor_id' => $employee->id])->save();
        $this->assertNotContains('plan:'.$other->id.':start', $ids($employee));
        $this->actingAs($employee->refresh())->get(route('plans.show', $other))->assertForbidden();
    }

    public function test_tasks_completed_during_the_day_up_to_now_are_activity(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee(['name' => 'Eeva Employee']);
        $plan = $this->plan($supervisor, $employee);
        $other = $this->plan($this->supervisor(), null, ['employee_name' => 'Other Person']);
        $done = fn (PlanTask $task, string $at, ?User $by) => $task->forceFill(['completed_at' => $at, 'confirmed_at' => $at, 'completed_by_id' => $by?->id])->save();
        $handbook = $this->task($plan, 'Read the handbook');
        $done($handbook, '2026-12-08 01:30:00', $employee); // 2026-12-07 23:30 UTC.
        $done($tour = $this->task($plan, 'Tour of the premises'), '2026-12-08 08:15:00', null);
        $done($this->task($plan, 'Prepare the workstation'), '2026-12-07 23:59:59', $supervisor);
        $done($this->task($other, 'Prepare the workstation'), '2026-12-08 08:00:00', null);
        $later = $this->plan($supervisor, null, ['employee_name' => 'Later Person']);
        $done($this->task($later, 'Prepare the workstation'), '2026-12-08 10:00:00', $supervisor); // After now.
        $token = $this->tokenFor($supervisor);

        $items = $this->items($this->feed($token, ['date' => '2026-12-08', 'tz' => 'Europe/Helsinki'], 'fi'));
        $this->assertSame(['task:'.$handbook->id.':done', 'task:'.$tour->id.':done'], array_keys($items));
        $this->assertSame([
            'id' => 'task:'.$handbook->id.':done',
            'kind' => 'activity',
            'time' => '2026-12-08T01:30:00+02:00',
            'allDay' => false,
            'title' => 'Tehtävä tehty: Read the handbook',
            'detail' => 'Perehdytys: Eeva Employee · Kuittasi Eeva Employee',
            'tone' => 'good',
            'url' => FakeOidcProvider::BASE_URL.'/plans/'.$plan->id,
            'mine' => false,
        ], $items['task:'.$handbook->id.':done']);
        $this->assertSame('Perehdytys: Eeva Employee', $items['task:'.$tour->id.':done']['detail']);

        // In UTC the handbook was read the day before.
        $utc = $this->items($this->feed($token, ['date' => '2026-12-08', 'tz' => 'UTC']));
        $this->assertSame(['task:'.$tour->id.':done'], array_keys($utc));
        $this->assertSame('2026-12-08T06:15:00+00:00', $utc['task:'.$tour->id.':done']['time']);

        // The employee sees what was done in their own plan.
        $this->assertSame(['task:'.$handbook->id.':done', 'task:'.$tour->id.':done'], array_keys($this->items($this->feed($this->tokenFor($employee), ['date' => '2026-12-08']))));

        // A day in the future has no activity yet.
        $this->assertSame([], array_filter($this->feed($token, ['date' => '2026-12-09'])->json('items'), fn (array $i) => $i['kind'] === 'activity'));
    }

    public function test_the_titles_are_translated(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer']);
        $token = $this->tokenFor($supervisor);

        $this->assertSame(['Tehtävä erääntyy: Tour of the premises', 'Ensimmäinen työpäivä: Nora Newcomer'], array_column($this->feed($token, ['date' => '2026-12-07'], 'fi')->json('items'), 'title'));
        $this->assertSame(['Task due: Tour of the premises', 'First day: Nora Newcomer'], array_column($this->feed($token, ['date' => '2026-12-07'], 'en-GB,en;q=0.8')->json('items'), 'title'));
        // Other languages get the application's default language.
        $this->assertSame('Perehdytys: Nora Newcomer', $this->feed($token, ['date' => '2026-12-07'], 'de-DE')->json('items.0.detail'));
    }

    public function test_the_feed_has_at_most_50_items_sorted_by_time_with_absolute_urls(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $tasks = array_map(fn (int $n) => [str_repeat('Long task title ', 12).$n, 'supervisor', 0], range(1, 50));
        $plan = $this->plan($supervisor, null, ['start_date' => '2026-12-08'], $this->template('Many', ['Many' => $tasks]));
        foreach ($plan->tasks()->orderBy('id')->limit(10)->get() as $n => $task) {
            $task->forceFill(['kind' => TaskKind::Session, 'scheduled_at' => sprintf('2026-12-08 %02d:00:00', 17 - $n)])->save();
        }
        foreach ($plan->tasks()->orderBy('id')->skip(40)->take(10)->get() as $n => $task) {
            $task->forceFill(['completed_at' => sprintf('2026-12-08 08:%02d:00', 50 - $n), 'completed_by_id' => $supervisor->id])->save();
        }
        $this->plan($supervisor, null, ['start_date' => '2026-12-08', 'employee_name' => 'Second'], $this->template('Few', ['Few' => [['One', 'employee', 5]]]));

        $items = $this->feed($this->tokenFor($supervisor))->assertOk()->json('items');

        // 30 tasks due today and 2 first days (all day), 10 tasks done this morning and 10 sessions from 8 to 17: the
        // sessions after 15 are left out.
        $this->assertCount(50, $items);
        $times = array_map(fn (array $i) => strtotime($i['time']), $items);
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
        $this->assertCount(10, array_filter($items, fn (array $i) => $i['kind'] === 'activity'));
        $this->assertSame('2026-12-08T15:00:00+02:00', $items[49]['time']);
        $this->assertSame(50, count(array_unique(array_column($items, 'id'))));
        foreach ($items as $item) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_.:-]{1,80}$/', $item['id']);
            $this->assertLessThanOrEqual(160, mb_strlen($item['title']));
            $this->assertStringStartsWith(FakeOidcProvider::BASE_URL.'/plans/', $item['url']);
            $path = (string) parse_url($item['url'], PHP_URL_PATH);
            $this->assertTrue(Route::getRoutes()->match(request()->create($path))->named('plans.show'), $item['url']);
        }
    }
}
