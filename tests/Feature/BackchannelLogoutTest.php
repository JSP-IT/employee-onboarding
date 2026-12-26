<?php

namespace Tests\Feature;

use App\Models\User;
use App\Oidc\SignOnSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** The provider's sign-out notice, OpenID Connect Back-Channel Logout (JSP-IT Business Suite integration contract 1). */
class BackchannelLogoutTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private const EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    private FakeOidcProvider $provider;

    /** @var array<string, array<string, string>> The cookies of each browser. */
    private array $browsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        config(['session.driver' => 'database']);
    }

    /** A request of one of several browsers: each has its own cookies, and nothing stays in memory between requests. */
    private function visit(string $browser, string $uri, string $method = 'GET', array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->defaultCookies = $this->browsers[$browser] ?? [];

        $response = $method === 'GET' ? $this->get($uri) : $this->post($uri, $data);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->browsers[$browser][$cookie->getName()] = (string) $response->getCookie($cookie->getName())?->getValue();
        }

        return $response;
    }

    /** Single sign-on in a browser; gives the ID token. */
    private function signIn(string $browser, string $subject, ?string $sid): string
    {
        $location = (string) $this->visit($browser, '/auth/oidc/login')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $claims = $this->provider->person($subject, $subject.'@example.test', 'admin') + ['nonce' => $query['nonce']];
        $idToken = $this->provider->sign($claims + ($sid === null ? [] : ['sid' => $sid]));
        $this->provider->nextIdToken = $idToken;
        $this->visit($browser, '/auth/oidc/callback?code=code-1&state='.urlencode((string) $query['state']))->assertOk();
        $this->assertSignedIn($browser);

        return $idToken;
    }

    private function assertSignedIn(string $browser): void
    {
        $this->visit($browser, '/account')->assertOk();
    }

    private function assertSignedOut(string $browser): void
    {
        $this->visit($browser, '/account')->assertRedirect(route('login', ['next' => '/account']));
    }

    /** @return array<string, mixed> The claims of a logout token. */
    private function claims(array $claims): array
    {
        $now = now()->getTimestamp();

        return $claims + ['iss' => FakeOidcProvider::ISSUER, 'aud' => self::CLIENT_ID, 'iat' => $now, 'exp' => $now + 120, 'jti' => 'logout-1', 'events' => [self::EVENT => (object) []]];
    }

    /** The provider calls the application's internal address, without cookies. */
    private function notify(?string $token): TestResponse
    {
        $this->defaultCookies = [];

        return $this->post('http://app:8080/auth/oidc/backchannel-logout', $token === null ? [] : ['logout_token' => $token]);
    }

    private function assertEnds(array $claims): void
    {
        $response = $this->notify($this->provider->sign($this->claims($claims)))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('', $response->getContent());
        // Outside the web pages' middleware: no session, so neither a cookie nor a CSRF token.
        $this->assertSame([], $response->headers->getCookies());
    }

    /** @return array<string, array{string}> */
    public static function sessionDrivers(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    #[DataProvider('sessionDrivers')]
    public function test_a_notice_ends_the_sessions_of_the_provider_session_only(string $driver): void
    {
        $files = sys_get_temp_dir().'/sessions-'.uniqid();
        File::makeDirectory($files);
        config(['session.driver' => $driver, 'session.files' => $files]);
        $user = User::factory()->create(['email' => 'anna@example.test']);
        $this->visit('password', '/login', 'POST', ['email' => $user->email, 'password' => 'correct horse battery'])->assertRedirect();
        $this->signIn('office', 'anna', 'sid-1');
        $this->signIn('home', 'anna', 'sid-2');
        $this->signIn('other', 'ben', 'sid-3');

        $this->assertEnds(['sub' => 'anna', 'sid' => 'sid-1']);

        $this->assertSignedOut('office');
        $this->assertSignedIn('home');
        $this->assertSignedIn('password');
        $this->assertSignedIn('other');

        // The same browser can sign in again, and the old notice does not end the new session.
        $this->signIn('office', 'anna', 'sid-4');
        $this->assertEnds(['sub' => 'anna', 'sid' => 'sid-1']);
        $this->assertSignedIn('office');
        File::deleteDirectory($files);
    }

    public function test_a_notice_without_a_session_ends_all_of_the_person(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.test']);
        $this->visit('password', '/login', 'POST', ['email' => $user->email, 'password' => 'correct horse battery'])->assertRedirect();
        $this->signIn('office', 'anna', 'sid-1');
        $this->signIn('home', 'anna', null);
        $this->signIn('other', 'ben', 'sid-3');

        $this->assertEnds(['sub' => 'anna']);

        $this->assertSignedOut('office');
        $this->assertSignedOut('home');
        $this->assertSignedIn('password');
        $this->assertSignedIn('other');
    }

    public function test_an_open_page_gets_nothing_after_the_notice(): void
    {
        $this->signIn('office', 'anna', 'sid-1');
        $this->provider->others = fn () => Http::response(['contract' => 1, 'unread' => 3, 'messages' => []]);
        $this->assertEnds(['sid' => 'sid-1']);
        $requests = count($this->provider->requestedUrls);

        $this->visit('office', '/suite-bar')->assertNoContent();
        $this->assertCount($requests, $this->provider->requestedUrls, 'No call with the tokens of an ended session.');
        $this->assertSignedOut('office');
    }

    public function test_an_unknown_session_is_fine(): void
    {
        $this->signIn('office', 'anna', 'sid-1');

        $this->assertEnds(['sid' => 'unknown']);
        $this->assertEnds(['sub' => 'unknown']);

        $this->assertSignedIn('office');
    }

    public function test_tokens_that_are_not_valid_end_nothing(): void
    {
        $idToken = $this->signIn('office', 'anna', 'sid-1');
        $now = now()->getTimestamp();
        $claims = $this->claims(['sub' => 'anna', 'sid' => 'sid-1']);
        $without = fn (string $name) => $this->provider->sign(array_diff_key($claims, [$name => true]));
        $with = fn (array $changed) => $this->provider->sign($changed + $claims);
        $b64 = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

        $tokens = [
            'missing' => null,
            'empty' => '',
            'not a token' => 'abc',
            'too long' => str_repeat('a', 65537),
            'the ID token of the session' => $idToken,
            'an access token' => $this->provider->sign($this->provider->person('anna', 'anna@example.test', 'admin') + ['sid' => 'sid-1']),
            'no signature' => $b64(['alg' => 'none', 'typ' => 'JWT']).'.'.$b64($claims).'.',
            'no signature, with a key' => $b64(['alg' => 'none', 'kid' => 'test-key']).'.'.$b64($claims).'.',
            'wrong signature' => $this->provider->signWithWrongKey($claims),
            'unknown key' => $this->provider->signWithUnknownKey($claims),
            'issuer' => $with(['iss' => 'https://auth.example.test/realms/other']),
            'audience' => $with(['aud' => ['another-app']]),
            'expired' => $with(['iat' => $now - 300, 'exp' => $now - 100]),
            'from the future' => $with(['iat' => $now + 300, 'exp' => $now + 600]),
            'no expiry' => $without('exp'),
            'no issue time' => $without('iat'),
            'no events' => $without('events'),
            'another event' => $with(['events' => ['http://schemas.openid.net/event/other' => (object) []]]),
            'events as a list' => $with(['events' => [self::EVENT]]),
            'events as text' => $with(['events' => self::EVENT]),
            'nonce' => $with(['nonce' => 'n']),
            'neither session nor person' => $this->provider->sign(array_diff_key($claims, ['sid' => true, 'sub' => true])),
            'session is not text' => $with(['sid' => ['sid-1']]),
        ];
        foreach ($tokens as $case => $token) {
            $response = $this->notify($token);
            $this->assertSame(400, $response->getStatusCode(), $case);
            $this->assertSame(['error' => 'invalid_request'], $response->json(), $case);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $case);
        }
        $this->get('/auth/oidc/backchannel-logout?logout_token='.$this->provider->sign($claims))->assertStatus(405);
        $this->post('/auth/oidc/backchannel-logout?logout_token='.$this->provider->sign($claims))->assertStatus(400);

        $this->assertSignedIn('office');
    }

    public function test_unknown_keys_do_not_make_the_application_fetch_the_keys_again_and_again(): void
    {
        $token = $this->provider->signWithUnknownKey($this->claims(['sid' => 'sid-1']));
        for ($i = 0; $i < 5; $i++) {
            $this->notify($token)->assertStatus(400);
        }

        $fetched = array_filter($this->provider->requestedUrls, fn (string $url) => str_ends_with($url, '/certs'));
        $this->assertCount(2, $fetched, 'The keys once, and once more for the unknown key.');
    }

    public function test_keys_that_cannot_be_fetched_give_503(): void
    {
        $token = $this->provider->sign($this->claims(['sid' => 'sid-1']));
        config(['oidc.issuer' => 'https://down.example.test']);
        $this->provider->others = fn () => Http::response('Service unavailable', 503);

        $response = $this->notify($token)->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_without_single_sign_on_there_is_no_such_address(): void
    {
        $token = $this->provider->sign($this->claims(['sid' => 'sid-1']));

        config(['isolated.mode' => true]);
        $this->notify($token)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        config(['isolated.mode' => false, 'oidc.issuer' => '']);
        $this->notify($token)->assertNotFound();
    }

    public function test_a_session_from_before_the_update_ends_too(): void
    {
        $this->signIn('office', 'anna', 'sid-1');
        // As the earlier version left it: an ID token, but no row.
        DB::table(SignOnSessions::TABLE)->delete();
        $session = $this->app['session']->driver();
        $session->forget(SignOnSessions::SESSION_KEY);
        $session->save();

        $this->assertSignedIn('office');
        $this->assertEnds(['sid' => 'sid-1']);
        $this->assertSignedOut('office');
    }

    public function test_the_rows_live_as_long_as_the_sessions(): void
    {
        $this->signIn('used', 'anna', 'sid-1');
        $this->signIn('left', 'anna', 'sid-2');
        for ($i = 0; $i < 3; $i++) {
            $this->travel((int) config('session.lifetime') - 10)->minutes();
            $this->assertSignedIn('used');
        }
        $this->signIn('new', 'ben', 'sid-3');

        $this->assertEqualsCanonicalizing(['sid-1', 'sid-3'], DB::table(SignOnSessions::TABLE)->pluck('sid')->all());
        $this->assertSignedIn('used');
        $this->assertSignedOut('left');

        // Signing out here removes the row at once.
        $this->visit('new', '/logout', 'POST')->assertRedirect();
        $this->assertSame(['sid-1'], DB::table(SignOnSessions::TABLE)->pluck('sid')->all());
    }
}
