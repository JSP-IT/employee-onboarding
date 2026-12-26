<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\PlanTask;
use App\Models\User;
use App\Onboarding\TaskCompletion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * The dashboard's Today shows the same as this app: what is overdue or waiting comes from the agenda (GET
 * /api/suite/agenda with scope=all) and the day from the feed, and both have to agree with the numbers of the summary, the
 * app's own dashboard and My tasks.
 */
class SuiteTodayTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-08';

    private FakeOidcProvider $provider;

    private User $person;

    /** The person's own onboarding, supervised by a colleague. */
    private Plan $own;

    /** An onboarding that the person supervises, when the role allows it. */
    private Plan $supervised;

    /** A colleague's onboarding, where one task is the person's. */
    private Plan $colleagues;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday. The plans start on Monday 2026-12-07.
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 09:00:00'));
        $this->provider = FakeOidcProvider::install('employee-onboarding');
    }

    /** @return array<string, array{UserRole}> */
    public static function roles(): array
    {
        return array_combine(array_column(UserRole::cases(), 'value'), array_map(fn (UserRole $role) => [$role], UserRole::cases()));
    }

    /** @return array<string, array{UserRole, list<string>, list<string>}> */
    public static function waitingTasks(): array
    {
        $own = ['own: employee late', 'colleague: person late'];
        // A supervisor who is being onboarded sees their own plan on the dashboard, with everyone's tasks.
        $supervisor = [...$own, 'own: supervisor late', 'supervised: supervisor late', 'supervised: employee late', 'supervised: person late', 'own: person late'];

        return [
            'employee' => [UserRole::Employee, ['own: employee late', 'own: person late', 'supervised: person late', 'colleague: person late'], []],
            'supervisor' => [UserRole::Supervisor, $supervisor, ['own: supervisor late', 'supervised: employee late']],
            'admin' => [UserRole::Admin, [...$supervisor, 'colleague: supervisor late', 'colleague: employee late'], ['own: supervisor late', 'supervised: employee late', 'colleague: supervisor late', 'colleague: employee late']],
        ];
    }

    private function onboardings(UserRole $role): void
    {
        $this->person = User::factory()->create(['role' => $role, 'email' => 'person@example.com', 'oidc_subject' => 'sub-person', 'name' => 'Same Name']);
        // The same name: people are compared by the user, never by the name.
        $colleague = $this->supervisor(['name' => 'Same Name']);
        $newcomer = $this->employee(['name' => 'Same Name']);
        $someone = $this->supervisor();
        $make = function (string $name, User $supervisor, User $employee): Plan {
            $tasks = [];
            foreach (['late' => -2, 'today' => 1, 'later' => 3] as $when => $offset) {
                $tasks[] = [$name.': supervisor '.$when, 'supervisor', $offset];
                $tasks[] = [$name.': employee '.$when, 'employee', $offset, ['requires_confirmation' => true]];
                $tasks[] = [$name.': person '.$when, (string) $this->person->id, $offset];
            }

            return $this->plan($supervisor, $employee, ['employee_name' => 'Newcomer '.$name], $this->template($name, ['Stage' => $tasks]));
        };
        $this->own = $make('own', $colleague, $this->person);
        $this->supervised = $make('supervised', $role === UserRole::Employee ? $colleague : $this->person, $newcomer);
        $this->colleagues = $make('colleague', $colleague, $newcomer);
        // Archived and finished onboardings wait for nobody.
        $make('archived', $someone, $this->person)->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
    }

    private function task(string $title): PlanTask
    {
        return PlanTask::query()->where('title', $title)->sole();
    }

    /** @return array<string, string> */
    private function headers(string $language = 'en'): array
    {
        $claims = $this->provider->person('sub-person', 'person@example.com', $this->person->role->value);

        return ['Accept' => 'application/json', 'Accept-Language' => $language, 'Authorization' => 'Bearer '.$this->provider->sign($claims)];
    }

    /**
     * The agenda as Today asks for it: 84 days back and 7 ahead.
     *
     * @return Collection<string, array<string, mixed>>
     */
    private function agenda(string $scope = '&scope=all', string $language = 'en'): Collection
    {
        return collect($this->get('/api/suite/agenda?from=2026-09-15&to=2026-12-15&tz=Europe/Helsinki'.$scope, $this->headers($language))->assertOk()->json('items'))->keyBy('id');
    }

    /**
     * The open tasks before today, as the dashboard picks them, without the confirmations.
     *
     * @return Collection<string, array<string, mixed>>
     */
    private function late(): Collection
    {
        return $this->agenda()->filter(fn (array $i) => $i['time'] < self::TODAY && in_array($i['tone'], ['warning', 'danger'], true) && ! str_ends_with($i['id'], ':confirm'));
    }

    /** @return Collection<string, int> */
    private function numbers(): Collection
    {
        return collect($this->get('/api/suite/summary', $this->headers())->assertOk()->json('items'))->pluck('value', 'id');
    }

    /** @return list<string> */
    private function names(Collection $items): array
    {
        return $items->pluck('title')->map(fn (string $title) => str_replace('Task due: ', '', $title))->values()->all();
    }

    /**
     * @param  list<string>  $waiting
     * @param  list<string>  $others
     */
    #[DataProvider('waitingTasks')]
    public function test_the_late_tasks_of_the_agenda_are_the_overdue_ones_of_the_app(UserRole $role, array $waiting, array $others): void
    {
        $this->onboardings($role);

        $late = $this->late();
        $numbers = $this->numbers();

        $this->assertEqualsCanonicalizing($waiting, $this->names($late));
        $this->assertSame(['danger'], $late->pluck('tone')->unique()->values()->all());
        $this->assertEqualsCanonicalizing($others, $this->names($late->where('mine', false)));

        // The person's own are the overdue tasks of My tasks.
        $this->assertCount($numbers['my_overdue_tasks'], $late->where('mine', true));
        $this->actingAs($this->person)->get(route('tasks.mine'))->assertOk()
            ->assertViewHas('open', fn (Collection $open) => $open->filter(fn (PlanTask $t) => $t->due_date->lessThan(today()))->count() === $numbers['my_overdue_tasks']);

        // Those in the onboardings that the person follows are the overdue tasks of the supervisor dashboard. The rest are
        // the person's own tasks in the others' onboardings.
        if ($role !== UserRole::Employee) {
            $inOthers = $late->where('url', FakeOidcProvider::BASE_URL.'/my-tasks');
            $this->assertCount($role === UserRole::Admin ? 0 : 1, $inOthers);
            $this->assertCount($numbers['overdue_tasks'], $late->diffKeys($inOthers));
            $this->get(route('dashboard'))->assertOk()->assertViewHas('stats', fn (array $stats) => $stats['overdue'] === $numbers['overdue_tasks']);
        }
    }

    #[DataProvider('roles')]
    public function test_the_days_tasks_are_the_same_in_the_agenda_the_feed_and_the_app(UserRole $role): void
    {
        $this->onboardings($role);

        $agenda = $this->agenda()->filter(fn (array $i) => str_starts_with($i['time'], self::TODAY));
        $feed = collect($this->get('/api/suite/feed?date='.self::TODAY.'&tz=Europe/Helsinki', $this->headers())->assertOk()->json('items'))->where('kind', 'agenda')->keyBy('id');

        $this->assertCount(['employee' => 4, 'supervisor' => 7, 'admin' => 9][$role->value], $agenda);
        $this->assertSame(['warning'], $agenda->pluck('tone')->unique()->values()->all());
        $this->assertEquals($agenda->sortKeys()->all(), $feed->sortKeys()->all());
        $this->actingAs($this->person)->get(route('tasks.mine'))
            ->assertViewHas('open', fn (Collection $open) => $open->filter(fn (PlanTask $t) => $t->due_date->equalTo(today()))->count() === $agenda->where('mine', true)->count());
    }

    #[DataProvider('roles')]
    public function test_without_the_scope_the_agenda_has_only_the_persons_own_tasks(UserRole $role): void
    {
        $this->onboardings($role);
        $this->doneByAnother('own: employee late');

        foreach (['', '&scope=mine', '&scope[]=all'] as $scope) {
            $items = $this->agenda($scope)->filter(fn (array $i) => str_starts_with($i['id'], 'task:'));

            $this->assertSame([true], $items->pluck('mine')->unique()->values()->all(), $scope);
            $this->assertSame([], $items->filter(fn (array $i) => str_ends_with($i['id'], ':confirm'))->all(), $scope);
        }
    }

    public function test_a_supervisor_or_an_employee_does_not_get_what_the_app_does_not_show(): void
    {
        $this->onboardings(UserRole::Supervisor);

        $titles = $this->names($this->agenda());
        $this->assertNotContains('colleague: employee late', $titles);
        $this->assertNotContains('colleague: supervisor today', $titles);
        $this->assertNotContains('First day: Newcomer colleague', $titles);
        $this->actingAs($this->person)->get(route('plans.show', $this->colleagues))->assertForbidden();

        // The same person as an employee, still named as the supervisor of a plan: the tasks are theirs, the plan is not.
        $this->person->forceFill(['role' => UserRole::Employee])->save();
        $titles = $this->names($this->agenda());
        $this->assertContains('supervised: supervisor late', $titles);
        $this->assertNotContains('supervised: employee late', $titles);
        $this->assertNotContains('own: supervisor late', $titles);
    }

    public function test_a_done_task_no_longer_waits_and_a_task_becomes_late_the_next_day(): void
    {
        $this->onboardings(UserRole::Supervisor);
        $before = $this->late()->count();

        (new TaskCompletion)->complete($this->task('supervised: supervisor late'), $this->person);
        $this->assertCount($before - 1, $this->late());
        $this->assertNotContains('supervised: supervisor late', $this->names($this->agenda()));

        $this->travelTo(now()->addDay());
        $late = $this->agenda()->filter(fn (array $i) => $i['time'] < '2026-12-09' && $i['tone'] === 'danger');
        $this->assertCount($before - 1 + 7, $late);
        $this->assertCount($this->numbers()['my_overdue_tasks'], $late->where('mine', true));
    }

    public function test_the_others_tasks_tell_who_is_responsible(): void
    {
        $this->onboardings(UserRole::Admin);
        $this->colleagues->forceFill(['supervisor_id' => null])->save();
        $details = fn (string $language) => $this->agenda('&scope=all', $language)->pluck('detail', 'id');
        $supervisor = 'task:'.$this->task('colleague: supervisor late')->id;

        $this->assertSame('Onboarding: Newcomer colleague · Responsible: No supervisor', $details('en')[$supervisor]);
        $this->assertSame('Perehdytys: Newcomer colleague · Vastuuhenkilö: Ei esihenkilöä', $details('fi')[$supervisor]);
        $this->assertSame('Onboarding: Newcomer own', $details('en')['task:'.$this->task('own: employee late')->id]);
    }

    private function doneByAnother(string $title): PlanTask
    {
        $task = $this->task($title);
        $task->forceFill(['completed_at' => '2026-12-04 23:30:00', 'completed_by_id' => $this->employee(['name' => 'Helper'])->id])->save();

        return $task;
    }

    #[DataProvider('roles')]
    public function test_a_confirmation_waits_for_the_new_employee_only(UserRole $role): void
    {
        $this->onboardings($role);
        $mine = $this->doneByAnother('own: employee late');
        $this->doneByAnother('supervised: employee late');
        $this->doneByAnother('colleague: employee late');

        $confirm = $this->agenda()->filter(fn (array $i) => str_ends_with($i['id'], ':confirm'));

        $this->assertSame([[
            'id' => 'task:'.$mine->id.':confirm',
            'kind' => 'agenda',
            'time' => '2026-12-04T00:00:00+02:00',
            'allDay' => true,
            'title' => 'Waiting for your confirmation: own: employee late',
            'detail' => 'Onboarding: Newcomer own · Done by Helper',
            'tone' => 'warning',
            'url' => FakeOidcProvider::BASE_URL.'/plans/'.$this->own->id,
            'mine' => true,
        ]], $confirm->values()->all());
        if ($role === UserRole::Employee) {
            $this->assertSame(1, $this->numbers()['to_confirm']);
        }

        // Confirmed in the app, it is gone.
        $this->actingAs($this->person)->post(route('tasks.confirm', $mine))->assertSessionHasNoErrors();
        $this->assertNotNull($mine->refresh()->confirmed_at);
        $this->assertSame([], $this->agenda()->filter(fn (array $i) => str_ends_with($i['id'], ':confirm'))->all());
    }

    public function test_the_supervisor_confirms_for_a_newcomer_without_an_account(): void
    {
        $this->onboardings(UserRole::Supervisor);
        $this->supervised->forceFill(['employee_user_id' => null])->save();
        $this->colleagues->forceFill(['employee_user_id' => null])->save();
        $task = $this->doneByAnother('supervised: employee late');
        $this->doneByAnother('colleague: employee late');
        $ids = fn () => $this->agenda()->keys()->filter(fn (string $id) => str_ends_with($id, ':confirm'))->values()->all();

        $this->assertSame(['task:'.$task->id.':confirm'], $ids());

        // An employee cannot record it in the app, so it does not wait for them either.
        $this->person->forceFill(['role' => UserRole::Employee])->save();
        $this->assertSame([], $ids());
    }

    public function test_a_session_that_was_held_is_over_but_its_task_is_late_until_it_is_done(): void
    {
        $this->onboardings(UserRole::Employee);
        // Held on Monday, and to be marked done by Friday: over. Due on the day it was held: still open.
        $this->task('own: employee later')->forceFill(['scheduled_at' => '2026-12-07 10:00:00'])->save();
        $this->task('own: employee late')->forceFill(['scheduled_at' => $this->task('own: employee late')->due_date->toDateString().' 10:00:00'])->save();

        $tones = $this->agenda()->pluck('tone', 'id');

        $this->assertSame('neutral', $tones['task:'.$this->task('own: employee later')->id]);
        $this->assertSame('warning', $tones['task:'.$this->task('own: employee later')->id.':due']);
        $this->assertSame('danger', $tones['task:'.$this->task('own: employee late')->id]);
    }

    public function test_the_first_days_are_mine_for_the_newcomer_and_the_supervisor(): void
    {
        $this->onboardings(UserRole::Admin);

        $starts = $this->agenda()->filter(fn (array $i) => str_ends_with($i['id'], ':start'));

        $this->assertSame(
            ['First day: Newcomer colleague' => false, 'First day: Newcomer own' => true, 'First day: Newcomer supervised' => true],
            $starts->pluck('mine', 'title')->sortKeys()->all(),
        );
        // The day has passed: over, not waiting.
        $this->assertSame(['neutral'], $starts->pluck('tone')->unique()->values()->all());
    }

    public function test_the_persons_own_items_are_kept_when_there_are_too_many(): void
    {
        $this->onboardings(UserRole::Admin);
        $tasks = array_map(fn (int $n) => ['Another '.$n, 'supervisor', 1], range(1, 60));
        $this->plan($this->supervisor(), null, ['employee_name' => 'A lot'], $this->template('Many', ['Many' => $tasks]));
        $session = $this->task('own: person today');
        $session->forceFill(['scheduled_at' => self::TODAY.' 15:00:00'])->save();

        $feed = collect($this->get('/api/suite/feed', $this->headers())->assertOk()->json('items'));

        $this->assertCount(50, $feed);
        $this->assertSame('task:'.$session->id, $feed->last()['id']);
        $this->assertCount(5, $feed->where('mine', true));
    }
}
