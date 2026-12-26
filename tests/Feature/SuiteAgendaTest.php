<?php

namespace Tests\Feature;

use App\Enums\TaskKind;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/agenda: the agenda items of the feed over a range of days, for the calendars of JSP-IT Business Suite. */
class SuiteAgendaTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-08 at 9.00 in Europe/Helsinki. The default template's plan starting on Monday 2026-12-07 has
        // supervisor tasks due on 2026-12-03 ("Prepare the workstation") and 2026-12-07 ("Tour of the premises", a
        // session), and an employee task due on 2026-12-09 ("Read the handbook").
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
    }

    /** @param array<string, mixed> $query */
    private function agenda(?string $token, array $query, ?string $language = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($language !== null) {
            $headers['Accept-Language'] = $language;
        }

        return $this->get('/api/suite/agenda?'.http_build_query($query), $headers);
    }

    private function tokenFor(User $user): string
    {
        return $this->provider->sign($this->provider->person('sub-'.$user->id, $user->email, $user->role->value));
    }

    /** @return list<string> */
    private function ids(User $user, string $from, string $to): array
    {
        return array_column($this->agenda($this->tokenFor($user), ['from' => $from, 'to' => $to])->assertOk()->json('items'), 'id');
    }

    private function task(Plan $plan, string $title): PlanTask
    {
        return $plan->tasks()->where('title', $title)->sole();
    }

    public function test_the_endpoint_is_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->agenda('anything', ['from' => '2026-12-01', 'to' => '2026-12-31'])->assertNotFound();
    }

    public function test_authentication_and_roles_are_as_in_the_feed(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $range = ['from' => '2026-12-01', 'to' => '2026-12-31'];

        $this->agenda(null, $range)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer')->assertHeader('Cache-Control', 'no-store, private');
        $this->agenda('not.a.token', $range)->assertUnauthorized();
        $this->agenda($this->provider->sign($this->provider->person('sub-x', 'x@example.com', 'viewer')), $range)->assertForbidden();
        $this->employee(['email' => 'gone@example.com', 'is_active' => false]);
        $this->agenda($this->provider->sign($this->provider->person('sub-gone', 'gone@example.com', 'employee')), $range)->assertForbidden();
    }

    public function test_an_invalid_range_or_time_zone_gets_400(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->tokenFor($this->employee());
        $bad = fn (array $query, string $message) => $this->agenda($token, $query)->assertStatus(400)->assertJsonPath('message', $message)->assertHeader('Cache-Control', 'no-store, private');

        $bad([], 'invalid from');
        $bad(['to' => '2026-12-31'], 'invalid from');
        $bad(['from' => '2026-12-01'], 'invalid to');
        foreach (['2026-02-30', '2026-12-8', 'today', '08.12.2026', '2026-12-08T00:00:00', ''] as $date) {
            $bad(['from' => $date, 'to' => '2026-12-31'], 'invalid from');
            $bad(['from' => '2026-12-01', 'to' => $date], 'invalid to');
        }
        $bad(['from' => ['2026-12-01'], 'to' => '2026-12-31'], 'invalid from');
        foreach (['Mars/Olympus', '+02:00', 'europe/helsinki'] as $zone) {
            $bad(['from' => '2026-12-01', 'to' => '2026-12-31', 'tz' => $zone], 'invalid tz');
        }
        $bad(['from' => '2026-12-08', 'to' => '2026-12-07'], 'to is before from');
        // At most 92 days, counted inclusive, also over a change of daylight saving time.
        $bad(['from' => '2026-01-01', 'to' => '2026-04-03'], 'range longer than 92 days');
        $this->agenda($token, ['from' => '2026-01-01', 'to' => '2026-04-02', 'tz' => 'Europe/Helsinki'])->assertOk();
        $this->agenda($token, ['from' => '2026-03-01', 'to' => '2026-05-31'])->assertOk();
        $this->agenda($token, ['from' => '2026-12-08', 'to' => '2026-12-08'])->assertOk();
    }

    public function test_the_items_are_the_days_in_the_range_sorted_by_time(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $plan = $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer', 'job_title' => 'Designer', 'team' => 'Web']);
        $later = $this->plan($supervisor, null, ['employee_name' => 'Later Person', 'start_date' => '2027-01-11']);
        $workstation = $this->task($plan, 'Prepare the workstation');
        $tour = $this->task($plan, 'Tour of the premises');
        $tour->forceFill(['scheduled_at' => '2026-12-07 10:00:00', 'location' => 'Lobby'])->save();
        $token = $this->tokenFor($supervisor);
        $url = FakeOidcProvider::BASE_URL.'/plans/'.$plan->id;

        $response = $this->agenda($token, ['from' => '2026-12-01', 'to' => '2026-12-31', 'tz' => 'Europe/Helsinki'], 'en')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('contract', 1)->assertJsonPath('app', self::CLIENT_ID)
            ->assertJsonPath('from', '2026-12-01')->assertJsonPath('to', '2026-12-31');
        $this->assertSame([], $response->headers->getCookies(), 'The endpoint is stateless.');
        $this->assertSame([
            [
                'id' => 'task:'.$workstation->id,
                'kind' => 'agenda',
                'time' => '2026-12-03T00:00:00+02:00',
                'allDay' => true,
                'title' => 'Task due: Prepare the workstation',
                'detail' => 'Onboarding: Nora Newcomer',
                'tone' => 'danger',
                'url' => $url,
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
                'url' => $url,
                'mine' => true,
            ],
            [
                'id' => 'task:'.$tour->id,
                'kind' => 'agenda',
                'time' => '2026-12-07T10:00:00+02:00',
                'end' => '2026-12-07T10:30:00+02:00',
                'allDay' => false,
                'title' => 'Orientation session: Tour of the premises',
                'detail' => 'Lobby · Onboarding: Nora Newcomer',
                'tone' => 'danger',
                'url' => $url,
                'mine' => true,
            ],
        ], $response->json('items'));

        // Only the days in the range; a later plan's tasks come in a later range.
        $this->assertSame(['plan:'.$plan->id.':start', 'task:'.$tour->id], $this->ids($supervisor, '2026-12-04', '2026-12-07'));
        $this->assertSame([], $this->ids($supervisor, '2026-12-08', '2026-12-08'));
        $this->assertContains('plan:'.$later->id.':start', $this->ids($supervisor, '2027-01-01', '2027-01-31'));
        $this->assertNotContains('plan:'.$plan->id.':start', $this->ids($supervisor, '2027-01-01', '2027-01-31'));

        // All-day items start at midnight of the requested time zone; timed items keep their time.
        $utc = $this->agenda($token, ['from' => '2026-12-01', 'to' => '2026-12-31', 'tz' => 'UTC'])->json('items');
        $this->assertSame(['2026-12-03T00:00:00+00:00', '2026-12-07T00:00:00+00:00', '2026-12-07T08:00:00+00:00'], array_column($utc, 'time'));

        // Done tasks are not on the agenda.
        $workstation->forceFill(['completed_at' => '2026-12-03 12:00:00', 'completed_by_id' => $supervisor->id])->save();
        $this->assertNotContains('task:'.$workstation->id, $this->ids($supervisor, '2026-12-01', '2026-12-31'));
    }

    public function test_the_ids_and_items_are_the_feeds_for_the_same_day(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee();
        $plan = $this->plan($supervisor, $employee);
        $this->plan($supervisor, null, ['employee_name' => 'Second', 'start_date' => '2026-12-09']);
        // Due on Monday but scheduled for Thursday: the session on Thursday, and the deadline on Monday.
        $tour = $this->task($plan, 'Tour of the premises');
        $tour->forceFill(['scheduled_at' => '2026-12-10 14:00:00'])->save();
        $this->task($plan, 'Read the handbook')->forceFill(['kind' => TaskKind::Training, 'scheduled_at' => '2026-12-09 09:00:00', 'duration_minutes' => 60])->save();

        foreach ([$supervisor, $employee] as $user) {
            $token = $this->tokenFor($user);
            $items = $this->agenda($token, ['from' => '2026-12-01', 'to' => '2026-12-14', 'tz' => 'Europe/Helsinki', 'scope' => 'all'], 'fi')->assertOk()->json('items');
            $ids = array_column($items, 'id');
            $this->assertSame(array_unique($ids), $ids, 'The ids are unique.');
            $this->assertNotEmpty($items);

            $feed = [];
            foreach (range(1, 14) as $day) {
                $date = sprintf('2026-12-%02d', $day);
                $feed = [...$feed, ...array_filter(
                    $this->get('/api/suite/feed?date='.$date.'&tz=Europe/Helsinki', ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'fi'])->assertOk()->json('items'),
                    fn (array $item) => $item['kind'] === 'agenda',
                )];
            }
            usort($feed, fn (array $a, array $b) => [strtotime($a['time']), $a['id']] <=> [strtotime($b['time']), $b['id']]);
            $this->assertSame($feed, $items);
        }

        $ids = $this->ids($supervisor, '2026-12-01', '2026-12-14');
        $this->assertContains('task:'.$tour->id.':due', $ids);
        $this->assertContains('task:'.$tour->id, $ids);
    }

    public function test_the_agenda_respects_the_persons_permissions(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $employee = $this->employee(['name' => 'Eeva Employee']);
        $helper = $this->employee();
        $template = $this->template('First day', ['Welcome' => [
            ['Tour of the premises', 'supervisor', 0],
            ['Sign the contract', 'employee', 1],
            ['Hand over the laptop', (string) $helper->id, 2],
        ]]);
        $plan = $this->plan($supervisor, $employee, [], $template);
        $other = $this->plan($this->supervisor(), null, ['employee_name' => 'Other Person'], $template);
        $range = ['2026-12-01', '2026-12-31'];

        // At the same time, sorted by id.
        $this->assertSame(['plan:'.$plan->id.':start', 'task:'.$this->task($plan, 'Tour of the premises')->id], $this->ids($supervisor, ...$range));
        $this->assertSame(['plan:'.$plan->id.':start', 'task:'.$this->task($plan, 'Sign the contract')->id], $this->ids($employee, ...$range));
        $this->assertEqualsCanonicalizing(['plan:'.$plan->id.':start', 'plan:'.$other->id.':start'], $this->ids($this->admin(), ...$range));

        // A task in a plan the person cannot open links to My tasks.
        $items = collect($this->agenda($this->tokenFor($helper), ['from' => '2026-12-01', 'to' => '2026-12-31'])->json('items'))->keyBy('id');
        $laptop = $this->task($plan, 'Hand over the laptop');
        $this->assertEqualsCanonicalizing(['task:'.$laptop->id, 'task:'.$this->task($other, 'Hand over the laptop')->id], $items->keys()->all());
        $this->assertSame(FakeOidcProvider::BASE_URL.'/my-tasks', $items['task:'.$laptop->id]['url']);

        // Archived plans are not there.
        $plan->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->assertSame([], $this->ids($supervisor, ...$range));
    }

    public function test_the_agenda_has_at_most_500_items(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $supervisor = $this->supervisor();
        $template = $this->template('Many', ['Many' => array_map(fn (int $n) => ['Task '.$n, 'supervisor', $n % 40], range(1, 130))]);
        foreach (range(1, 4) as $n) {
            $this->plan($supervisor, null, ['employee_name' => 'Person '.$n], $template);
        }

        $items = $this->agenda($this->tokenFor($supervisor), ['from' => '2026-12-01', 'to' => '2027-02-28'])->assertOk()->json('items');

        $this->assertCount(500, $items);
        $times = array_map(fn (array $item) => strtotime($item['time']), $items);
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
        $this->assertSame(500, count(array_unique(array_column($items, 'id'))));
        foreach ($items as $item) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_.:-]{1,80}$/', $item['id']);
        }
    }
}
