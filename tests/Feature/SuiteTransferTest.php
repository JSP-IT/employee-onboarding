<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Enums\Responsible;
use App\Enums\TaskKind;
use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\PlanBooking;
use App\Models\PlanDocument;
use App\Models\PlanStage;
use App\Models\PlanTask;
use App\Models\Setting;
use App\Models\Template;
use App\Models\TemplateStage;
use App\Models\TemplateTask;
use App\Models\User;
use App\Transfer\SuiteData;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** GET /api/suite/export, GET and POST /api/suite/import: moving to another suite installation (integration contract 1). */
class SuiteTransferTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    /** The tables of the application, in an order in which they can be emptied. */
    private const TABLES = ['plan_documents', 'plan_bookings', 'plan_tasks', 'plan_stages', 'plans', 'template_tasks', 'template_stages', 'templates', 'sessions', 'users', 'settings'];

    private const EXPORT_ID = '0b9d7f0e-2f4c-4b7a-9a51-7d1c3e5f2a10';

    private FakeOidcProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
        Mail::fake();
        Notification::fake();
    }

    private function token(string $role = 'admin', string $subject = 'sub-a', string $email = 'admin@example.com'): string
    {
        return $this->provider->sign($this->provider->person($subject, $email, $role));
    }

    /** @param array<string, mixed>|null $body */
    private function api(string $method, string $path, ?string $token, ?array $body = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->json($method, $path, $body ?? [], $headers);
    }

    /** @return array<string, mixed> */
    private function export(): array
    {
        return $this->api('GET', '/api/suite/export', $this->token())->assertOk()
            ->assertHeader('Content-Type', 'application/json')->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<array{from: string, to: string}>  $rewrites
     */
    private function import(array $document, array $rewrites = []): TestResponse
    {
        return $this->api('POST', '/api/suite/import', $this->token(), ['contract' => 1, 'exportId' => self::EXPORT_ID, 'document' => $document, 'urlRewrites' => $rewrites]);
    }

    /** An installation without any data, as after a fresh start. */
    private function emptyInstallation(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->delete();
        }
    }

    private function caller(): User
    {
        return User::query()->where('email', 'admin@example.com')->sole();
    }

    /**
     * Varied own data of every kind: templates and plans with stages and tasks, completions and confirmations, a task
     * from another suite app, people in several roles (one deactivated) and the settings.
     *
     * @return array{maija: User, plan: Plan}
     */
    private function fill(): array
    {
        $admin = $this->caller();
        $maija = User::factory()->create(['name' => 'Maija Virtanen', 'email' => 'Maija.Virtanen@Example.com', 'role' => UserRole::Supervisor, 'locale' => 'en', 'oidc_subject' => 'sub-m']);
        $laura = User::factory()->create(['name' => 'Laura Mäkinen', 'email' => 'laura@example.com', 'role' => UserRole::Employee, 'locale' => 'fi']);
        $former = User::factory()->create(['name' => 'Former Colleague', 'email' => 'former@example.com', 'role' => UserRole::Employee, 'locale' => null, 'is_active' => false]);

        $template = Template::query()->forceCreate(['name' => 'Ensimmäinen päivä', 'description' => "Kaikille\nuusille", 'created_by_id' => $admin->id, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-07-01 12:30:00']);
        $stage = TemplateStage::query()->forceCreate(['template_id' => $template->id, 'name' => 'Ennen aloitusta', 'position' => 1]);
        TemplateTask::query()->forceCreate([
            'template_stage_id' => $stage->id, 'title' => 'Tilaa kulkukortti', 'instructions' => '  Ks. ohje  ', 'resource_url' => 'https://checklists.old.example/checklists/3',
            'kind' => TaskKind::Task, 'responsible' => Responsible::User, 'responsible_user_id' => $maija->id, 'due_offset' => -5, 'requires_confirmation' => false,
        ]);
        TemplateTask::query()->forceCreate([
            'template_stage_id' => $stage->id, 'title' => 'Perehdytys', 'kind' => TaskKind::Session, 'responsible' => Responsible::Supervisor, 'due_offset' => 0,
            'duration_minutes' => 60, 'requires_confirmation' => true,
        ]);
        Template::query()->forceCreate(['name' => 'Vanha', 'is_active' => false]);

        $plan = Plan::query()->forceCreate([
            'employee_name' => 'Laura Mäkinen', 'employee_user_id' => $laura->id, 'job_title' => 'Asiantuntija', 'team' => '', 'start_date' => '2026-12-07',
            'supervisor_id' => $maija->id, 'welcome_message' => 'Tervetuloa!', 'status' => PlanStatus::Active, 'created_by_id' => $admin->id,
            'source_app' => 'staff-manager', 'source_id' => 'employee:7', 'source_url' => 'https://staff.old.example/employees/7',
        ]);
        $first = PlanStage::query()->forceCreate(['plan_id' => $plan->id, 'name' => 'Ensimmäinen päivä', 'position' => 1]);
        $second = PlanStage::query()->forceCreate(['plan_id' => $plan->id, 'name' => 'Ensimmäinen viikko', 'description' => 'Tutustuminen', 'position' => 2]);
        PlanTask::query()->forceCreate([
            'plan_id' => $plan->id, 'plan_stage_id' => $first->id, 'title' => 'Lue käsikirja', 'kind' => TaskKind::Training, 'responsible' => Responsible::Employee,
            'due_date' => '2026-12-07', 'requires_confirmation' => true, 'completed_at' => '2026-12-07 14:00:00', 'completed_by_id' => $laura->id,
            'completion_note' => 'Luettu', 'confirmed_at' => '2026-12-08 08:15:00', 'confirmed_by_id' => $maija->id,
        ]);
        PlanTask::query()->forceCreate([
            'plan_id' => $plan->id, 'plan_stage_id' => $first->id, 'title' => 'Perehdytys', 'kind' => TaskKind::Session, 'responsible' => Responsible::User,
            'responsible_user_id' => $former->id, 'due_date' => '2026-12-09', 'scheduled_at' => '2026-12-09 10:00:00', 'location' => 'Neuvotteluhuone', 'duration_minutes' => 45,
        ]);
        PlanTask::query()->forceCreate([
            'plan_id' => $plan->id, 'plan_stage_id' => $second->id, 'title' => 'Order the access card', 'instructions' => 'Agreed in the weekly meeting.',
            'kind' => TaskKind::Task, 'responsible' => Responsible::Supervisor, 'due_date' => '2026-12-15', 'source_app' => 'meeting-minutes',
            'source_title' => 'Weekly meeting 7.12.2026', 'source_url' => 'https://meetings.old.example/meetings/12',
            'idempotency_key' => 'meeting-minutes:action:7:employee-onboarding', 'idempotency_user_id' => $maija->id,
        ]);
        // A desk booked from Office Booking for the first day, and an earlier booking of the day that was cancelled.
        foreach ([1 => 'cancelled', 2 => 'active'] as $attempt => $status) {
            (new PlanBooking)->forceFill([
                'plan_id' => $plan->id, 'date' => '2026-12-07', 'attempt' => $attempt, 'booking_id' => (string) (40 + $attempt), 'resource_name' => 'Työpiste 3',
                'resource_location' => '2. kerros', 'resource_type' => 'desk', 'starts_at' => '2026-12-07 08:00:00', 'ends_at' => '2026-12-07 16:00:00',
                'status' => $status, 'url' => 'https://booking.old.example/bookings/'.(40 + $attempt), 'booked_by_id' => $maija->id,
            ])->save();
        }
        // The newcomer's hygiene passport, added to Document Expiry Tracker.
        (new PlanDocument)->forceFill([
            'plan_id' => $plan->id, 'app' => 'document-expiry-tracker', 'document_id' => '57', 'title' => 'Hygieniapassi',
            'url' => 'https://documents.old.example/documents/57', 'status' => 'valid', 'expiry_on' => '2031-03-31', 'renewed_on' => null,
            'idempotency_key' => 'employee-onboarding:plan:'.$plan->id.':document:abcdefghij0123456789', 'added_by_id' => $maija->id,
            'added_at' => '2026-12-08 08:30:00', 'status_checked_at' => '2026-12-08 08:30:00',
        ])->save();
        $done = Plan::query()->forceCreate([
            'employee_name' => 'Jari Järvinen', 'start_date' => '2026-06-01', 'supervisor_id' => $admin->id, 'status' => PlanStatus::Archived,
            'completed_at' => '2026-07-01 16:00:00', 'archived_at' => '2026-08-01 09:00:00',
        ]);
        $doneStage = PlanStage::query()->forceCreate(['plan_id' => $done->id, 'name' => 'Kaikki', 'position' => 1]);
        PlanTask::query()->forceCreate([
            'plan_id' => $done->id, 'plan_stage_id' => $doneStage->id, 'title' => 'Allekirjoita sopimus', 'responsible' => Responsible::Supervisor,
            'due_date' => '2026-06-01', 'completed_at' => '2026-06-01 09:30:00', 'completed_by_id' => $admin->id,
        ]);
        Setting::current()->forceFill(['organization_name' => 'Oikea Yritys Oy', 'due_soon_days' => 5, 'retention_months' => 36, 'last_purge_at' => '2026-12-08 03:00:00'])->save();

        return ['maija' => $maija, 'plan' => $plan];
    }

    /**
     * The document without `exportedAt`, with every user ref replaced by the user's email address, and the users that
     * the import matched reduced to their email address.
     *
     * @param  array<string, mixed>  $document
     * @param  list<string>  $matched
     * @return array<string, mixed>
     */
    private static function canonical(array $document, array $matched): array
    {
        unset($document['exportedAt']);
        $emails = array_column($document['users'], 'email', 'ref');
        foreach (SuiteData::tables() as $table) {
            foreach ($table->fields as $field) {
                if ($field->type !== 'user') {
                    continue;
                }
                foreach ($document['data'][$table->key] as $i => $record) {
                    $document['data'][$table->key][$i][$field->key] = $record[$field->key] === null ? null : $emails[$record[$field->key]];
                }
            }
        }
        $users = array_map(fn (array $u) => in_array($u['email'], $matched, true) ? ['email' => $u['email']] : array_diff_key($u, ['ref' => true]), $document['users']);
        usort($users, fn (array $a, array $b) => $a['email'] <=> $b['email']);
        $document['users'] = $users;

        return $document;
    }

    public function test_the_endpoints_are_not_there_without_single_sign_on(): void
    {
        Http::preventStrayRequests();

        $this->api('GET', '/api/suite/export', 'anything')->assertNotFound();
        $this->api('GET', '/api/suite/import', 'anything')->assertNotFound();
        $this->api('POST', '/api/suite/import', 'anything', ['document' => []])->assertNotFound();
    }

    public function test_only_administrators_may_export_and_import(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);

        foreach (['GET /api/suite/export', 'GET /api/suite/import', 'POST /api/suite/import'] as $endpoint) {
            [$method, $path] = explode(' ', $endpoint);
            $this->api($method, $path, null)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
            foreach (['employee', 'supervisor'] as $role) {
                $this->api($method, $path, $this->token($role, 'sub-'.$role, $role.'@example.com'), ['document' => []])
                    ->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
            }
        }
        $this->assertSame(0, Plan::query()->count());
    }

    public function test_the_round_trip_gives_the_same_document(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk();
        ['plan' => $plan] = $this->fill();
        $first = $this->export();

        $this->assertSame([1, self::CLIENT_ID, 'employee-onboarding-suite-export', 1], [$first['contract'], $first['app'], $first['format'], $first['formatVersion']]);
        $this->assertSame(trim((string) file_get_contents(base_path('VERSION'))), $first['appVersion']);
        $this->assertSame('2026-12-08T07:00:00Z', $first['exportedAt']);
        $this->assertSame(['templates' => 2, 'templateStages' => 1, 'templateTasks' => 2, 'plans' => 2, 'planStages' => 3, 'planTasks' => 4, 'planBookings' => 2, 'planDocuments' => 1], $first['counts']);
        $this->assertSame([
            'id' => PlanDocument::query()->value('id'), 'planId' => $plan->id, 'app' => 'document-expiry-tracker', 'documentId' => '57', 'title' => 'Hygieniapassi',
            'url' => 'https://documents.old.example/documents/57', 'status' => 'valid', 'expiryOn' => '2031-03-31', 'renewedOn' => null,
            'idempotencyKey' => 'employee-onboarding:plan:'.$plan->id.':document:abcdefghij0123456789', 'addedBy' => $first['users'][1]['ref'], 'addedAt' => '2026-12-08T06:30:00Z',
        ], array_diff_key($first['data']['planDocuments'][0], ['createdAt' => true, 'updatedAt' => true]));
        $this->assertSame([
            'id' => PlanBooking::query()->where('attempt', 2)->value('id'), 'planId' => $plan->id, 'date' => '2026-12-07', 'attempt' => 2, 'bookingId' => '42',
            'resourceName' => 'Työpiste 3', 'resourceLocation' => '2. kerros', 'resourceType' => 'desk', 'startsAt' => '2026-12-07T06:00:00Z', 'endsAt' => '2026-12-07T14:00:00Z',
            'status' => 'active', 'url' => 'https://booking.old.example/bookings/42', 'bookedBy' => $first['users'][1]['ref'],
        ], array_diff_key($first['data']['planBookings'][1], ['createdAt' => true, 'updatedAt' => true]));
        $this->assertSame(['admin@example.com', 'maija.virtanen@example.com', 'laura@example.com', 'former@example.com'], array_column($first['users'], 'email'));
        $this->assertSame([true, true, true, false], array_column($first['users'], 'active'));
        $this->assertSame(['locale' => 'en'], $first['users'][1]['prefs']);
        $this->assertSame(['organizationName' => 'Oikea Yritys Oy', 'dueSoonDays' => 5, 'retentionMonths' => 36, 'lastPurgeAt' => '2026-12-08T01:00:00Z'], $first['data']['settings']);
        $exported = $first['data']['plans'][0];
        $this->assertSame([$plan->id, $first['users'][2]['ref'], $first['users'][1]['ref'], $first['users'][0]['ref'], '2026-12-07', 'active', ''], [
            $exported['id'], $exported['employeeUser'], $exported['supervisor'], $exported['createdBy'], $exported['startDate'], $exported['status'], $exported['team'],
        ]);
        $this->assertSame(['staff-manager', 'employee:7', 'https://staff.old.example/employees/7'], [$exported['sourceApp'], $exported['sourceId'], $exported['sourceUrl']]);
        $sent = $first['data']['planTasks'][2];
        $this->assertSame(['meeting-minutes', 'https://meetings.old.example/meetings/12', 'meeting-minutes:action:7:employee-onboarding', $first['users'][1]['ref']], [
            $sent['sourceApp'], $sent['sourceUrl'], $sent['idempotencyKey'], $sent['idempotencyUser'],
        ]);
        $this->assertSame('2026-12-09T08:00:00Z', $first['data']['planTasks'][1]['scheduledAt']);

        // Into an empty installation, which has example data.
        $this->emptyInstallation();
        $this->api('POST', '/api/suite/demo', $this->token())->assertOk();
        $this->api('GET', '/api/suite/import', $this->token())->assertOk()->assertJson(['empty' => true, 'demo' => true, 'blocking' => [], 'importedFrom' => null]);
        $this->import($first)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'contract' => 1, 'app' => self::CLIENT_ID, 'imported' => $first['counts'], 'users' => ['matched' => 1, 'created' => 3],
        ]);
        $this->assertSame(0, Plan::query()->where('demo', true)->count(), 'The import removes the example data.');
        $this->assertSame(0, User::query()->where('demo', true)->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        $second = $this->export();
        $this->assertSame(self::canonical($first, ['admin@example.com']), self::canonical($second, ['admin@example.com']));

        // The people who were not here before have no password or subject and the least privileged role, and new
        // records get new ids.
        $maija = User::query()->where('email', 'maija.virtanen@example.com')->sole();
        $this->assertSame([null, null, UserRole::Employee, 'en', true], [$maija->getRawOriginal('password'), $maija->oidc_subject, $maija->role, $maija->locale, $maija->is_active]);
        $this->assertFalse(User::query()->where('email', 'former@example.com')->sole()->is_active);
        $this->assertSame($maija->id, Plan::query()->findOrFail($plan->id)->supervisor_id);
        $this->assertGreaterThan(max(array_column($first['data']['plans'], 'id')), Plan::query()->forceCreate(['employee_name' => 'Uusi', 'start_date' => '2026-12-14'])->id);
        $this->assertGreaterThan(max(array_column($first['data']['templates'], 'id')), Template::query()->forceCreate(['name' => 'Uusi'])->id);
        $this->assertGreaterThan(max(array_column($first['data']['planTasks'], 'id')), PlanTask::query()->forceCreate(['plan_id' => $plan->id, 'plan_stage_id' => PlanStage::query()->where('plan_id', $plan->id)->value('id'), 'title' => 'Uusi', 'due_date' => '2026-12-10'])->id);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk()->assertJson(['empty' => false, 'demo' => false, 'importedFrom' => self::EXPORT_ID]);

        // The pages work with the imported data.
        $this->actingAs($this->caller());
        foreach ([route('dashboard'), route('plans.index', ['status' => 'all']), route('plans.show', $plan->id), route('templates.index'), route('users.index')] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_the_export_leaves_out_example_data_and_references_to_it(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('POST', '/api/suite/demo', $this->token())->assertOk();
        $this->assertTrue(Setting::current()->demo);
        $maija = User::query()->where('email', 'maija.virtanen@demo.invalid')->sole();
        $examplePlan = Plan::query()->where('demo', true)->firstOrFail();

        // Real data that refers to example data.
        $real = Plan::query()->forceCreate(['employee_name' => 'Real Person', 'employee_user_id' => $maija->id, 'start_date' => '2026-12-14', 'supervisor_id' => $maija->id, 'created_by_id' => $maija->id]);
        $stage = PlanStage::query()->forceCreate(['plan_id' => $real->id, 'name' => 'Stage', 'position' => 1]);
        PlanTask::query()->forceCreate([
            'plan_id' => $real->id, 'plan_stage_id' => $stage->id, 'title' => 'Task', 'responsible' => Responsible::User, 'responsible_user_id' => $maija->id,
            'due_date' => '2026-12-14', 'completed_at' => now(), 'completed_by_id' => $maija->id,
        ]);
        PlanStage::query()->forceCreate(['plan_id' => $examplePlan->id, 'name' => 'Added to an example plan', 'position' => 9]);
        (new PlanDocument)->forceFill([
            'plan_id' => $real->id, 'app' => 'document-expiry-tracker', 'document_id' => '9', 'title' => 'Work permit', 'added_by_id' => $maija->id, 'added_at' => now(),
        ])->save();

        $document = $this->export();

        $this->assertSame(['admin@example.com'], array_column($document['users'], 'email'));
        $this->assertSame(['ref', 'email', 'name', 'active', 'prefs'], array_keys($document['users'][0]));
        $this->assertSame(['templates' => 0, 'templateStages' => 0, 'templateTasks' => 0, 'plans' => 1, 'planStages' => 1, 'planTasks' => 1, 'planBookings' => 0, 'planDocuments' => 1], $document['counts']);
        $this->assertNull($document['data']['planDocuments'][0]['addedBy']);
        $plan = $document['data']['plans'][0];
        $this->assertSame([null, null, null], [$plan['employeeUser'], $plan['supervisor'], $plan['createdBy']]);
        $task = $document['data']['planTasks'][0];
        $this->assertSame(['supervisor', null, null], [$task['responsible'], $task['responsibleUser'], $task['completedBy']]);
        $this->assertNull($document['data']['settings']['organizationName'], 'The name the example data filled in is not exported.');
        $this->assertStringNotContainsString('demo.invalid', json_encode($document));
    }

    public function test_an_application_with_its_own_data_refuses_the_import(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk()->assertExactJson([
            'contract' => 1, 'app' => self::CLIENT_ID, 'empty' => true, 'blocking' => [], 'demo' => false,
            'accepts' => [['format' => 'employee-onboarding-suite-export', 'formatVersions' => [1]]], 'importedFrom' => null,
        ]);
        $this->assertSame('{}', json_encode($this->api('GET', '/api/suite/import', $this->token())->getData()->blocking));
        $document = $this->export();

        // Users and settings do not count.
        User::factory()->create();
        Setting::current()->update(['organization_name' => 'Oy']);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk()->assertJsonPath('empty', true);

        Template::query()->forceCreate(['name' => 'Oma']);
        Plan::query()->forceCreate(['employee_name' => 'A', 'start_date' => '2026-12-14']);
        Plan::query()->forceCreate(['employee_name' => 'B', 'start_date' => '2026-12-14']);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk()->assertJson(['empty' => false, 'blocking' => ['templates' => 1, 'plans' => 2]]);
        $this->import($document)->assertStatus(409)->assertExactJson(['error' => 'not_empty', 'blocking' => ['templates' => 1, 'plans' => 2]]);
        $this->assertSame('Oy', Setting::current()->organization_name);
        $this->assertNull(Setting::current()->suite_import_id);
    }

    public function test_an_unsupported_or_invalid_document_changes_nothing(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk();
        $this->fill();
        $document = $this->export();
        $this->emptyInstallation();
        $this->api('POST', '/api/suite/demo', $this->token())->assertOk();
        $before = [User::query()->count(), Plan::query()->count(), PlanTask::query()->count(), Setting::current()->toArray()];

        $this->import(['formatVersion' => 2] + $document)->assertStatus(400)->assertExactJson(['error' => 'unsupported_format']);
        $this->import(['format' => 'contract-reminder-suite-export'] + $document)->assertStatus(400)->assertExactJson(['error' => 'unsupported_format']);

        $broken = $document;
        $broken['data']['planTasks'][0]['planId'] = 999;
        $this->import($broken)->assertStatus(400)->assertJsonPath('error', 'invalid_document')
            ->assertJsonPath('detail', 'data.planTasks id '.$document['data']['planTasks'][0]['id'].': planId 999 is not in data.plans');

        $invalid = [
            'an unknown user' => fn (array $d) => array_replace_recursive($d, ['data' => ['plans' => [0 => ['supervisor' => 'nobody']]]]),
            'a duplicate id' => function (array $d) {
                $d['data']['planStages'][1]['id'] = $d['data']['planStages'][0]['id'];

                return $d;
            },
            'a wrong type' => fn (array $d) => array_replace_recursive($d, ['data' => ['templates' => [0 => ['isActive' => 1]]]]),
            'a value the app refuses' => fn (array $d) => array_replace_recursive($d, ['data' => ['templateTasks' => [0 => ['dueOffset' => 1000]]]]),
            'a stage of another plan' => fn (array $d) => array_replace_recursive($d, ['data' => ['planTasks' => [3 => ['planStageId' => $d['data']['planStages'][0]['id']]]]]),
            'a duplicate idempotency key' => function (array $d) {
                $d['data']['planTasks'][] = ['id' => 999] + $d['data']['planTasks'][2];

                return $d;
            },
            'an invalid document id' => fn (array $d) => array_replace_recursive($d, ['data' => ['planDocuments' => [0 => ['documentId' => 'two words']]]]),
            'an unknown document status' => fn (array $d) => array_replace_recursive($d, ['data' => ['planDocuments' => [0 => ['status' => 'fine']]]]),
            'a document link that is not a web address' => fn (array $d) => array_replace_recursive($d, ['data' => ['planDocuments' => [0 => ['url' => 'javascript:alert(1)']]]]),
            'two plans of the same person' => function (array $d) {
                $d['data']['plans'][] = ['id' => 999] + $d['data']['plans'][0];

                return $d;
            },
            'a duplicate document key' => function (array $d) {
                $d['data']['planDocuments'][] = ['id' => 999, 'documentId' => '58'] + $d['data']['planDocuments'][0];

                return $d;
            },
            'a duplicate email' => fn (array $d) => array_replace_recursive($d, ['users' => [1 => ['email' => 'ADMIN@example.com']]]),
            'an invalid time' => fn (array $d) => array_replace_recursive($d, ['data' => ['plans' => [1 => ['archivedAt' => '2026-08-01 09:00:00']]]]),
        ];
        foreach ($invalid as $case => $change) {
            $this->import($change($document))->assertStatus(400)->assertJsonPath('error', 'invalid_document');
        }

        $this->assertSame($before, [User::query()->count(), Plan::query()->count(), PlanTask::query()->count(), Setting::current()->toArray()]);
        $this->assertSame(10, Plan::query()->where('demo', true)->count(), 'The example data stays when the import is refused.');
        $this->assertNull(Setting::current()->suite_import_id);
    }

    public function test_users_are_matched_by_email_without_regard_to_case(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk();
        ['plan' => $plan] = $this->fill();
        $document = $this->export();
        $this->emptyInstallation();
        $this->api('GET', '/api/suite/import', $this->token())->assertOk();
        $local = User::factory()->create(['name' => 'Maija V.', 'email' => 'MAIJA.virtanen@EXAMPLE.com', 'role' => UserRole::Supervisor, 'locale' => 'fi']);

        $this->import($document)->assertOk()->assertJsonPath('users', ['matched' => 2, 'created' => 2]);

        $this->assertSame(1, User::query()->whereRaw('lower(email) = ?', ['maija.virtanen@example.com'])->count());
        $this->assertSame(['Maija V.', 'fi', UserRole::Supervisor], [$local->fresh()->name, $local->fresh()->locale, $local->fresh()->role], 'A matched user keeps their own details.');
        $this->assertSame($local->id, Plan::query()->findOrFail($plan->id)->supervisor_id);
        $this->assertSame($local->id, PlanTask::query()->where('idempotency_key', 'meeting-minutes:action:7:employee-onboarding')->sole()->idempotency_user_id);
    }

    public function test_url_rewrites_change_links_to_suite_apps_only(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->api('GET', '/api/suite/import', $this->token())->assertOk();
        $this->fill();
        $document = $this->export();
        $this->emptyInstallation();

        $this->import($document, [
            ['from' => 'https://meetings.old.example', 'to' => 'https://meetings.new.example'],
            ['from' => 'https://checklists.old.example/', 'to' => 'https://checklists.new.example/'],
            ['from' => 'https://meetings.old', 'to' => 'https://wrong.example'],
            ['from' => 'https://booking.old.example', 'to' => 'https://booking.new.example'],
            ['from' => 'https://documents.old.example', 'to' => 'https://docs.new.example/d'],
            ['from' => 'https://staff.old.example', 'to' => 'https://staff.new.example'],
        ])->assertOk();

        $this->assertSame('https://staff.new.example/employees/7', Plan::query()->where('source_id', 'employee:7')->sole()->source_url);

        $this->assertSame('https://docs.new.example/d/documents/57', PlanDocument::query()->sole()->url);

        $this->assertSame(['https://booking.new.example/bookings/41', 'https://booking.new.example/bookings/42'], PlanBooking::query()->orderBy('attempt')->pluck('url')->all());

        $this->assertSame('https://meetings.new.example/meetings/12', PlanTask::query()->where('source_app', 'meeting-minutes')->sole()->source_url);
        $this->assertSame('https://checklists.new.example/checklists/3', TemplateTask::query()->where('title', 'Tilaa kulkukortti')->sole()->resource_url);
    }
}
