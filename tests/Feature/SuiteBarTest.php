<?php

namespace Tests\Feature;

use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Suite\SuiteBar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * The suite bar (integration contract 1, "Suite bar"): GET /suite-bar and the dismissal for the page's script, which
 * ask the suite dashboard from the server with the person's own access token.
 */
class SuiteBarTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    /** @var list<Request> */
    private array $dashboardRequests = [];

    /** @var mixed What the dashboard answers; null for a connection failure. */
    private mixed $answer = null;

    private int $status = 200;

    private bool $slow = false;

    private function install(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->answer = self::bar();
        $this->provider->others = function (Request $request) {
            if (! str_contains($request->url(), '/api/suite-bar')) {
                return null;
            }
            $this->dashboardRequests[] = $request;
            if ($this->slow) {
                throw new ConnectionException('cURL error 28: Operation timed out after 3001 milliseconds');
            }

            return $this->answer === null ? Http::failedConnection() : Http::response($this->answer, $this->status);
        };
    }

    /** @return array<string, mixed> */
    private static function bar(): array
    {
        return [
            'contract' => 1,
            'unread' => 3,
            'unreadText' => '3 unread',
            'complete' => true,
            'panelUrl' => FakeOidcProvider::SUITE_URL.'/notifications',
            'messages' => [
                ['id' => 7, 'severity' => 'warning', 'text' => 'Service break on Saturday from 8 to 10.', 'link' => 'https://status.example.com/', 'ends' => '2026-12-13T08:00:00Z'],
                ['id' => 8, 'severity' => 'info', 'text' => 'New: the <b>bell</b> & "messages".', 'link' => null],
            ],
        ];
    }

    /** A person signed in with single sign-on, with their tokens in the session. */
    private function signedIn(User $user, int $expiresIn = 300, ?string $refresh = 'refresh-1'): static
    {
        return $this->actingAs($user)->withSession([SessionTokens::SESSION_KEY => [
            'user' => $user->id, 'access' => 'access-1', 'refresh' => $refresh, 'expires' => now()->getTimestamp() + $expiresIn,
        ], SuiteBar::SESSION_KEY => null]);
    }

    public function test_without_suite_url_single_sign_on_or_a_token_there_is_no_bar(): void
    {
        Http::preventStrayRequests();
        $person = $this->supervisor();
        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL]);

        // Single sign-on off.
        $this->actingAs($person)->get('/suite-bar')->assertNoContent();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-suite-bar', false)->assertDontSee('data-suite-bell', false);

        // No SUITE_URL.
        $this->install();
        config(['oidc.suite_url' => '']);
        $this->signedIn($person)->get('/suite-bar')->assertNoContent();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-suite-bar', false);

        // A password sign-in has no token.
        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL]);
        $this->actingAs($person)->withSession([SessionTokens::SESSION_KEY => null])->get('/suite-bar')->assertNoContent();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-suite-bar', false)->assertSee('data-suite-link', false);

        $this->assertSame([], $this->dashboardRequests);
    }

    public function test_the_link_back_to_the_suite_is_first_in_the_header(): void
    {
        $header = function (User $user): string {
            $html = (string) $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
            $this->assertSame(1, preg_match('#<header.*?</header>#s', $html, $match));

            return $match[0];
        };
        $user = $this->admin();

        // Also without single sign-on.
        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL]);
        $shown = $header($user);
        $this->assertSame(1, preg_match('#<a\b[^>]*>.*?</a>#s', $shown, $first));
        $this->assertStringContainsString('href="'.FakeOidcProvider::SUITE_URL.'/"', $first[0]);
        // Both the long and the short text are a part of the name.
        $this->assertStringContainsString('aria-label="JSP-IT Business Suite"', $first[0]);
        $this->assertStringContainsString('>JSP-IT Business Suite</span>', $first[0]);
        $this->assertStringContainsString('>Suite</span>', $first[0]);
        $this->assertStringNotContainsString(__('app.name'), (string) strstr($shown, $first[0], true));
        $this->assertSame(1, substr_count($shown, 'href="'.FakeOidcProvider::SUITE_URL.'/"'), 'Not again in a menu.');

        config(['oidc.suite_url' => '']);
        $this->assertStringNotContainsString('data-suite-link', $header($user));

        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL, 'isolated.mode' => true]);
        $this->assertStringNotContainsString('data-suite-link', $header($user));
    }

    public function test_signed_out_gets_204_and_never_a_redirect(): void
    {
        $this->install();

        $this->get('/suite-bar')->assertNoContent();
        $this->post('/suite-bar/messages/7/dismiss')->assertNoContent();
        $this->assertSame([], $this->dashboardRequests);
    }

    public function test_the_page_has_the_bells_place_and_the_messages_area(): void
    {
        $this->install();
        $person = $this->employee(['locale' => 'fi']);

        $page = $this->signedIn($person)->get(route('dashboard'))->assertOk();

        $page->assertSee('href="'.FakeOidcProvider::SUITE_URL.'/notifications" class="nav-link suite-bell" data-suite-bell hidden', false)
            ->assertSee('<span class="sr-only">Ilmoitukset</span>', false)
            ->assertSee('aria-live="polite" data-suite-bell-live', false)
            ->assertSee('/suite-bar" data-dismiss-url="', false)
            ->assertSee('/suite-bar/messages" data-csrf="', false)
            ->assertSee('data-csrf="'.session()->token().'"', false)
            ->assertSee('data-label-info="Tiedote" data-label-warning="Varoitus"', false)
            ->assertSee('data-read-more="Lue lisää" data-dismiss="Sulje"', false);
        $this->assertSame([], $this->dashboardRequests, 'The page itself never waits for the dashboard.');
    }

    public function test_the_dashboards_answer_is_checked_and_passed_on(): void
    {
        $this->install();
        $person = $this->supervisor(['locale' => 'en']);

        $response = $this->signedIn($person)->get('/suite-bar')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame([
            'unread' => 3,
            'unreadText' => '3 unread',
            'complete' => true,
            'panelUrl' => FakeOidcProvider::SUITE_URL.'/notifications',
            'messages' => [
                ['id' => 7, 'severity' => 'warning', 'text' => 'Service break on Saturday from 8 to 10.', 'link' => 'https://status.example.com/'],
                ['id' => 8, 'severity' => 'info', 'text' => 'New: the <b>bell</b> & "messages".', 'link' => null],
            ],
        ], $response->json());
        // HTML characters are escaped in the JSON as well; the script shows the text as text.
        $this->assertStringNotContainsString('<b>', $response->getContent());
        $this->assertStringContainsString(chr(92).'u003Cb'.chr(92).'u003Ebell', $response->getContent());

        $request = $this->dashboardRequests[0];
        $this->assertSame(FakeOidcProvider::SUITE_URL.'/api/suite-bar', $request->url());
        $this->assertSame('GET', $request->method());
        $this->assertSame(['Bearer access-1'], $request->header('Authorization'));
        $this->assertSame(['en'], $request->header('Accept-Language'));
    }

    public function test_the_server_calls_the_internal_address_when_it_is_set(): void
    {
        $this->install();
        config(['oidc.suite_internal_url' => 'http://portal:8080']);

        $this->signedIn($this->employee(['locale' => 'fi']))->get('/suite-bar')->assertOk()
            ->assertJsonPath('panelUrl', FakeOidcProvider::SUITE_URL.'/notifications');

        $this->assertSame('http://portal:8080/api/suite-bar', $this->dashboardRequests[0]->url());
        $this->assertSame(['fi'], $this->dashboardRequests[0]->header('Accept-Language'));
    }

    public function test_anything_invalid_is_left_out(): void
    {
        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL]);
        app()->setLocale('en');
        $message = ['id' => 1, 'severity' => 'info', 'text' => 'Fine', 'link' => null];

        $bar = SuiteBar::parse([
            'contract' => 1, 'unread' => 250, 'unreadText' => str_repeat('x', 41), 'complete' => false,
            'panelUrl' => 'https://evil.example.com/notifications',
            'messages' => [
                $message,
                ['id' => 0] + $message,
                ['id' => '2'] + $message,
                ['id' => 3, 'text' => ''] + $message,
                ['id' => 4, 'text' => "  \n "] + $message,
                ['id' => 5, 'text' => str_repeat('t', 501)] + $message,
                ['id' => 6, 'text' => ['x']] + $message,
                ['id' => 7, 'severity' => 'danger', 'text' => "Two\nlines\u{0007}"] + $message,
                ['id' => 8, 'link' => 'javascript:alert(1)'] + $message,
                ['id' => 9, 'link' => '/relative'] + $message,
                ['id' => 10, 'link' => 'http://status.example.com/x'] + $message,
                'not a message',
            ],
        ]);
        $this->assertNotNull($bar);
        $this->assertSame([250, '250 unread', false, FakeOidcProvider::SUITE_URL.'/notifications'], [$bar['unread'], $bar['unreadText'], $bar['complete'], $bar['panelUrl']]);
        $this->assertSame([
            ['id' => 1, 'severity' => 'info', 'text' => 'Fine', 'link' => null],
            ['id' => 7, 'severity' => 'info', 'text' => 'Two lines', 'link' => null],
            ['id' => 8, 'severity' => 'info', 'text' => 'Fine', 'link' => null],
            ['id' => 9, 'severity' => 'info', 'text' => 'Fine', 'link' => null],
            ['id' => 10, 'severity' => 'info', 'text' => 'Fine', 'link' => 'http://status.example.com/x'],
        ], $bar['messages']);

        // At most ten messages.
        $many = SuiteBar::parse(['contract' => 1, 'unread' => 0, 'unreadText' => 'none', 'messages' => array_map(fn (int $id) => ['id' => $id] + $message, range(1, 15))]);
        $this->assertSame(range(1, 10), array_column($many['messages'] ?? [], 'id'));
        $this->assertTrue($many['complete']);

        foreach ([
            null, 'text', [],
            ['contract' => 2, 'unread' => 1],
            ['contract' => '1', 'unread' => 1],
            ['contract' => 1, 'unread' => -1],
            ['contract' => 1, 'unread' => '3'],
            ['contract' => 1, 'unread' => 1.5],
        ] as $answer) {
            $this->assertNull(SuiteBar::parse($answer), json_encode($answer));
        }
    }

    public function test_the_panel_address_is_used_only_under_suite_url(): void
    {
        config(['oidc.suite_url' => 'https://suite.example.test']);

        $this->assertSame('https://suite.example.test/notifications?app=x', SuiteBar::panelUrl('https://suite.example.test/notifications?app=x'));
        $this->assertSame('https://suite.example.test/panel', SuiteBar::panelUrl('https://suite.example.test/panel'));
        foreach ([
            'https://suite.example.test.evil.example/notifications',
            'https://suite.example.testnotifications',
            'https://evil.example/https://suite.example.test/',
            'http://suite.example.test/notifications',
            'javascript:alert(1)',
            '/notifications',
            null,
            42,
        ] as $url) {
            $this->assertSame('https://suite.example.test/notifications', SuiteBar::panelUrl($url), (string) json_encode($url));
        }
    }

    public function test_a_dashboard_that_is_down_slow_refuses_or_answers_garbage_gives_no_bar(): void
    {
        $this->install();
        $person = $this->supervisor();
        $ask = fn () => $this->signedIn($person)->get('/suite-bar')->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');

        $this->answer = null;
        $ask();
        $this->answer = self::bar();
        $this->slow = true;
        $ask();
        $this->slow = false;
        foreach ([401, 403, 404, 500, 503, 302] as $status) {
            $this->status = $status;
            $ask();
        }
        $this->status = 200;
        foreach (['<html>oops</html>', ['contract' => 2] + self::bar(), ['unread' => -3] + self::bar()] as $answer) {
            $this->answer = $answer;
            $ask();
        }

        $this->assertCount(11, $this->dashboardRequests);
        // The pages still work.
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_the_answer_is_kept_for_60_seconds_and_a_dismissal_clears_it(): void
    {
        $this->install();
        $person = $this->supervisor();

        $this->signedIn($person)->get('/suite-bar')->assertOk();
        $this->get('/suite-bar')->assertOk()->assertJsonPath('unread', 3);
        $this->assertCount(1, $this->dashboardRequests);

        // A failure is kept too, so that a busy page does not ask a dashboard that is down again and again.
        $this->travel(61)->seconds();
        $this->answer = null;
        $this->get('/suite-bar')->assertNoContent();
        $this->get('/suite-bar')->assertNoContent();
        $this->assertCount(2, $this->dashboardRequests);

        $this->travel(61)->seconds();
        $this->answer = ['unread' => 4, 'unreadText' => '4 unread'] + self::bar();
        $this->get('/suite-bar')->assertOk()->assertJsonPath('unread', 4);
        $this->assertCount(3, $this->dashboardRequests);

        $this->post('/suite-bar/messages/7/dismiss')->assertNoContent();
        $this->assertCount(4, $this->dashboardRequests);
        $this->get('/suite-bar')->assertOk();
        $this->assertCount(5, $this->dashboardRequests);
    }

    public function test_a_dismissal_is_forwarded_with_the_persons_token_and_always_answers_204(): void
    {
        $this->install();
        $person = $this->employee(['locale' => 'fi']);
        $route = Route::getRoutes()->getByName('suite-bar.dismiss');
        $this->assertNotNull($route);
        $this->assertContains('web', $route->gatherMiddleware(), 'The web group checks the CSRF token.');
        $this->assertSame(['POST'], $route->methods());

        $this->signedIn($person)->post('/suite-bar/messages/7/dismiss', [], ['X-CSRF-TOKEN' => session()->token()])->assertNoContent();
        $request = $this->dashboardRequests[0];
        $this->assertSame(FakeOidcProvider::SUITE_URL.'/api/suite-bar/messages/7/dismiss', $request->url());
        $this->assertSame('POST', $request->method());
        $this->assertSame(['Bearer access-1'], $request->header('Authorization'));
        $this->assertSame(['fi'], $request->header('Accept-Language'));

        foreach ([404, 500] as $status) {
            $this->status = $status;
            $this->post('/suite-bar/messages/7/dismiss')->assertNoContent();
        }
        $this->answer = null;
        $this->post('/suite-bar/messages/7/dismiss')->assertNoContent();
        $this->slow = true;
        $this->post('/suite-bar/messages/7/dismiss')->assertNoContent();
        $this->assertCount(5, $this->dashboardRequests);

        $this->post('/suite-bar/messages/0/dismiss')->assertNotFound();
        $this->post('/suite-bar/messages/abc/dismiss')->assertNotFound();
        $this->get('/suite-bar/messages/7/dismiss')->assertStatus(405);
        $this->assertCount(5, $this->dashboardRequests);
    }

    public function test_an_expiring_token_is_refreshed_and_a_failed_refresh_gives_no_bar(): void
    {
        $this->install();
        $person = $this->supervisor();
        $this->provider->refreshToken = 'refresh-1';

        $this->signedIn($person, expiresIn: 10)->get('/suite-bar')->assertOk();
        $this->assertSame(1, $this->provider->refreshes);
        $this->assertSame(['Bearer access-2'], $this->dashboardRequests[0]->header('Authorization'));
        $this->assertSame('access-2', session(SessionTokens::SESSION_KEY)['access']);

        // Another person's tokens are not used.
        $other = $this->supervisor();
        $this->actingAs($other)->withSession([SessionTokens::SESSION_KEY => ['user' => $person->id, 'access' => 'access-1', 'refresh' => null, 'expires' => now()->getTimestamp() + 300], SuiteBar::SESSION_KEY => null])
            ->get('/suite-bar')->assertNoContent();

        $this->provider->refuseRefresh = true;
        $this->signedIn($person, expiresIn: 10, refresh: 'refresh-old')->get('/suite-bar')->assertNoContent();
        $this->signedIn($person, expiresIn: 10, refresh: null)->get('/suite-bar')->assertNoContent();
        $this->assertCount(1, $this->dashboardRequests);
    }

    public function test_settings_that_cannot_work_are_reported(): void
    {
        config(['oidc.suite_internal_url' => 'portal:8080']);
        $this->assertContains('SUITE_INTERNAL_URL must start with https:// or http://.', Settings::problems());
        config(['oidc.suite_internal_url' => 'http://portal:8080']);
        $this->assertNotContains('SUITE_INTERNAL_URL must start with https:// or http://.', Settings::problems());

        config(['oidc.suite_url' => 'https://suite.example.test', 'oidc.suite_internal_url' => '']);
        $this->assertSame('https://suite.example.test', Settings::suiteInternalUrl());
        $this->assertFalse(Settings::suiteBarEnabled(), 'Without single sign-on there is no bar.');
    }
}
