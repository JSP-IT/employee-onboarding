<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use App\Newcomers\Newcomer;
use App\Newcomers\StaffNewcomers;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Onboarding\PersonalData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * The new people of Staff Manager (SUITE_NEWCOMERS_URL) offered for an onboarding plan, one plan for each
 * (App\Newcomers\StaffNewcomers).
 */
class NewcomersTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = 'https://staff.example.test';

    private FakeOidcProvider $provider;

    /** @var list<Request> */
    private array $requests = [];

    /** @var array{0: int, 1: mixed}|null What Staff Manager answers; null for a connection failure. */
    private ?array $answer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 09:00:00'));
        $this->provider = FakeOidcProvider::install('employee-onboarding');
        config(['oidc.newcomers_url' => self::STAFF]);
        $this->people(
            self::person(7, 'Nora Newcomer', '2027-01-11'),
            self::person(9, 'Otto Other', '2026-12-28', ['email' => '', 'title' => '', 'team' => '', 'supervisor' => null]),
        );
        $this->provider->others = function (Request $request) {
            if (! str_starts_with($request->url(), self::STAFF.'/')) {
                return null;
            }
            $this->requests[] = $request;

            return $this->answer === null ? Http::failedConnection() : Http::response($this->answer[1], $this->answer[0]);
        };
    }

    /**
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    private static function person(int $id, string $name, string $start, array $other = []): array
    {
        return $other + [
            'id' => 'employee:'.$id, 'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com', 'title' => 'Painter', 'team' => 'Facilities',
            'start' => $start, 'supervisor' => ['name' => 'Sanna Supervisor', 'email' => 'sanna@example.com'], 'url' => self::STAFF.'/employees/'.$id,
        ];
    }

    /** @param array<string, mixed> ...$people */
    private function people(array ...$people): void
    {
        $this->answer = [200, ['contract' => 1, 'app' => 'staff-manager', 'name' => 'Staff Manager', 'from' => '2026-12-02', 'to' => '2027-06-30', 'more' => false, 'items' => $people]];
    }

    private function signedIn(User $user): static
    {
        $this->provider->refreshToken = 'refresh-1';

        return $this->actingAs($user)->withSession([SessionTokens::SESSION_KEY => [
            'user' => $user->id, 'access' => 'access-1', 'refresh' => 'refresh-1', 'expires' => now()->getTimestamp() + 300,
        ]]);
    }

    private function sanna(): User
    {
        return $this->supervisor(['locale' => 'en', 'name' => 'Sanna Supervisor', 'email' => 'sanna@example.com']);
    }

    private function form(string $id = 'employee:7'): TestResponse
    {
        return $this->get(route('plans.create', ['newcomer' => $id]));
    }

    private static function sealedIn(TestResponse $form): string
    {
        self::assertSame(1, preg_match('/name="newcomer" value="([^"]+)"/', (string) $form->getContent(), $m));

        return html_entity_decode($m[1]);
    }

    /** @param array<string, mixed> $fields */
    private function save(User $supervisor, string $sealed, array $fields = []): TestResponse
    {
        return $this->post(route('plans.store'), $fields + [
            'employee_name' => 'Nora Newcomer', 'job_title' => 'Painter', 'team' => 'Facilities', 'start_date' => '2027-01-11', 'supervisor_id' => $supervisor->id, 'newcomer' => $sealed,
        ]);
    }

    public function test_without_the_setting_or_single_sign_on_nothing_is_offered(): void
    {
        $supervisor = $this->sanna();
        foreach ([['oidc.newcomers_url' => ''], ['oidc.newcomers_url' => self::STAFF, 'oidc.issuer' => '']] as $settings) {
            config($settings);
            $this->assertFalse(Settings::newcomersEnabled());
            $this->actingAs($supervisor)->get(route('newcomers.index'))->assertNotFound();
            $this->get(route('newcomers.count'))->assertNotFound();
            $this->post(route('newcomers.connect'))->assertNotFound();
            foreach ([route('dashboard'), route('plans.index'), route('plans.create', ['newcomer' => 'employee:7'])] as $page) {
                $this->get($page)->assertOk()->assertDontSee('newcomers', false)->assertDontSee('New employees');
            }
        }
        $this->assertSame([], $this->requests);
    }

    public function test_only_those_who_make_plans_see_the_new_people(): void
    {
        $this->signedIn($this->employee(['locale' => 'en']));
        $this->get(route('newcomers.index'))->assertForbidden();
        $this->get(route('newcomers.count'))->assertForbidden();
        $this->form()->assertForbidden();
        $this->post(route('newcomers.connect'), ['newcomer' => 'x', 'plan' => 1])->assertForbidden();
        $this->assertSame([], $this->requests);
    }

    public function test_the_new_people_are_listed_with_and_without_a_plan(): void
    {
        $supervisor = $this->sanna();
        $this->signedIn($supervisor)->get(route('newcomers.index'))->assertOk()
            ->assertSee('href="'.self::STAFF.'/employees/7"', false)->assertSee('Starts 11 Jan 2027')->assertSee('Supervisor Sanna Supervisor')
            ->assertSee('Started 28 Dec 2026')->assertSee('aria-label="Make a plan for Otto Other"', false)->assertDontSee('With a plan');
        $request = $this->requests[0];
        $this->assertSame(self::STAFF.'/api/suite/newcomers?from=2026-12-02&to=2027-06-30', $request->url());
        $this->assertSame(['Bearer access-1'], $request->header('Authorization'));
        $this->assertSame(0, Plan::query()->count(), 'Nothing is saved before a person makes a plan.');

        $this->plan($supervisor, null, ['employee_name' => 'Nora Newcomer'])->forceFill(['source_app' => 'staff-manager', 'source_id' => 'employee:7'])->save();
        $this->get(route('newcomers.index'))->assertOk()->assertSee('With a plan')->assertSee('Open the plan of Nora Newcomer')->assertDontSee('Make a plan for Nora Newcomer');

        $this->people();
        $this->get(route('newcomers.index'))->assertOk()->assertSee('Staff Manager has no new employees in this period.');
    }

    public function test_the_front_page_is_told_how_many_have_no_plan(): void
    {
        $supervisor = $this->sanna();
        $this->signedIn($supervisor)->get(route('dashboard'))->assertOk()->assertSee('data-newcomers="'.route('newcomers.count').'" hidden', false);
        $this->assertSame([], $this->requests, 'The front page does not wait for the other app.');
        $this->get(route('newcomers.count'))->assertOk()->assertExactJson(['count' => 2, 'text' => '2 new employees in Staff Manager have no onboarding plan.']);

        $this->plan($supervisor)->forceFill(['source_app' => 'staff-manager', 'source_id' => 'employee:7'])->save();
        $this->get(route('newcomers.count'))->assertOk()->assertJson(['count' => 1, 'text' => '1 new employee in Staff Manager has no onboarding plan.']);
        $this->answer = [500, 'down'];
        $this->get(route('newcomers.count'))->assertNoContent();
        $this->people();
        $this->get(route('newcomers.count'))->assertNoContent();

        // Signed in with a password: there is no token to ask with.
        $asked = count($this->requests);
        $this->withSession([SessionTokens::SESSION_KEY => null])->get(route('newcomers.count'))->assertNoContent();
        $this->assertCount($asked, $this->requests);
    }

    public function test_a_plan_is_made_from_a_new_person_with_a_template(): void
    {
        $supervisor = $this->sanna();
        $nora = $this->employee(['name' => 'Nora', 'email' => 'nora.newcomer@example.com']);
        $template = $this->template();

        $form = $this->signedIn($supervisor)->form()->assertOk()
            ->assertSee('value="Nora Newcomer"', false)->assertSee('value="Painter"', false)->assertSee('value="Facilities"', false)->assertSee('value="2027-01-11"', false)
            ->assertSee('<option value="'.$nora->id.'" selected', false)->assertSee('The details are from Staff Manager.');
        $response = $this->save($supervisor, self::sealedIn($form), ['employee_user_id' => $nora->id, 'templates' => [$template->id]]);
        $plan = Plan::query()->sole();
        $response->assertRedirect(route('plans.show', $plan));
        $this->assertSame(['staff-manager', 'employee:7', self::STAFF.'/employees/7'], [$plan->source_app, $plan->source_id, $plan->source_url]);
        $this->assertSame([$nora->id, $supervisor->id, 'Painter', 'Facilities'], [$plan->employee_user_id, $plan->supervisor_id, $plan->job_title, $plan->team]);
        $this->assertSame($template->stages()->count(), $plan->stages()->count());

        $this->get(route('plans.show', $plan))->assertOk()->assertSee('href="'.self::STAFF.'/employees/7"', false);
        // The newcomer does not get the address of their page for supervisors.
        $this->actingAs($nora)->get(route('plans.show', $plan))->assertOk()->assertDontSee(self::STAFF, false);
        $this->assertSame(['app' => 'staff-manager', 'id' => 'employee:7', 'url' => self::STAFF.'/employees/7'], PersonalData::plan($plan)['person_in_another_app']);
    }

    public function test_each_person_has_one_plan_and_the_second_try_opens_it(): void
    {
        $supervisor = $this->sanna();
        $sealed = self::sealedIn($this->signedIn($supervisor)->form());
        $this->save($supervisor, $sealed)->assertRedirect();
        $plan = Plan::query()->sole();

        // The same form again, and the person again from the list of another open page.
        $this->save($supervisor, $sealed)->assertRedirect(route('plans.show', $plan))->assertSessionHas('status', __('newcomers.has_plan'));
        $this->form()->assertRedirect(route('plans.show', $plan));
        $this->assertSame(1, Plan::query()->count());

        // Another supervisor is told of it and does not see it.
        $other = $this->supervisor(['locale' => 'en', 'email' => 'other@example.com']);
        $this->signedIn($other)->form()->assertRedirect(route('newcomers.index'))->assertSessionHas('error', __('newcomers.has_plan_elsewhere'));
        $this->get(route('newcomers.index'))->assertOk()->assertSee('Someone else supervises the plan')->assertDontSee(route('plans.show', $plan));

        // An archived plan is a plan, and a deleted one is not.
        $this->signedIn($supervisor)->post(route('plans.archive', $plan));
        $this->form()->assertRedirect(route('plans.show', $plan));
        $this->signedIn($this->admin())->delete(route('plans.destroy', $plan));
        $this->signedIn($supervisor)->form()->assertOk();
    }

    public function test_two_forms_sent_at_the_same_time_make_one_plan(): void
    {
        $supervisor = $this->sanna();
        $sealed = self::sealedIn($this->signedIn($supervisor)->form());
        // The other form is saved after this one has looked whether there is a plan.
        $first = fn () => $this->plan($supervisor, null, ['employee_name' => 'The first'])->forceFill(['source_app' => 'staff-manager', 'source_id' => 'employee:7'])->save();
        DB::listen(function (QueryExecuted $query) use (&$first) {
            if ($first !== null && str_contains($query->sql, 'source_id')) {
                [$now, $first] = [$first, null];
                $now();
            }
        });
        $response = $this->save($supervisor, $sealed);
        $response->assertRedirect(route('plans.show', Plan::query()->sole()))->assertSessionHas('status', __('newcomers.has_plan'));
        $this->assertSame('The first', Plan::query()->sole()->employee_name);
    }

    public function test_the_reference_of_a_form_cannot_be_made_up_or_borrowed(): void
    {
        $supervisor = $this->sanna();
        $other = $this->supervisor(['locale' => 'en', 'email' => 'other@example.com']);
        $sealed = self::sealedIn($this->signedIn($supervisor)->form());
        $this->signedIn($other);
        foreach ([$sealed, 'employee:7', substr($sealed, 0, -4).'AAAA'] as $value) {
            $this->from(route('plans.create'))->save($other, $value)->assertRedirect(route('plans.create'))->assertSessionHasErrors('newcomer');
        }
        $this->assertSame(0, Plan::query()->count());
    }

    public function test_a_form_with_a_mistake_keeps_the_person_without_asking_again(): void
    {
        $supervisor = $this->sanna();
        $sealed = self::sealedIn($this->signedIn($supervisor)->form());
        $back = route('plans.create', ['newcomer' => 'employee:7']);
        $this->answer = null;
        $this->from($back)->save($supervisor, $sealed, ['employee_name' => '', 'team' => 'Painting'])->assertRedirect($back);
        $form = $this->get($back)->assertOk()->assertSee('value="Painting"', false);
        $this->save($supervisor, self::sealedIn($form))->assertSessionHasNoErrors();
        $this->assertSame('employee:7', Plan::query()->sole()->source_id);
    }

    public function test_an_administrator_gets_the_supervisor_of_the_person(): void
    {
        $sanna = $this->sanna();
        $admin = $this->admin(['locale' => 'en']);
        $this->signedIn($admin)->form()->assertOk()->assertSee('<option value="'.$sanna->id.'" selected', false)->assertDontSee('has no account here');
        $sanna->forceFill(['is_active' => false])->save();
        $this->form()->assertOk()->assertSee('<option value="'.$admin->id.'" selected', false)->assertSee('The supervisor in Staff Manager is Sanna Supervisor');
        $this->form('employee:9')->assertOk()->assertSee('value="Otto Other"', false)->assertDontSee('The supervisor in Staff Manager');
    }

    public function test_a_plan_made_by_hand_is_connected_to_the_person(): void
    {
        $supervisor = $this->sanna();
        $byName = $this->plan($supervisor, null, ['employee_name' => ' nora  newcomer']);
        $byAccount = $this->plan($supervisor, $this->employee(['email' => 'nora.newcomer@example.com']), ['employee_name' => 'N.']);
        $this->plan($supervisor, null, ['employee_name' => 'Somebody Else']);
        $foreign = $this->plan($this->supervisor(['email' => 'other@example.com']), null, ['employee_name' => 'Nora Newcomer']);

        $page = $this->signedIn($supervisor)->get(route('newcomers.index'))->assertOk()->assertSee('This plan can be of the same person');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'action="'.route('newcomers.connect').'"'));
        $page->assertSee('name="plan" value="'.$byAccount->id.'"', false)->assertDontSee('name="plan" value="'.$foreign->id.'"', false);
        $sealed = self::sealedIn($page);

        $connect = fn (Plan $plan, string $with) => $this->post(route('newcomers.connect'), ['newcomer' => $with, 'plan' => $plan->id]);
        $connect($foreign, $sealed)->assertForbidden();
        $connect($byName, 'made up')->assertSessionHas('error', __('newcomers.stale_form'));
        $connect($byName, $sealed)->assertRedirect(route('plans.show', $byName));
        $this->assertSame('employee:7', $byName->refresh()->source_id);
        // Once: neither another plan for the person nor another person for the plan.
        $connect($byAccount, $sealed)->assertSessionHas('error', __('newcomers.already_connected'));
        $connect($byName, (string) Newcomer::parse(self::person(9, 'Otto Other', '2026-12-28'), 'staff-manager')?->seal($supervisor))->assertSessionHas('error', __('newcomers.already_connected'));
        $this->assertSame(1, Plan::query()->whereNotNull('source_id')->count());
    }

    public function test_it_tells_when_the_new_people_are_not_known_and_a_plan_can_be_made_by_hand(): void
    {
        $supervisor = $this->sanna();
        $this->signedIn($supervisor);
        $item = self::person(7, 'Nora Newcomer', '2027-01-11');
        $ok = fn (array $change) => [200, $change + ['contract' => 1, 'app' => 'staff-manager', 'items' => [$item]]];
        foreach ([
            'is not reachable right now' => [null, [500, 'x'], [302, '']],
            'You do not see the new employees' => [[403, ['error' => 'forbidden']]],
            'does not tell its new employees' => [[404, 'x'], [405, 'x']],
            'Your sign-in for Staff Manager has expired' => [[401, ['error' => 'invalid_token']]],
            'could not be read' => [
                [200, 'x'], $ok(['contract' => 2]), $ok(['app' => 'another-app']), $ok(['items' => 'x']), $ok(['items' => [$item, $item]]), $ok(['items' => array_fill(0, 201, $item)]),
                $ok(['items' => [['start' => '2027-02-30'] + $item]]), $ok(['items' => [['name' => ' '] + $item]]), $ok(['items' => [['id' => 'a b'] + $item]]), $ok(['items' => ['x']]),
            ],
        ] as $text => $answers) {
            foreach ($answers as $answer) {
                $this->answer = $answer;
                $this->get(route('newcomers.index'))->assertOk()->assertSee('newcomers-unknown', false)->assertSee($text)->assertDontSee('Nora Newcomer');
                $this->form()->assertRedirect(route('newcomers.index'))->assertSessionHas('error');
            }
        }
        $this->get(route('plans.create'))->assertOk();
        $this->post(route('plans.store'), ['employee_name' => 'Nora Newcomer', 'start_date' => '2027-01-11', 'supervisor_id' => $supervisor->id])->assertSessionHasNoErrors();
        $this->assertNull(Plan::query()->sole()->source_id);
    }

    public function test_what_the_other_app_writes_is_shown_as_text(): void
    {
        $this->people(self::person(7, "<script>alert(1)</script>\n Nora", '2027-01-11', ['url' => 'javascript:alert(1)', 'title' => ['x'], 'team' => str_repeat('a', 300)]));
        $this->signedIn($this->sanna())->get(route('newcomers.index'))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Nora', false)->assertDontSee('<script>alert', false)->assertDontSee('javascript:', false)
            ->assertSee(str_repeat('a', 150))->assertDontSee(str_repeat('a', 151));
    }

    public function test_more_people_than_fit_are_told(): void
    {
        $this->answer[1]['more'] = true;
        $this->signedIn($this->sanna())->get(route('newcomers.index'))->assertOk()->assertSee('has more new employees than fit here');
    }

    public function test_the_address_must_be_one_web_address(): void
    {
        foreach (['https://a.example,https://b.example' => 'takes the address of one app', 'staff:3000' => 'must start with https:// or http://'] as $url => $problem) {
            config(['oidc.newcomers_url' => $url]);
            $this->assertStringContainsString($problem, implode(' ', Settings::problems()));
        }
        config(['oidc.newcomers_url' => self::STAFF]);
        $this->assertStringNotContainsString('SUITE_NEWCOMERS_URL', implode(' ', Settings::problems()));
    }

    public function test_the_page_speaks_finnish(): void
    {
        $this->signedIn($this->supervisor(['locale' => 'fi']))->get(route('newcomers.index'))->assertOk()
            ->assertSee('Uudet työntekijät')->assertSee('Aloittaa 11.1.2027')->assertSee(StaffNewcomers::appName());
    }
}
