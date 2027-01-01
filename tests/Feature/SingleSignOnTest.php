<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OidcController;
use App\Models\User;
use App\Oidc\InvalidToken;
use App\Oidc\OidcClient;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** Single sign-on with an OpenID Connect provider (JSP-IT Business Suite integration contract 1). */
class SingleSignOnTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    /** @var array<string, string> The query of the last authorization request. */
    private array $authorization = [];

    private function enable(bool $localLogin = true): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID, $localLogin);
    }

    /** Starts single sign-on in the browser. */
    private function start(string $next = '/my-tasks'): TestResponse
    {
        $response = $this->get('/auth/oidc/login?next='.urlencode($next));
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(FakeOidcProvider::ISSUER.'/protocol/openid-connect/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->authorization = array_map('strval', $query);

        return $response;
    }

    /** The provider sends the browser back with a code; the token endpoint gives an ID token with these claims. */
    private function returnFromProvider(TestResponse $start, ?array $claims, ?string $state = null): TestResponse
    {
        if ($claims !== null) {
            $claims['nonce'] ??= $this->authorization['nonce'];
            $this->provider->nextIdToken = $this->provider->sign($claims);
        }
        $cookie = $this->pendingCookie($start);

        return $this->withCookie($cookie->getName(), (string) $cookie->getValue())
            ->get('/auth/oidc/callback?code=code-1&state='.urlencode($state ?? $this->authorization['state']));
    }

    /** @param array<string, mixed> $claims */
    private function signIn(array $claims, string $next = '/my-tasks'): TestResponse
    {
        return $this->returnFromProvider($this->start($next), $claims);
    }

    private function pendingCookie(TestResponse $response): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (str_ends_with($cookie->getName(), 'oidc_pending')) {
                return $response->getCookie($cookie->getName());
            }
        }
        $this->fail('No pending sign-in cookie.');
    }

    public function test_a_localhost_issuer_is_reached_through_the_system_resolver(): void
    {
        $resolve = fn (string $host): string => $host === 'auth.localhost' ? '172.20.0.2' : $host;

        $this->assertSame('auth.localhost:8480:172.20.0.2', OidcClient::localhostResolve('http://auth.localhost:8480/realms/jsp-suite', $resolve));
        $this->assertSame('auth.localhost:443:172.20.0.2', OidcClient::localhostResolve('https://AUTH.localhost/realms/x', $resolve));
        $this->assertSame('auth.localhost:80:172.20.0.2', OidcClient::localhostResolve('http://auth.localhost/realms/x', $resolve));
        // Not a *.localhost name, no answer from the system resolver, or the loopback address: curl decides itself.
        $this->assertNull(OidcClient::localhostResolve('https://auth.example.com/realms/x', $resolve));
        $this->assertNull(OidcClient::localhostResolve('http://other.localhost:8480/realms/x', $resolve));
        $this->assertNull(OidcClient::localhostResolve('http://auth.localhost/realms/x', fn (string $host): string => '127.0.0.1'));
    }

    public function test_provider_roles_map_to_the_most_privileged_known_role(): void
    {
        $this->assertNull(UserRole::fromProviderRoles([]));
        $this->assertNull(UserRole::fromProviderRoles(['unknown', 'manage-users', 'viewer', 'editor']));
        $this->assertSame(UserRole::Employee, UserRole::fromProviderRoles(['employee']));
        $this->assertSame(UserRole::Supervisor, UserRole::fromProviderRoles(['employee', 'supervisor']));
        $this->assertSame(UserRole::Admin, UserRole::fromProviderRoles(['Admin', 'employee']));
        $this->assertSame(UserRole::Supervisor, UserRole::fromProviderRoles([' SUPERVISOR ', 'unknown']));
    }

    public function test_sign_in_uses_pkce_and_creates_a_user_with_the_role_from_the_token(): void
    {
        $this->enable();

        $start = $this->start('/plans?status=active');
        $this->assertSame('code', $this->authorization['response_type']);
        $this->assertSame(self::CLIENT_ID, $this->authorization['client_id']);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/auth/oidc/callback', $this->authorization['redirect_uri']);
        $this->assertSame('openid profile email', $this->authorization['scope']);
        $this->assertSame('S256', $this->authorization['code_challenge_method']);
        $this->assertNotEmpty($this->authorization['nonce']);

        // The session cookie is SameSite=Strict, so the pending sign-in has a cookie of its own that the browser sends
        // with the provider's cross-site redirect back: SameSite=Lax, HttpOnly and short-lived.
        $this->assertSame('strict', config('session.same_site'));
        $cookie = $this->pendingCookie($start);
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertLessThanOrEqual(now()->addMinutes(10)->getTimestamp() + 1, $cookie->getExpiresTime());

        $response = $this->returnFromProvider($start, $this->provider->person('sub-new', 'New.Person@example.com', 'supervisor', 'unknown'));

        $response->assertOk()->assertSee('content="0;url=/plans?status=active"', false);
        $user = User::query()->where('email', 'new.person@example.com')->sole();
        $this->assertSame('sub-new', $user->oidc_subject);
        $this->assertSame(UserRole::Supervisor, $user->role);
        $this->assertSame('Test sub-new', $user->name);
        $this->assertFalse($user->hasPassword());
        $this->assertNotNull($user->last_login_at);
        $this->assertAuthenticatedAs($user);
        $this->assertIsString(session(OidcController::SESSION_ID_TOKEN));

        // The code was exchanged with the PKCE verifier and the client's credentials.
        $request = $this->provider->tokenRequests[0];
        $this->assertSame(OidcClient::codeChallenge($request['code_verifier']), $this->authorization['code_challenge']);
        $this->assertSame('code-1', $request['code']);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/auth/oidc/callback', $request['redirect_uri']);
        $this->assertSame('Basic '.base64_encode(self::CLIENT_ID.':test-secret'), $request->header('Authorization')[0]);

        // The signed-in session works with the auth.session middleware, although the user has no password.
        $this->get(route('tasks.mine'))->assertOk();
    }

    public function test_a_verified_email_links_an_existing_user_and_every_sign_in_updates_name_and_role(): void
    {
        $this->enable();
        $user = $this->employee(['email' => 'anna@example.com', 'name' => 'Anna']);

        $this->signIn($this->provider->person('sub-anna', 'Anna@Example.com', 'ADMIN', 'employee'))->assertOk();
        $user->refresh();
        $this->assertSame('sub-anna', $user->oidc_subject);
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertTrue($user->hasPassword(), 'A linked user keeps their password.');

        $claims = $this->provider->person('sub-anna', 'anna.new@example.com', 'supervisor');
        $claims['name'] = 'Anna Renamed';
        $this->signIn($claims)->assertOk();
        $user->refresh();
        $this->assertSame(['Anna Renamed', 'anna.new@example.com', UserRole::Supervisor], [$user->name, $user->email, $user->role]);
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_unverified_email_of_an_existing_user_is_refused(): void
    {
        $this->enable();
        $user = $this->supervisor(['email' => 'supervisor@example.com']);
        $claims = $this->provider->person('sub-x', 'supervisor@example.com', 'admin');
        $claims['email_verified'] = false;

        $this->signIn($claims)->assertForbidden()->assertSee(__('sso.email_conflict'));

        $this->assertNull($user->refresh()->oidc_subject);
        $this->assertSame(UserRole::Supervisor, $user->role);
        $this->assertGuest();
    }

    public function test_a_user_linked_to_another_subject_is_not_taken_over(): void
    {
        $this->enable();
        $this->supervisor(['email' => 'taken@example.com', 'oidc_subject' => 'sub-original']);

        $this->signIn($this->provider->person('sub-other', 'taken@example.com', 'admin'))->assertForbidden();

        $this->assertSame(UserRole::Supervisor, User::query()->sole()->role);
        $this->assertGuest();
    }

    public function test_a_person_without_a_role_in_this_app_gets_no_access(): void
    {
        $this->enable();

        $this->signIn($this->provider->person('sub-1', 'someone@example.com'))
            ->assertForbidden()->assertSee(__('sso.no_access'));

        $other = $this->provider->person('sub-2', 'someone@example.com');
        $other['resource_access'] = ['another-app' => ['roles' => ['admin']]];
        $this->signIn($other)->assertForbidden();

        $this->assertSame(0, User::query()->count());
        $this->assertGuest();
    }

    public function test_a_deactivated_user_stays_out(): void
    {
        $this->enable();
        $this->supervisor(['email' => 'gone@example.com', 'is_active' => false]);

        $this->signIn($this->provider->person('sub-gone', 'gone@example.com', 'supervisor'))
            ->assertForbidden()->assertSee(__('sso.inactive'));

        $this->assertGuest();
    }

    public function test_a_wrong_or_reused_state_and_a_wrong_nonce_fail(): void
    {
        $this->enable();

        $start = $this->start();
        $this->returnFromProvider($start, $this->provider->person('sub-1', 'a@example.com', 'employee'), 'wrong-state')->assertStatus(400);
        $this->assertGuest();

        // Without the pending sign-in cookie (another browser) the state is not accepted either.
        $start = $this->start();
        $this->provider->nextIdToken = $this->provider->sign($this->provider->person('sub-1', 'a@example.com', 'employee') + ['nonce' => $this->authorization['nonce']]);
        $this->get('/auth/oidc/callback?code=code-1&state='.urlencode($this->authorization['state']))->assertStatus(400);

        $start = $this->start();
        $claims = $this->provider->person('sub-1', 'a@example.com', 'employee');
        $claims['nonce'] = 'not-the-nonce';
        $this->returnFromProvider($start, $claims)->assertStatus(400)->assertSee(__('sso.failed'));
        $this->assertGuest();

        // A state works once.
        $start = $this->start();
        $this->returnFromProvider($start, $this->provider->person('sub-1', 'a@example.com', 'employee'))->assertOk();
        auth()->logout();
        $this->returnFromProvider($start, $this->provider->person('sub-1', 'a@example.com', 'employee'))->assertStatus(400);
        $this->assertGuest();
    }

    public function test_id_tokens_are_checked_for_issuer_audience_expiry_signature_and_nonce(): void
    {
        $this->enable();
        $client = app(OidcClient::class);
        $valid = $this->provider->person('sub-1', 'a@example.com', 'employee') + ['nonce' => 'n-1'];
        $this->assertSame('sub-1', $client->verifyIdToken($this->provider->sign($valid), 'n-1')->subject);

        $cases = [
            'wrong issuer' => $this->provider->sign(['iss' => 'https://elsewhere.example.test/realms/suite'] + $valid),
            'wrong audience' => $this->provider->sign(['aud' => 'another-app', 'azp' => 'another-app'] + $valid),
            'expired' => $this->provider->sign(['exp' => now()->getTimestamp() - 120] + $valid),
            'no expiry' => $this->provider->sign(array_diff_key($valid, ['exp' => true])),
            'unknown key' => $this->provider->signWithUnknownKey($valid),
            'bad signature' => $this->provider->signWithWrongKey($valid),
            'not a token' => 'not.a.token',
        ];
        foreach ($cases as $name => $token) {
            try {
                $client->verifyIdToken($token, 'n-1');
                $this->fail("Accepted an ID token with {$name}.");
            } catch (InvalidToken) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidToken::class);
        $client->verifyIdToken($this->provider->sign($valid), 'another-nonce');
    }

    public function test_the_last_admin_rule_does_not_block_a_role_from_the_provider(): void
    {
        $this->enable();
        $admin = $this->admin(['email' => 'only.admin@example.com', 'oidc_subject' => 'sub-admin']);

        $this->signIn($this->provider->person('sub-admin', 'only.admin@example.com', 'employee'))->assertOk();

        $this->assertSame(UserRole::Employee, $admin->refresh()->role);
    }

    public function test_signing_out_ends_the_session_at_the_provider(): void
    {
        $this->enable();
        $this->signIn($this->provider->person('sub-1', 'a@example.com', 'supervisor'))->assertOk();
        $idToken = session(OidcController::SESSION_ID_TOKEN);

        $csp = $this->get(route('dashboard'))->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self' https://auth.example.test;", (string) $csp);

        $response = $this->post(route('logout'));
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(FakeOidcProvider::ISSUER.'/protocol/openid-connect/logout?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($idToken, $query['id_token_hint']);
        $this->assertSame(FakeOidcProvider::BASE_URL.'/', $query['post_logout_redirect_uri']);
        $this->assertGuest();

        // A password session signs out as before.
        $user = $this->supervisor();
        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_users_created_by_single_sign_on_cannot_use_a_password(): void
    {
        $this->enable();
        $this->signIn($this->provider->person('sub-1', 'sso.only@example.com', 'supervisor'))->assertOk();
        auth()->logout();

        $this->post(route('login'), ['email' => 'sso.only@example.com', 'password' => 'correct horse battery'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $user = User::query()->sole();
        $this->actingAs($user)->get(route('account'))->assertOk()
            ->assertDontSee('/account/password', false)->assertSee(__('sso.account_note'));
        $this->actingAs($user)->put(route('account.password'), [
            'current_password' => '', 'password' => 'a new long password', 'password_confirmation' => 'a new long password',
        ])->assertNotFound();
    }

    public function test_without_local_login_there_are_no_passwords_setup_or_user_creation(): void
    {
        $this->enable(localLogin: false);

        // No users yet: no first-run setup, the sign-in page offers only single sign-on.
        $this->get(route('setup'))->assertNotFound();
        $this->post(route('setup'), ['name' => 'X', 'email' => 'x@example.com', 'password' => 'a long enough password', 'password_confirmation' => 'a long enough password'])
            ->assertNotFound();
        $this->get(route('login'))->assertRedirect(route('oidc.login', ['next' => '/']));
        $this->withCookie(LoginController::AUTO_COOKIE, '1')->get(route('login'))->assertOk()
            ->assertSee('Business Suite')->assertDontSee('JSP-IT Business Suite')->assertSee('/auth/oidc/login', false)->assertDontSee('name="password"', false)->assertDontSee(__('auth.forgot_hint'));
        $this->assertSame(0, User::query()->count());

        $user = $this->supervisor(['email' => 'user@example.com']);
        $this->post(route('login'), ['email' => 'user@example.com', 'password' => 'correct horse battery'])->assertNotFound();
        $this->assertGuest();

        // The first person with the admin role administers the application.
        $this->signIn($this->provider->person('sub-admin', 'admin@example.com', 'admin'))->assertOk();
        $admin = User::query()->where('email', 'admin@example.com')->sole();
        $this->actingAs($admin);
        $this->get(route('account'))->assertOk()->assertDontSee('/account/password', false);
        $this->put(route('account.password'), ['current_password' => 'x', 'password' => 'a new long password', 'password_confirmation' => 'a new long password'])
            ->assertNotFound();
        $this->get(route('users.index'))->assertOk()->assertSee(__('sso.users_managed'))->assertDontSee('/admin/users/create', false);
        $this->get(route('users.create'))->assertNotFound();
        $this->post(route('users.store'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'employee', 'locale' => 'en', 'is_active' => 1, 'password' => 'a long enough password'])
            ->assertNotFound();
        $this->get(route('users.edit', $user))->assertOk()->assertSee(__('sso.role_managed'))->assertDontSee('name="password"', false);

        // A password sent with a user update is ignored.
        $hash = $user->password;
        $this->put(route('users.update', $user), ['name' => $user->name, 'email' => $user->email, 'role' => 'employee', 'locale' => 'en', 'is_active' => 1, 'password' => 'another long password'])
            ->assertRedirect(route('users.index'));
        $this->assertSame($hash, $user->refresh()->password);
        $this->assertSame(UserRole::Employee, $user->role);
    }

    public function test_with_single_sign_on_only_the_sign_in_page_goes_straight_to_single_sign_on(): void
    {
        $this->enable(localLogin: false);

        $response = $this->get(route('login'))->assertRedirect(route('oidc.login', ['next' => '/']));
        // The loop guard: short-lived, HttpOnly and sent with the provider's cross-site redirect back.
        $cookie = $response->getCookie(LoginController::AUTO_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/', $cookie->getPath());
        $this->assertLessThanOrEqual(now()->addMinute()->getTimestamp() + 1, $cookie->getExpiresTime());

        // A page that needs signing in leads through the sign-in page to single sign-on, which returns to that page.
        $this->get('/plans?status=active')->assertRedirect(route('login', ['next' => '/plans?status=active']));
        $this->get(route('login', ['next' => '/plans?status=active']))->assertRedirect(route('oidc.login', ['next' => '/plans?status=active']));
        $this->signIn($this->provider->person('sub-1', 'a@example.com', 'employee'), '/plans?status=active')
            ->assertOk()->assertSee('content="0;url=/plans?status=active"', false);

        // So does a link in an email or in another app, after which the browser leaves the session cookie out: the page
        // is in the address of the sign-in page and not only in the session.
        auth()->logout();
        $link = $this->get('/plans?status=active')->headers->get('Location');
        $this->flushSession();
        $this->get($link)->assertRedirect(route('oidc.login', ['next' => '/plans?status=active']));

        // An address that does not stay in the application is not used.
        foreach (['//evil.example', 'https://evil.example', "/\t/evil.example"] as $next) {
            $this->get(route('login', ['next' => $next]))->assertRedirect(route('oidc.login', ['next' => '/']));
        }
        foreach (['//evil.example', 'https://evil.example'] as $intended) {
            $this->withSession(['url.intended' => $intended])->get(route('login'))->assertRedirect(route('oidc.login', ['next' => '/']));
        }
    }

    public function test_with_single_sign_on_only_the_sign_in_page_stays_for_a_message(): void
    {
        $this->enable(localLogin: false);
        $user = $this->employee(['is_active' => false]);

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee(__('auth.deactivated'))->assertSee('/auth/oidc/login', false);

        $this->withSession(['errors' => (new ViewErrorBag)->put('default', new MessageBag(['email' => 'Failed.']))])
            ->get(route('login'))->assertOk()->assertSee('/auth/oidc/login', false);
    }

    public function test_with_single_sign_on_only_the_sign_in_page_stays_right_after_going_to_single_sign_on(): void
    {
        $this->enable(localLogin: false);

        $this->withCookie(LoginController::AUTO_COOKIE, '1')->get(route('login'))
            ->assertOk()->assertSee(__('sso.button_named', ['name' => 'Business Suite']));
    }

    public function test_with_single_sign_on_only_the_sign_in_page_stays_after_signing_out(): void
    {
        $this->enable(localLogin: false);
        $this->signIn($this->provider->person('sub-1', 'a@example.com', 'employee'))->assertOk();

        // The provider ends its session too and returns to the start page, so the notice needs a cookie of its own.
        $response = $this->post(route('logout'));
        $this->assertStringStartsWith(FakeOidcProvider::ISSUER.'/protocol/openid-connect/logout?', (string) $response->headers->get('Location'));
        $cookie = $response->getCookie(LoginController::SIGNED_OUT_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertLessThanOrEqual(now()->addMinutes(5)->getTimestamp() + 1, $cookie->getExpiresTime());
        $this->assertGuest();

        $this->withCookie($cookie->getName(), (string) $cookie->getValue());
        $this->get('/')->assertRedirect(route('login'));
        $page = $this->get(route('login'))->assertOk()
            ->assertSee(__('auth.signed_out'))->assertSee(__('sso.button_named', ['name' => 'Business Suite']));
        $this->assertTrue($page->getCookie(LoginController::SIGNED_OUT_COOKIE, false)?->isCleared());
    }

    public function test_with_both_ways_the_sign_in_page_offers_both_and_the_header_links_to_the_suite(): void
    {
        $this->enable();
        $this->supervisor(['email' => 'user@example.com']);

        $this->get(route('login'))->assertOk()
            ->assertSee('/auth/oidc/login', false)->assertSee('name="password"', false)->assertSee(FakeOidcProvider::SUITE_URL.'/');
        $this->post(route('login'), ['email' => 'user@example.com', 'password' => 'correct horse battery'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertSee(FakeOidcProvider::SUITE_URL.'/')->assertSee(__('sso.suite_link'));
        $this->get(route('users.create'))->assertForbidden();
    }

    public function test_without_an_issuer_the_application_works_as_before(): void
    {
        Http::preventStrayRequests();
        $this->assertSame('', config('oidc.issuer'));

        $this->get('/auth/oidc/login')->assertNotFound();
        $this->get('/auth/oidc/callback?code=x&state=y')->assertNotFound();
        $this->get(route('login'))->assertRedirect(route('setup'));
        $this->get(route('setup'))->assertOk();

        $admin = $this->admin(['email' => 'admin@example.com']);
        $this->get(route('login'))->assertOk()
            ->assertSee('name="password"', false)->assertDontSee('/auth/oidc/login', false)->assertDontSee(__('sso.suite_link'));
        $csp = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee(__('sso.suite_link'))
            ->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self';", (string) $csp);
        $this->get(route('users.create'))->assertOk()->assertSee('name="password"', false);
        $this->get(route('users.edit', $admin))->assertOk()->assertDontSee(__('sso.role_managed'));
        $this->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_the_return_path_must_be_local(): void
    {
        $this->enable();

        foreach (['//evil.example.test/x', 'https://evil.example.test/', '/\\evil.example.test', 'plans'] as $next) {
            $this->signIn($this->provider->person('sub-1', 'a@example.com', 'employee'), $next)
                ->assertOk()->assertSee('content="0;url=/"', false);
            auth()->logout();
        }
    }

    public function test_an_unreachable_provider_gives_a_clear_error(): void
    {
        config(['oidc.issuer' => FakeOidcProvider::ISSUER, 'oidc.client_secret' => 'test-secret', 'app.url' => FakeOidcProvider::BASE_URL]);
        Http::fake(['*' => Http::response('Service unavailable', 503)]);

        $this->get('/auth/oidc/login')->assertStatus(503)->assertSee(__('sso.unavailable'));
    }

    public function test_a_large_office_signs_in_from_one_address_and_there_still_is_a_limit(): void
    {
        $this->enable();
        config(['app.trusted_proxies' => '*']);
        (new AppServiceProvider($this->app))->boot();
        $this->withHeader('X-Forwarded-For', '203.0.113.7');

        for ($i = 1; $i <= 30; $i++) {
            $this->start();
            $this->assertNotSame(429, $this->get('/auth/oidc/callback')->getStatusCode());
        }
        $this->signIn($this->provider->person('sub-31', 'person31@example.com', 'admin'))->assertOk();
        $this->assertAuthenticated();

        // 62 requests so far, of 300 in a minute.
        for ($i = 63; $i <= 300; $i++) {
            $this->assertNotSame(429, $this->get('/auth/oidc/login')->getStatusCode());
        }
        $this->get('/auth/oidc/login')->assertTooManyRequests();
        $this->get('/auth/oidc/callback')->assertTooManyRequests();

        // The address is the one that the proxy tells, so another office is not held up.
        $this->withHeader('X-Forwarded-For', '203.0.113.8');
        $this->assertNotSame(429, $this->get('/auth/oidc/login')->getStatusCode());
    }

    public function test_settings_that_cannot_work_stop_the_application(): void
    {
        $boot = fn () => (new AppServiceProvider($this->app))->boot();

        config(['oidc.issuer' => '', 'oidc.local_login' => false]);
        try {
            $boot();
            $this->fail('AUTH_LOCAL_LOGIN=false without OIDC_ISSUER was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('AUTH_LOCAL_LOGIN=false needs single sign-on', $e->getMessage());
        }

        config(['oidc.issuer' => FakeOidcProvider::ISSUER, 'oidc.local_login' => true, 'oidc.client_secret' => '']);
        try {
            $boot();
            $this->fail('OIDC_ISSUER without a client secret was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('OIDC_CLIENT_SECRET', $e->getMessage());
        }

        config(['oidc.client_secret' => 'secret', 'oidc.suite_url' => 'suite.example.test']);
        $this->expectExceptionMessage('SUITE_URL must start with https:// or http://');
        $boot();
    }
}
