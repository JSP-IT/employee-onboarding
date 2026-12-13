<?php

namespace Tests\Feature;

use App\Demo\SuiteDemo;
use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Models\Plan;
use App\Models\PlanDocument;
use App\Models\PlanStage;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\Template;
use App\Models\TemplateStage;
use App\Models\TemplateTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET, POST and DELETE /api/suite/demo: the example data of JSP-IT Business Suite. */
class SuiteDemoTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    /** @var list<class-string<Model>> */
    private const MODELS = [User::class, Template::class, TemplateStage::class, TemplateTask::class, Plan::class, PlanStage::class, PlanTask::class, PlanDocument::class];

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 2026-12-08 at 9.00 in the application's time zone, Europe/Helsinki.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
    }

    /** @param array<string, string> $query */
    private function demo(string $method, ?string $token, array $query = [], ?string $language = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($language !== null) {
            $headers['Accept-Language'] = $language;
        }

        return $this->json($method, '/api/suite/demo'.($query === [] ? '' : '?'.http_build_query($query)), [], $headers);
    }

    private function token(string $subject, string $email, string $role): string
    {
        return $this->provider->sign($this->provider->person($subject, $email, $role));
    }

    private function adminToken(): string
    {
        return $this->token('sub-admin', 'admin@example.com', 'admin');
    }

    private function linkedAdmin(): User
    {
        return User::query()->where('oidc_subject', 'sub-admin')->sole();
    }

    /** @return array<string, int> the number of example rows in each table */
    private function demoRows(): array
    {
        return collect(self::MODELS)->mapWithKeys(fn (string $model) => [$model => $model::query()->where('demo', true)->count()])->all();
    }

    /** @return array<string, int> the number of real rows in each table */
    private function realRows(): array
    {
        return collect(self::MODELS)->mapWithKeys(fn (string $model) => [$model => $model::query()->where('demo', false)->count()])->all();
    }

    public function test_the_endpoint_is_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $this->demo($method, 'anything')->assertNotFound();
        }
    }

    public function test_reading_needs_a_role_and_changing_needs_the_admin_role(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $this->demo($method, null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
            $this->demo($method, 'not.a.token')->assertUnauthorized();
            $this->demo($method, $this->token('sub-x', 'x@example.com', 'viewer'))->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
        }
        foreach (['employee', 'supervisor'] as $role) {
            $token = $this->token('sub-'.$role, $role.'@example.com', $role);
            $this->demo('GET', $token)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertExactJson(['contract' => 1, 'app' => self::CLIENT_ID, 'demo' => ['present' => false, 'items' => 0]]);
            $this->demo('POST', $token)->assertForbidden();
            $this->demo('DELETE', $token)->assertForbidden();
        }
        $this->employee(['email' => 'gone@example.com', 'is_active' => false, 'role' => 'admin']);
        $this->demo('POST', $this->token('sub-gone', 'gone@example.com', 'admin'))->assertForbidden();

        $this->assertSame(0, array_sum($this->demoRows()));
        $this->assertSame(0, Plan::query()->count());
    }

    public function test_post_adds_marked_example_data_and_post_again_replaces_it(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->adminToken();
        $real = $this->plan($this->supervisor(['name' => 'Real Supervisor']), null, ['employee_name' => 'Real Person']);
        $realBefore = $real->refresh()->getAttributes();
        $this->demo('GET', $token)->assertOk(); // Links the administrator.
        $realRows = $this->realRows();

        $started = microtime(true);
        $response = $this->demo('POST', $token, [], 'en')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertLessThan(5, microtime(true) - $started, 'Adding the example data is fast.');

        $rows = $this->demoRows();
        $items = array_sum($rows) + 1; // The empty organisation name was filled in too.
        $response->assertExactJson(['contract' => 1, 'app' => self::CLIENT_ID, 'demo' => ['present' => true, 'items' => $items]]);
        $this->assertSame($items, SuiteDemo::count());
        $this->assertSame(5, $rows[User::class]);
        $this->assertSame(5, $rows[Template::class]);
        $this->assertSame(10, $rows[Plan::class]);
        $this->assertGreaterThan(100, $rows[PlanTask::class]);
        // The warehouse newcomer's occupational safety card in Document Expiry Tracker, as an example without a link.
        $card = PlanDocument::query()->where('demo', true)->sole();
        $this->assertSame(['Occupational safety card', 'valid', '2031-10-08', null, 'Antti Laine'], [
            $card->title, $card->status, $card->expiry_on?->toDateString(), $card->url, Plan::query()->findOrFail($card->plan_id)->employee_name,
        ]);
        // Every row of the example plans and templates is marked; the real data is as it was.
        $this->assertSame(0, PlanTask::query()->where('demo', false)->whereIn('plan_id', Plan::query()->where('demo', true)->select('id'))->count());
        $this->assertSame(0, TemplateStage::query()->where('demo', false)->whereIn('template_id', Template::query()->where('demo', true)->select('id'))->count());
        $this->assertSame($realRows, $this->realRows());
        $this->assertSame($realBefore, $real->refresh()->getAttributes());
        $this->assertFalse($this->linkedAdmin()->demo);

        $statuses = Plan::query()->where('demo', true)->pluck('status')->map(fn (PlanStatus $status) => $status->value)->countBy()->sortKeys()->all();
        $this->assertSame(['active' => 5, 'archived' => 2, 'completed' => 3], $statuses);
        $this->assertSame('Example Ltd', Setting::current()->organization_name);

        // The example people cannot sign in: no password, no single sign-on subject and an address that cannot exist.
        foreach (User::query()->where('demo', true)->get() as $person) {
            $this->assertStringEndsWith('@demo.invalid', $person->email);
            $this->assertNull($person->password);
            $this->assertNull($person->oidc_subject);
            $this->assertMatchesRegularExpression('/^[A-ZÄÖ][a-zäö]+ [A-ZÄÖ][a-zäö]+$/u', $person->name);
        }

        // Nothing in the future: completions and confirmations are at most now.
        $this->assertSame(0, PlanTask::query()->where('completed_at', '>', now()->toDateTimeString())->count());
        $this->assertSame(0, PlanTask::query()->where('confirmed_at', '>', now()->toDateTimeString())->count());

        // A second POST leaves one fresh set.
        $this->demo('POST', $token, [], 'en')->assertOk()->assertJsonPath('demo.items', $items);
        $this->assertSame($rows, $this->demoRows());
        $this->assertSame(1, User::query()->where('email', 'maija.virtanen@demo.invalid')->count());
        $this->assertSame($realBefore, $real->refresh()->getAttributes());
        $this->demo('GET', $token)->assertOk()->assertJsonPath('demo.present', true)->assertJsonPath('demo.items', $items);
    }

    public function test_the_example_data_is_in_the_requested_language(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->adminToken();

        $this->demo('POST', $token, [], 'fi')->assertOk();
        $this->assertTrue(Template::query()->where('name', 'Ensimmäinen työpäivä')->exists());
        $this->assertSame('Esimerkki Oy', Setting::current()->organization_name);
        $this->assertSame(['fi'], User::query()->where('demo', true)->distinct()->pluck('locale')->all());

        $this->demo('POST', $token, [], 'en-GB,en;q=0.9')->assertOk();
        $this->assertTrue(Template::query()->where('name', 'First working day')->exists());
        $this->assertFalse(Template::query()->where('name', 'Ensimmäinen työpäivä')->exists());
        $this->assertSame('Example Ltd', Setting::current()->organization_name);

        // Other languages get the application's default language, Finnish.
        $this->demo('POST', $token, [], 'de')->assertOk();
        $this->assertTrue(Template::query()->where('name', 'Ensimmäinen työpäivä')->exists());
    }

    public function test_an_invalid_time_zone_gets_400(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        foreach (['Mars/Olympus', '+02:00', 'europe/helsinki'] as $zone) {
            $this->demo('POST', $this->adminToken(), ['tz' => $zone])->assertStatus(400)->assertJsonPath('message', 'invalid tz');
        }
        $this->assertSame(0, SuiteDemo::count());
    }

    public function test_the_summary_and_todays_feed_have_something_for_the_administrator(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        // A weekday morning, a Saturday just after midnight and a Sunday evening.
        foreach (['2026-12-08 09:00:00', '2026-12-12 00:20:00', '2026-12-13 21:00:00'] as $now) {
            $this->travelTo(CarbonImmutable::parse($now));
            $token = $this->adminToken();
            $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en'];
            $this->demo('POST', $token, [], 'en')->assertOk();
            $admin = $this->linkedAdmin();

            $summary = collect($this->get('/api/suite/summary', $headers)->assertOk()->json('items'))->keyBy('id');
            $this->assertSame(['my_open_tasks', 'my_overdue_tasks', 'overdue_tasks', 'active_plans'], $summary->keys()->all());
            foreach ($summary as $item) {
                $this->assertGreaterThan(0, $item['value'], $item['id'].' at '.$now);
            }
            $this->assertSame('danger', $summary['my_overdue_tasks']['tone']);

            $items = collect($this->get('/api/suite/feed', $headers)->assertOk()->assertJsonPath('date', substr($now, 0, 10))->json('items'));
            $agenda = $items->where('kind', 'agenda');
            $activity = $items->where('kind', 'activity');
            // The administrator's own tasks of the day: a session at 13.00 and a task due today.
            $mine = PlanTask::query()->assignedTo($admin)->whereNull('completed_at')->pluck('id')->map(fn (int $id) => 'task:'.$id)->all();
            $this->assertNotEmpty(array_intersect($mine, $agenda->pluck('id')->all()), 'An agenda item of the administrator at '.$now);
            $this->assertContains(substr($now, 0, 10).'T13:00:00+02:00', $agenda->pluck('time')->all());
            $this->assertTrue($agenda->contains(fn (array $item) => str_starts_with($item['title'], 'First day: ')));
            // Done earlier today, by the administrator among others.
            $this->assertGreaterThanOrEqual(3, $activity->count(), 'Activity at '.$now);
            foreach ($activity as $item) {
                $this->assertLessThanOrEqual(now()->getTimestamp(), strtotime($item['time']));
                $this->assertSame(substr($now, 0, 10), substr($item['time'], 0, 10));
            }
            $this->assertTrue($activity->contains(fn (array $item) => str_contains($item['detail'], 'Done by '.$admin->name)));
        }
    }

    public function test_the_dates_follow_the_requested_time_zone(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        // 20.00 in Helsinki is already 7.00 on Wednesday in Auckland.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 20:00:00'));
        $token = $this->adminToken();

        $this->demo('POST', $token, ['tz' => 'Pacific/Auckland'], 'en')->assertOk();

        $this->assertTrue(Plan::query()->where('demo', true)->where('start_date', '2026-12-09')->exists());
        $items = collect($this->get('/api/suite/feed?date=2026-12-09&tz=Pacific/Auckland', ['Authorization' => 'Bearer '.$token])->assertOk()->json('items'));
        $this->assertContains('2026-12-09T13:00:00+13:00', $items->pluck('time')->all());
        $this->assertNotEmpty($items->where('kind', 'activity')->all());
    }

    public function test_delete_removes_only_the_example_data_and_lets_real_data_go_of_it(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->adminToken();
        $supervisor = $this->supervisor(['name' => 'Real Supervisor']);
        $realPlan = $this->plan($supervisor, null, ['employee_name' => 'Real Person']);
        $this->demo('POST', $token, [], 'en')->assertOk();
        $admin = $this->linkedAdmin();
        $maija = User::query()->where('email', 'maija.virtanen@demo.invalid')->sole();
        $laura = User::query()->where('email', 'laura.makinen@demo.invalid')->sole();
        $mikko = User::query()->where('email', 'mikko.korhonen@demo.invalid')->sole();

        // Real data that refers to example data, made in the application after the example data was added.
        $supervised = $this->plan($maija, $laura, ['employee_name' => 'Laura Mäkinen']);
        $assigned = $realPlan->tasks()->where('title', 'Prepare the workstation')->sole();
        $assigned->forceFill(['responsible' => Responsible::User, 'responsible_user_id' => $mikko->id, 'completed_at' => now(), 'completed_by_id' => $mikko->id])->save();
        $templateTask = TemplateTask::query()->where('demo', false)->firstOrFail();
        $templateTask->forceFill(['responsible' => Responsible::User, 'responsible_user_id' => $mikko->id])->save();
        $this->actingAs($admin)->post(route('templates.duplicate', Template::query()->where('demo', true)->firstOrFail()))->assertRedirect();
        $copied = Template::query()->latest('id')->firstOrFail();
        $this->assertFalse($copied->demo);
        $this->assertSame(0, TemplateTask::query()->whereIn('template_stage_id', $copied->stages()->select('id'))->where('demo', true)->count());
        // A task added to an example plan goes with the plan, as when the plan is deleted.
        $examplePlan = Plan::query()->where('demo', true)->where('status', 'active')->firstOrFail();
        $added = PlanTask::query()->forceCreate(['plan_id' => $examplePlan->id, 'plan_stage_id' => $examplePlan->stages()->value('id'), 'title' => 'Added', 'due_date' => '2026-12-10']);
        // A document added by an example person to a real plan stays, without naming them; one added to an example
        // plan goes with it.
        $kept = (new PlanDocument)->forceFill(['plan_id' => $realPlan->id, 'app' => 'document-expiry-tracker', 'document_id' => '7', 'title' => 'Work permit', 'added_by_id' => $maija->id, 'added_at' => now()]);
        $kept->save();
        (new PlanDocument)->forceFill(['plan_id' => $examplePlan->id, 'app' => 'document-expiry-tracker', 'document_id' => '8', 'title' => 'Driving licence', 'added_at' => now()])->save();
        $realRows = $this->realRows();

        $this->demo('DELETE', $token)->assertOk()->assertExactJson(['contract' => 1, 'app' => self::CLIENT_ID, 'demo' => ['present' => false, 'items' => 0]]);

        $this->assertSame(array_fill_keys(self::MODELS, 0), $this->demoRows());
        $this->assertSame(array_replace($realRows, [PlanTask::class => $realRows[PlanTask::class] - 1, PlanDocument::class => 1]), $this->realRows());
        $this->assertNull($kept->refresh()->added_by_id);
        $this->assertNull(PlanTask::query()->find($added->id));
        $this->assertNull(Setting::current()->organization_name);
        $this->assertFalse(Setting::current()->demo);
        // The plan supervised by an example person moved to the administrator and keeps the employee's name.
        $supervised->refresh();
        $this->assertSame([$admin->id, null, 'Laura Mäkinen'], [$supervised->supervisor_id, $supervised->employee_user_id, $supervised->employee_name]);
        // The example person's task moved to the plan's supervisor; the completion no longer names them.
        $assigned->refresh();
        $this->assertSame([Responsible::Supervisor, null, null], [$assigned->responsible, $assigned->responsible_user_id, $assigned->completed_by_id]);
        $this->assertNotNull($assigned->completed_at);
        $this->assertSame([Responsible::Supervisor, null], [$templateTask->refresh()->responsible, $templateTask->responsible_user_id]);
        $this->assertTrue(Template::query()->whereKey($copied->id)->exists());
        $this->assertSame($admin->id, $copied->refresh()->created_by_id);

        // The application works as if there never was example data.
        $this->actingAs($admin->refresh());
        foreach ([route('dashboard'), route('plans.index', ['status' => 'all']), route('plans.show', $supervised), route('plans.show', $realPlan), route('templates.index'), route('users.index'), route('tasks.mine')] as $url) {
            $this->get($url)->assertOk();
        }
        $this->demo('GET', $token)->assertOk()->assertJsonPath('demo.present', false);
        // Deleting again changes nothing.
        $this->demo('DELETE', $token)->assertOk()->assertJsonPath('demo.items', 0);
        $this->assertSame(array_replace($realRows, [PlanTask::class => $realRows[PlanTask::class] - 1, PlanDocument::class => 1]), $this->realRows());
    }

    public function test_a_real_organisation_name_is_kept(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $token = $this->adminToken();
        Setting::current()->update(['organization_name' => 'Real Company Ltd']);

        $this->demo('POST', $token, [], 'en')->assertOk();
        $this->assertSame('Real Company Ltd', Setting::current()->organization_name);
        $this->demo('DELETE', $token)->assertOk();
        $this->assertSame('Real Company Ltd', Setting::current()->organization_name);

        // A name typed in the settings after the example data filled it in is real.
        Setting::current()->update(['organization_name' => null]);
        $this->demo('POST', $token, [], 'en')->assertOk();
        $this->actingAs($this->linkedAdmin())->put(route('settings.update'), ['organization_name' => 'Typed Ltd', 'due_soon_days' => 3, 'retention_months' => 24])->assertRedirect();
        $this->demo('DELETE', $token)->assertOk();
        $this->assertSame('Typed Ltd', Setting::current()->organization_name);
    }

    public function test_example_people_cannot_sign_in_or_be_linked_by_single_sign_on(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->demo('POST', $this->adminToken(), [], 'en')->assertOk();
        $maija = User::query()->where('email', 'maija.virtanen@demo.invalid')->sole();

        // No password works.
        foreach (['demo-password', 'correct horse battery'] as $password) {
            $this->post(route('login'), ['email' => $maija->email, 'password' => $password])->assertSessionHasErrors('email');
        }
        $this->assertGuest();

        // A token with the same, even verified, address is not linked to the example person.
        $this->get('/api/suite/summary', ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->token('sub-maija', $maija->email, 'supervisor')])
            ->assertForbidden();
        $this->assertNull($maija->refresh()->oidc_subject);
        $this->assertSame(0, User::query()->where('oidc_subject', 'sub-maija')->count());
    }

    public function test_the_example_data_never_triggers_real_notifications_or_scheduled_work(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        Mail::fake();
        Notification::fake();
        $token = $this->adminToken();
        $old = $this->plan($this->supervisor(), null, ['employee_name' => 'Old Real']);
        $old->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()->subMonths(3)])->save();
        Setting::current()->update(['retention_months' => 1]);

        $this->demo('POST', $token, [], 'en')->assertOk();
        $archived = Plan::query()->where('demo', true)->where('status', 'archived')->pluck('id')->all();
        $this->assertCount(2, $archived);

        // The scheduled purge of archived plans skips the example plans, which are older than the retention period.
        $this->artisan('onboarding:purge-archived')->assertSuccessful();
        $this->assertNull(Plan::query()->find($old->id));
        $this->assertSame(2, Plan::query()->whereIn('id', $archived)->count());

        // The suite pages keep showing the example data.
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->assertNotEmpty($this->get('/api/suite/feed', $headers)->assertOk()->json('items'));
        $this->assertNotEmpty($this->get('/api/suite/agenda?from=2026-12-01&to=2026-12-31', $headers)->assertOk()->json('items'));

        // Nothing is sent to anybody, least of all to the .invalid addresses of the example people.
        $this->demo('DELETE', $token)->assertOk();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }
}
