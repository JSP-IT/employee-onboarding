<?php

namespace Tests\Feature;

use App\Documents\NewcomerDocuments;
use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\PlanDocument;
use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Onboarding\PersonalData;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * A newcomer's expiring documents, such as a hygiene passport or a work permit, added to the suite app that tracks
 * documents' expiry (SUITE_DOCUMENTS_URL), normally Document Expiry Tracker, from the plan's page, and their status
 * shown back on the plan (App\Documents\NewcomerDocuments).
 */
class NewcomerDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private const DOCUMENTS = 'https://documents.example.test';

    private const KEY = 'abcdefghij0123456789';

    private FakeOidcProvider $provider;

    /** @var list<array{kind: string, request: Request}> */
    private array $requests = [];

    /** @var array<string, array{0: int, 1: mixed}|null> What the app answers, by kind; null for a connection failure. */
    private array $answers = [];

    /** @var array<string, array<string, mixed>> The documents in the other app, by id. */
    private array $documents = [];

    private int $nextId = 57;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
    }

    private function install(bool $documents = true): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        config(['oidc.documents_url' => $documents ? self::DOCUMENTS : '']);
        $this->answers = [
            'targets' => [200, ['contract' => 1, 'app' => 'document-expiry-tracker', 'name' => 'Document Expiry Tracker', 'targets' => [
                ['id' => 'category:3', 'title' => 'Staff certificates', 'detail' => '60, 14 days before expiry'],
                ['id' => 'none', 'title' => 'No category', 'detail' => '30 days before expiry'],
            ]]],
            'create' => [201, fn (Request $r) => ['contract' => 1, 'app' => 'document-expiry-tracker', 'document' => $this->created($r)]],
            'status' => [200, fn (Request $r) => $this->statusAnswer($r)],
        ];
        $this->provider->others = function (Request $request) {
            if (! str_starts_with($request->url(), self::DOCUMENTS.'/')) {
                return null;
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $kind = match (true) {
                $path === NewcomerDocuments::TARGETS_PATH => 'targets',
                $path === NewcomerDocuments::DOCUMENTS_PATH && $request->method() === 'POST' => 'create',
                $path === NewcomerDocuments::DOCUMENTS_PATH => 'status',
                default => 'other',
            };
            $this->requests[] = ['kind' => $kind, 'request' => $request];
            $answer = $this->answers[$kind] ?? null;
            if ($answer === null) {
                return Http::failedConnection();
            }
            [$status, $body] = $answer;

            return Http::response($body instanceof \Closure ? $body($request) : $body, $status);
        };
    }

    /**
     * The document the other app makes: the same Idempotency-Key gives the same document.
     *
     * @return array<string, mixed>
     */
    private function created(Request $request): array
    {
        $key = $request->header('Idempotency-Key')[0] ?? '';
        foreach ($this->documents as $document) {
            if ($document['key'] === $key) {
                return array_diff_key($document, ['key' => true]);
            }
        }
        $id = (string) $this->nextId++;
        $this->documents[$id] = [
            'id' => $id, 'title' => $request['title'], 'category' => 'Staff certificates', 'identifier' => $request['identifier'], 'owner' => $request['owner'],
            'expiryDate' => $request['expiryDate'], 'status' => 'valid', 'renewedOn' => null, 'responsible' => $request['responsible'],
            'url' => self::DOCUMENTS.'/documents/'.$id, 'key' => $key,
        ];

        return array_diff_key($this->documents[$id], ['key' => true]);
    }

    /** @return array<string, mixed> */
    private function statusAnswer(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $documents = [];
        foreach (explode(',', (string) ($query['ids'] ?? '')) as $id) {
            if (isset($this->documents[$id])) {
                $documents[] = array_diff_key($this->documents[$id], ['key' => true]);
            }
        }

        return ['contract' => 1, 'app' => 'document-expiry-tracker', 'documents' => $documents];
    }

    /** @return list<Request> */
    private function sent(string $kind): array
    {
        return array_values(array_map(fn (array $r) => $r['request'], array_filter($this->requests, fn (array $r) => $r['kind'] === $kind)));
    }

    /** A person signed in with single sign-on, with their tokens in the session. */
    private function signedIn(User $user): static
    {
        // The token endpoint refreshes the access token when the travels in time let it expire.
        $this->provider->refreshToken = 'refresh-1';

        return $this->actingAs($user)->withSession([SessionTokens::SESSION_KEY => [
            'user' => $user->id, 'access' => 'access-1', 'refresh' => 'refresh-1', 'expires' => now()->getTimestamp() + 300,
        ]]);
    }

    private function newcomerPlan(User $supervisor, ?User $employee = null): Plan
    {
        return $this->plan($supervisor, $employee, ['employee_name' => 'Nora Newcomer', 'start_date' => '2027-01-04']);
    }

    /** @param array<string, string> $fields */
    private function add(Plan $plan, array $fields = []): TestResponse
    {
        return $this->post(route('plans.documents.store', $plan), $fields + [
            'target' => 'category:3', 'title' => 'Hygiene passport', 'identifier' => 'HP-2041', 'expiry_date' => '2031-03-31', 'key' => self::KEY,
        ]);
    }

    public function test_without_the_setting_or_single_sign_on_there_is_nothing_to_add(): void
    {
        $this->install(documents: false);
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);

        $this->signedIn($supervisor)->get(route('plans.show', ['plan' => $plan, 'document' => 'add']))->assertOk()
            ->assertDontSee('data-plan-documents', false)->assertDontSee('data-add-document', false);
        $this->add($plan)->assertNotFound();

        // The setting without single sign-on: no person's token to send.
        config(['oidc.documents_url' => self::DOCUMENTS, 'oidc.issuer' => '']);
        $this->assertFalse(Settings::documentsEnabled());
        $this->actingAs($supervisor)->get(route('plans.show', $plan))->assertOk()->assertDontSee('data-add-document', false);
        $this->add($plan)->assertNotFound();
        $this->assertSame([], $this->requests);
        $this->assertSame(0, PlanDocument::query()->count());
    }

    public function test_a_document_is_added_once_with_the_newcomer_responsible_and_shown_with_its_status(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['locale' => 'en', 'name' => 'Sanna Supervisor']);
        $newcomer = $this->employee(['locale' => 'en', 'name' => 'Nora Newcomer', 'email' => 'nora.newcomer@example.com']);
        $plan = $this->newcomerPlan($supervisor, $newcomer);

        $this->signedIn($supervisor)->get(route('plans.show', $plan))->assertOk()
            ->assertSee('data-plan-documents', false)->assertSee('Add a document to Document Expiry Tracker')
            ->assertDontSee('data-add-document-panel', false);
        $this->assertSame([], $this->requests, 'Nothing is asked before the form is opened.');

        $form = $this->get(route('plans.show', ['plan' => $plan, 'document' => 'add']))->assertOk();
        $form->assertSee('data-add-document-panel', false)->assertSee('Staff certificates')->assertSee('value="category:3"', false)
            ->assertSee('value="none"', false)->assertSee('<option value="Hygiene passport"></option>', false)
            ->assertSee('<option value="Occupational safety card"></option>', false)->assertSee('Nora Newcomer as its holder');
        $this->assertMatchesRegularExpression('/name="key" value="[a-z0-9]{20}"/', $form->getContent());
        $targets = $this->sent('targets');
        $this->assertSame(self::DOCUMENTS.'/api/suite/documents/targets', $targets[0]->url());
        $this->assertSame(['Bearer access-1'], $targets[0]->header('Authorization'));
        $this->assertSame(['en'], $targets[0]->header('Accept-Language'));

        $this->followingRedirects()->add($plan)->assertOk()
            ->assertSee('The document "Hygiene passport" was added to Document Expiry Tracker.')
            ->assertSee('href="https://documents.example.test/documents/57"', false)
            ->assertSee('data-document-status="valid"', false)->assertSee('Valid')->assertSee('31 Mar 2031')
            ->assertSee('Added to Document Expiry Tracker on 8 Dec 2026 by Sanna Supervisor');

        $create = $this->sent('create');
        $this->assertCount(1, $create);
        $this->assertSame(self::DOCUMENTS.'/api/suite/documents', $create[0]->url());
        $this->assertSame(['employee-onboarding:plan:'.$plan->id.':document:'.self::KEY], $create[0]->header('Idempotency-Key'));
        $this->assertSame(['Bearer access-1'], $create[0]->header('Authorization'));
        $this->assertSame([
            'target' => 'category:3', 'title' => 'Hygiene passport', 'identifier' => 'HP-2041', 'owner' => 'Nora Newcomer',
            'expiryDate' => '2031-03-31', 'responsible' => 'nora.newcomer@example.com',
            'source' => ['app' => 'employee-onboarding', 'title' => 'Nora Newcomer onboarding', 'url' => FakeOidcProvider::BASE_URL.'/plans/'.$plan->id],
        ], $create[0]->data());

        $document = PlanDocument::query()->sole();
        $this->assertSame(['document-expiry-tracker', '57', 'valid', '2031-03-31', $supervisor->id],
            [$document->app, $document->document_id, $document->status, $document->expiry_on?->toDateString(), $document->added_by_id]);

        // The same form sent again gives the same document.
        $this->travel(2)->hours();
        $this->answers['create'][0] = 200;
        $this->followingRedirects()->add($plan)->assertOk();
        $this->assertSame(1, PlanDocument::query()->count());
        $this->assertSame('2026-12-08 09:00', PlanDocument::query()->sole()->added_at->setTimezone(config('app.timezone'))->format('Y-m-d H:i'));

        // A new form is another document; without an expiry date it is sent without one. A newcomer without an account
        // leaves the responsible person to the other app (the sender).
        $plan->forceFill(['employee_user_id' => null])->save();
        $this->followingRedirects()->add($plan, ['key' => 'zzzzzzzzzz0123456789', 'title' => 'Work permit', 'target' => 'none', 'expiry_date' => '', 'identifier' => ''])->assertOk();
        $this->assertSame(2, PlanDocument::query()->count());
        $body = $this->sent('create')[2]->data();
        $this->assertSame(['none', 'Work permit', '', null, null], [$body['target'], $body['title'], $body['identifier'], $body['expiryDate'], $body['responsible']]);

        // The documents are in the plan's personal data.
        $this->assertSame(['Hygiene passport', 'Work permit'], array_column(PersonalData::plan($plan->fresh())['expiring_documents'], 'title'));
    }

    public function test_failures_are_told_and_nothing_is_lost(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor);
        $this->signedIn($supervisor);
        $add = fn (array $fields = []) => $this->followingRedirects()->add($plan, $fields)->assertOk()
            ->assertSee('data-add-document-panel', false);

        $this->answers['create'] = null;
        $add()->assertSee('Document Expiry Tracker is not reachable right now. Try again in a moment.')
            ->assertSee('value="Hygiene passport"', false)->assertSee('value="'.self::KEY.'"', false);
        $this->answers['create'] = [500, ['error' => 'internal']];
        $add()->assertSee('Document Expiry Tracker is not reachable right now.');
        $this->answers['create'] = [401, ['error' => 'invalid_token']];
        $add()->assertSee(__('documents.errors.sign_in'))->assertSee('/auth/oidc/login?next=', false);
        $this->answers['create'] = [403, ['error' => 'forbidden']];
        $add()->assertSee('You have no access to adding documents in Document Expiry Tracker.');
        $this->answers['create'] = [404, ['error' => 'not_found', 'message' => 'No such target.']];
        $add()->assertSee('The chosen category is no longer in Document Expiry Tracker. Choose another one.');
        $this->answers['create'] = [404, ''];
        $add()->assertSee('The installed version of Document Expiry Tracker does not take documents from other apps.');
        $this->answers['create'] = [400, ['error' => 'validation', 'message' => 'Check the fields.', 'issues' => [
            ['path' => 'title', 'message' => "Too long\u{0007}"], ['path' => 'title', 'message' => 'Too long'], ['path' => 'x', 'message' => ['no']],
        ]]];
        $add()->assertSee('Document Expiry Tracker did not accept the document.')->assertSee('<li>Too long</li>', false);
        $this->answers['create'] = [201, ['contract' => 1, 'app' => 'document-expiry-tracker', 'document' => ['id' => 'two words']]];
        $add()->assertSee('Document Expiry Tracker gave an answer that could not be read.');
        $this->assertSame(0, PlanDocument::query()->count());

        // The form's key was used for other details: the form gets a new key.
        $this->answers['create'] = [422, ['error' => 'idempotency_key_reused', 'message' => 'Used.']];
        $add()->assertSee(__('documents.errors.key_reused'))->assertDontSee('value="'.self::KEY.'"', false);

        // What this app checks itself is not sent.
        $creates = count($this->sent('create'));
        $add(['title' => '', 'target' => ''])->assertSee('The document field is required.')->assertSee('The category field is required.');
        $add(['expiry_date' => '31.3.2031'])->assertSee('The expiry date field must match the format Y-m-d.');
        $this->assertCount($creates, $this->sent('create'));

        // A session without tokens (a password sign-in).
        $this->actingAs($supervisor)->withSession([SessionTokens::SESSION_KEY => null])->followingRedirects()
            ->add($plan)->assertOk()->assertSee(__('documents.errors.sign_in'));
        $this->assertCount($creates, $this->sent('create'), 'Nothing is sent without a token.');
        $this->assertSame(0, PlanDocument::query()->count());
    }

    public function test_the_status_is_asked_at_most_once_a_minute_and_unknown_answers_keep_what_was_known(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $newcomer = $this->employee(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor, $newcomer);
        $this->signedIn($supervisor);
        $this->followingRedirects()->add($plan)->assertOk();
        $statusCalls = fn () => count($this->sent('status'));
        $this->assertSame(0, $statusCalls(), 'The answer of adding tells the status.');

        $this->get(route('plans.show', $plan))->assertOk();
        $this->assertSame(0, $statusCalls(), 'At most once a minute for each document.');

        // Renewed in the other app: a new expiry date and the renewal date.
        $this->travel(61)->seconds();
        $this->documents['57'] = ['status' => 'valid', 'expiryDate' => '2036-03-31', 'renewedOn' => '2026-12-08', 'title' => 'Hygiene passport (renewed)'] + $this->documents['57'];
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('31 Mar 2036')->assertSee('renewed')->assertSee('Hygiene passport (renewed)');
        $this->assertSame([self::DOCUMENTS.'/api/suite/documents?ids=57'], array_map(fn (Request $r) => $r->url(), $this->sent('status')));
        $this->assertSame(['2036-03-31', '2026-12-08'], [PlanDocument::query()->sole()->expiry_on?->toDateString(), PlanDocument::query()->sole()->renewed_on?->toDateString()]);

        // The status endpoint is missing, the app is down, answers something else, or no longer gives the document.
        foreach ([[404, ''], null, [200, ['contract' => 2]], [200, ['contract' => 1, 'app' => 'document-expiry-tracker', 'documents' => []]]] as $answer) {
            $this->travel(61)->seconds();
            $this->answers['status'] = $answer;
            $this->get(route('plans.show', $plan))->assertOk()->assertSee('data-document-status="valid"', false);
        }
        $this->assertSame(5, $statusCalls());

        // Expiring and archived as the app tells; an expiry date that has passed since is shown as expired.
        $this->answers['status'] = [200, fn (Request $r) => $this->statusAnswer($r)];
        $this->travel(61)->seconds();
        $this->documents['57']['status'] = 'expiring';
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('data-document-status="expiring"', false)->assertSee('Expiring soon');
        $this->travel(61)->seconds();
        $this->documents['57']['status'] = 'archived';
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('data-document-status="archived"', false);
        PlanDocument::query()->update(['status' => 'valid', 'expiry_on' => '2026-12-01', 'status_checked_at' => now()]);
        $this->get(route('plans.show', $plan))->assertOk()->assertSee('data-document-status="expired"', false)->assertSee('Expired');

        // The newcomer sees their documents but never causes a call, and cannot add or remove.
        $calls = count($this->requests);
        $this->travel(61)->seconds();
        $this->signedIn($newcomer)->get(route('plans.show', ['plan' => $plan, 'document' => 'add']))->assertOk()
            ->assertSee('Hygiene passport')->assertDontSee('data-add-document', false)
            ->assertDontSee(route('plan-documents.destroy', PlanDocument::query()->sole()), false);
        $this->assertCount($calls, $this->requests);
    }

    public function test_only_the_people_who_may_change_an_open_plan_add_or_remove(): void
    {
        $this->install();
        $supervisor = $this->supervisor(['locale' => 'en']);
        $newcomer = $this->employee(['locale' => 'en']);
        $plan = $this->newcomerPlan($supervisor, $newcomer);
        $this->signedIn($supervisor)->followingRedirects()->add($plan)->assertOk();
        $document = PlanDocument::query()->sole();

        $this->signedIn($newcomer)->add($plan)->assertForbidden();
        $this->delete(route('plan-documents.destroy', $document))->assertForbidden();
        $other = $this->supervisor();
        $this->signedIn($other)->add($plan)->assertForbidden();
        $this->delete(route('plan-documents.destroy', $document))->assertForbidden();

        $this->signedIn($supervisor)->followingRedirects()->delete(route('plan-documents.destroy', $document))->assertOk()
            ->assertSee('The document was removed from the plan. It stays in Document Expiry Tracker.')->assertSee(__('documents.empty'));
        $this->assertSame(0, PlanDocument::query()->count());

        $plan->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now()])->save();
        $this->get(route('plans.show', ['plan' => $plan, 'document' => 'add']))->assertOk()
            ->assertDontSee('data-add-document', false)->assertDontSee('data-add-document-panel', false);
        $this->add($plan)->assertForbidden();
    }

    public function test_answers_of_the_other_app_are_checked(): void
    {
        app()->setLocale('en');
        $this->assertNull(NewcomerDocuments::parseDocument('x'));
        $this->assertNull(NewcomerDocuments::parseDocument(['contract' => 1, 'app' => 'Document Expiry Tracker', 'document' => ['id' => '1']]));
        $this->assertNull(NewcomerDocuments::parseDocument(['contract' => 1, 'app' => 'document-expiry-tracker', 'document' => ['id' => 'a b']]));
        $this->assertSame(
            ['app' => 'document-expiry-tracker', 'id' => '42', 'title' => null, 'url' => null, 'status' => null, 'expiry' => null, 'renewed' => null],
            NewcomerDocuments::parseDocument(['contract' => 1, 'app' => 'document-expiry-tracker', 'document' => [
                'id' => 42, 'title' => str_repeat('t', 201), 'url' => 'javascript:alert(1)', 'status' => 'fine', 'expiryDate' => '2027-02-30', 'renewedOn' => '2300-01-01',
            ]]),
        );

        $this->assertNull(NewcomerDocuments::parseDocuments(['contract' => 1, 'app' => 'other', 'documents' => []], 'document-expiry-tracker'));
        $documents = NewcomerDocuments::parseDocuments(['contract' => 1, 'app' => 'document-expiry-tracker', 'documents' => [
            ['id' => 'a', 'status' => 'expired', 'expiryDate' => '2026-03-01', 'title' => "Line\nbreak"],
            ['id' => 'a', 'status' => 'valid'],
            'not an object',
            ['id' => 'b', 'status' => 'no_expiry', 'url' => 'https://x.example/b'],
        ]], 'document-expiry-tracker');
        $this->assertSame(['a', 'b'], array_keys($documents));
        $this->assertSame(['expired', '2026-03-01', 'Line break'], [$documents['a']['status'], $documents['a']['expiry'], $documents['a']['title']]);
        $this->assertSame('https://x.example/b', $documents['b']['url']);

        $targets = NewcomerDocuments::parseTargets(['contract' => 1, 'app' => 'document-expiry-tracker', 'targets' => [
            ['id' => 'none', 'title' => 'No category', 'detail' => null], ['id' => 'none', 'title' => 'Again'], ['id' => 'x y', 'title' => 'Bad'], ['id' => 'category:1', 'title' => ''],
        ]]);
        $this->assertSame(['app' => 'document-expiry-tracker', 'name' => 'Document Expiry Tracker', 'targets' => [['id' => 'none', 'title' => 'No category', 'detail' => '']]], $targets);
    }

    public function test_settings_that_cannot_work_are_reported_and_the_key_fits(): void
    {
        config(['oidc.documents_url' => 'http://documents:8080,http://other:8080']);
        $this->assertContains('SUITE_DOCUMENTS_URL takes the address of one app.', Settings::problems());
        config(['oidc.documents_url' => 'documents']);
        $this->assertContains('SUITE_DOCUMENTS_URL must start with https:// or http://.', Settings::problems());
        config(['oidc.documents_url' => 'http://documents:8080']);
        $this->assertSame([], array_filter(Settings::problems(), fn (string $p) => str_contains($p, 'SUITE_DOCUMENTS_URL')));

        $plan = $this->newcomerPlan($this->supervisor());
        config(['oidc.client_id' => self::CLIENT_ID]);
        $this->assertSame('employee-onboarding:plan:'.$plan->id.':document:'.self::KEY, NewcomerDocuments::idempotencyKey($plan, self::KEY));
        config(['oidc.client_id' => str_repeat('a', 40)]);
        $long = NewcomerDocuments::idempotencyKey($plan, self::KEY);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.:-]{1,80}$/', $long);
        $this->assertSame($long, NewcomerDocuments::idempotencyKey($plan, self::KEY));
        $this->assertMatchesRegularExpression(NewcomerDocuments::FORM_KEY, NewcomerDocuments::newFormKey());
    }
}
