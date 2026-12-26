<?php

namespace Tests\Feature;

use App\Models\User;
use App\Oidc\SessionTokens;
use App\Suite\SuiteBar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/** The person's language is the same in the whole suite (integration contract 1, "Language"). */
class SuiteLanguageTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'employee-onboarding';

    private FakeOidcProvider $provider;

    /** @var list<Request> What the dashboard was told. */
    private array $told = [];

    /** @var array<string, mixed> What the dashboard's bar adds to the plain one. */
    private array $bar = [];

    /** The dashboard's answer to a changed language; null for a connection failure. */
    private ?int $status = 204;

    private function install(): void
    {
        $this->provider = FakeOidcProvider::install(self::CLIENT_ID);
        $this->provider->others = function (Request $request) {
            if (str_ends_with($request->url(), '/api/suite-bar/language')) {
                $this->told[] = $request;

                return $this->status === null ? Http::failedConnection() : Http::response('', $this->status);
            }

            return str_ends_with($request->url(), '/api/suite-bar')
                ? Http::response(['contract' => 1, 'unread' => 0, 'unreadText' => 'none', 'messages' => []] + $this->bar) : null;
        };
    }

    /** A person signed in with single sign-on, with a bar kept a moment ago. */
    private function signedIn(User $user): static
    {
        return $this->actingAs($user)->withSession([
            SessionTokens::SESSION_KEY => ['user' => $user->id, 'access' => 'access-1', 'refresh' => 'refresh-1', 'expires' => now()->getTimestamp() + 300],
            SuiteBar::SESSION_KEY => ['at' => now()->getTimestamp(), 'locale' => 'fi', 'bar' => null],
        ]);
    }

    /** Signs in through the provider from an address with this query; gives the provider's query and the last page. */
    private function signIn(string $query): array
    {
        $start = $this->get('/auth/oidc/login?'.$query)->assertRedirect();
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $authorization);
        $claims = $this->provider->person('sub-1', 'person@example.com', 'supervisor');
        $this->provider->nextIdToken = $this->provider->sign(['nonce' => $authorization['nonce']] + $claims);
        $name = $start->headers->getCookies()[0]->getName();
        foreach ($start->headers->getCookies() as $cookie) {
            $name = str_ends_with($cookie->getName(), 'oidc_pending') ? $cookie->getName() : $name;
        }
        $page = $this->withCookie($name, (string) $start->getCookie($name)?->getValue())
            ->get('/auth/oidc/callback?code=code-1&state='.urlencode((string) $authorization['state']));

        return [$authorization, $page];
    }

    private function assertLanguage(string $language, TestResponse $page): void
    {
        $page->assertOk()->assertSee('<html lang="'.$language.'">', false);
    }

    public function test_the_address_decides_the_first_page(): void
    {
        $this->install();
        $user = $this->supervisor(['email' => 'person@example.com', 'locale' => 'fi']);
        $this->withSession([SuiteBar::SESSION_KEY => ['at' => now()->getTimestamp(), 'locale' => 'en', 'bar' => null]]);

        [$authorization, $page] = $this->signIn('next=/account&lang=en');

        $this->assertSame('en', $authorization['ui_locales']);
        $this->assertLanguage('en', $page);
        $page->assertSessionMissing(SuiteBar::SESSION_KEY);
        $this->assertSame('en', $user->refresh()->locale);
        $this->assertLanguage('en', $this->get('/account'));
        $this->assertSame([], $this->told, 'The dashboard knows it already.');
    }

    public function test_a_new_person_gets_the_language_of_the_address(): void
    {
        $this->install();
        config(['app.locale' => 'fi']);

        $this->signIn('lang=en');

        $this->assertSame('en', User::query()->where('email', 'person@example.com')->sole()->locale);
    }

    #[DataProvider('unknownLanguages')]
    public function test_an_unknown_language_in_the_address_changes_nothing(string $query): void
    {
        $this->install();
        $user = $this->supervisor(['email' => 'person@example.com', 'locale' => 'en']);

        [$authorization] = $this->signIn('next=/account'.$query);

        $this->assertArrayNotHasKey('ui_locales', $authorization);
        $this->assertSame('en', $user->refresh()->locale);
        $this->assertLanguage('en', $this->get('/account'));
    }

    /** @return array<string, array{string}> */
    public static function unknownLanguages(): array
    {
        return ['none' => [''], 'empty' => ['&lang='], 'another' => ['&lang=sv'], 'capitals' => ['&lang=FI'], 'a list' => ['&lang[]=fi']];
    }

    public function test_the_bars_language_is_taken_into_use_and_saved(): void
    {
        $this->install();
        $this->bar = ['language' => 'fi'];
        $user = $this->supervisor(['locale' => 'en']);

        $this->signedIn($user)->get('/suite-bar')->assertOk()->assertJsonPath('language', 'fi');

        $this->assertSame('fi', $user->refresh()->locale);
        $this->assertLanguage('fi', $this->get('/account'));
        $this->assertSame([], $this->told);
    }

    public function test_a_missing_or_unknown_language_of_the_bar_changes_nothing(): void
    {
        $this->install();
        $user = $this->supervisor(['locale' => 'en']);

        foreach ([[], ['language' => 'sv'], ['language' => null], ['language' => ['fi']], ['language' => 1]] as $bar) {
            $this->bar = $bar;
            $this->signedIn($user)->get('/suite-bar')->assertOk()->assertJsonMissingPath('language');
            $this->assertSame('en', $user->refresh()->locale);
        }
    }

    public function test_only_a_page_that_loses_nothing_may_load_itself_again(): void
    {
        $this->install();
        $user = $this->supervisor(['locale' => 'en']);

        $this->signedIn($user)->get('/account')->assertSee('data-follow-language', false);
        // What the person typed and a notice are shown only once.
        $this->from('/account')->followingRedirects()->put('/account', ['name' => '', 'locale' => 'en'])->assertOk()->assertDontSee('data-follow-language', false);
        $this->from('/account')->followingRedirects()->put('/account', ['name' => 'Typed', 'locale' => 'en'])->assertOk()
            ->assertSee(__('account.saved', [], 'en'))->assertDontSee('data-follow-language', false);
        $this->get('/account')->assertSee('data-follow-language', false);
    }

    public function test_the_switch_tells_the_dashboard_and_forgets_the_kept_bar(): void
    {
        $this->install();
        config(['oidc.suite_internal_url' => 'http://portal:8080']);
        $user = $this->supervisor(['locale' => 'fi']);

        $this->signedIn($user)->post(route('locale', 'en'))->assertRedirect()->assertSessionMissing(SuiteBar::SESSION_KEY);

        $this->assertSame('en', $user->refresh()->locale);
        $this->assertCount(1, $this->told);
        $this->assertSame('PUT', $this->told[0]->method());
        $this->assertSame('http://portal:8080/api/suite-bar/language', $this->told[0]->url());
        $this->assertSame(['Bearer access-1'], $this->told[0]->header('Authorization'));
        $this->assertSame('{"language":"en"}', $this->told[0]->body());
    }

    public function test_the_account_page_tells_only_a_changed_language(): void
    {
        $this->install();
        $user = $this->supervisor(['locale' => 'fi']);

        $this->signedIn($user)->put('/account', ['name' => 'New Name', 'locale' => 'fi'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->told);
        $this->signedIn($user)->put('/account', ['name' => 'New Name', 'locale' => 'en'])->assertSessionHasNoErrors()->assertSessionMissing(SuiteBar::SESSION_KEY);
        $this->assertSame('{"language":"en"}', $this->told[0]->body());
        $this->assertSame('en', $user->refresh()->locale);
    }

    public function test_an_administrator_tells_only_their_own_language(): void
    {
        $this->install();
        $admin = $this->admin(['locale' => 'fi']);
        $other = $this->supervisor(['locale' => 'fi']);
        $save = fn (User $user) => $this->signedIn($admin)->put(route('users.update', $user), [
            'name' => $user->name, 'email' => $user->email, 'role' => $user->role->value, 'locale' => 'en', 'is_active' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

        $save($other);
        $this->assertSame('en', $other->refresh()->locale);
        $this->assertSame([], $this->told);

        $save($admin);
        $this->assertSame('en', $admin->refresh()->locale);
        $this->assertCount(1, $this->told);
    }

    public function test_a_dashboard_that_fails_does_not_stop_the_switch(): void
    {
        $this->install();
        $user = $this->supervisor(['locale' => 'fi']);

        foreach ([null, 400, 401, 404, 500, 302] as $i => $status) {
            $this->status = $status;
            $language = $i % 2 === 0 ? 'en' : 'fi';
            $this->signedIn($user)->post(route('locale', $language))->assertRedirect()->assertSessionMissing(SuiteBar::SESSION_KEY);
            $this->assertSame($language, $user->refresh()->locale);
        }
        $this->assertCount(6, $this->told);
    }

    public function test_nothing_is_sent_without_the_suite_or_a_token(): void
    {
        $this->install();
        $user = $this->supervisor(['locale' => 'fi']);

        // Before signing in, and after a password sign-in.
        $this->post(route('locale', 'en'))->assertRedirect();
        $this->actingAs($user)->post(route('locale', 'en'))->assertRedirect();
        $this->assertSame('en', $user->refresh()->locale);

        config(['oidc.suite_url' => '']);
        $this->signedIn($user)->post(route('locale', 'fi'))->assertRedirect();
        config(['oidc.suite_url' => FakeOidcProvider::SUITE_URL, 'oidc.issuer' => '']);
        $this->signedIn($user)->post(route('locale', 'en'))->assertRedirect();

        $this->assertSame('en', $user->refresh()->locale);
        $this->assertSame([], $this->told);
    }
}
