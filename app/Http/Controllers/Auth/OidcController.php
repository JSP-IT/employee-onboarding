<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Oidc\InvalidToken;
use App\Oidc\LinkingRefused;
use App\Oidc\OidcClient;
use App\Oidc\PendingSignIn;
use App\Oidc\ProviderUnavailable;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use App\Oidc\SignOnSessions;
use App\Oidc\UserLinker;
use App\Suite\SuiteBar;
use App\Suite\SuiteLanguage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/** Single sign-on with the authorization code flow, PKCE, state and nonce (JSP-IT Business Suite integration contract 1). */
class OidcController extends Controller
{
    /** Session key of the ID token, kept for signing out at the provider. */
    public const SESSION_ID_TOKEN = 'oidc_id_token';

    /** GET /auth/oidc/login?next=/path&lang=fi starts single sign-on; `lang` is the language chosen in the suite. */
    public function login(Request $request, OidcClient $oidc): BaseResponse
    {
        abort_unless(Settings::enabled(), 404);

        $language = SuiteLanguage::checked($request->query('lang'));
        $pending = PendingSignIn::begin(self::localPath($request->query('next')) ?? self::intendedPath($request) ?? '/', $language);
        self::showIn($language);

        try {
            $url = $oidc->authorizationUrl($pending->state, $pending->nonce, $pending->verifier, $language);
        } catch (ProviderUnavailable $e) {
            Log::warning('Single sign-on provider is not reachable.', ['error' => $e->getMessage()]);

            return $this->failure('unavailable', 503);
        }

        return redirect()->away($url)->withCookie($pending->cookie($request));
    }

    /** GET /auth/oidc/callback finishes single sign-on and starts the normal session. */
    public function callback(Request $request, OidcClient $oidc, UserLinker $linker): BaseResponse
    {
        abort_unless(Settings::enabled(), 404);

        $pending = PendingSignIn::fromRequest($request);
        $forget = PendingSignIn::forget($request);
        $state = $request->query('state');
        // Each state works once, within 10 minutes, and only in the browser that started the sign-in.
        if ($pending === null || ! is_string($state) || ! hash_equals($pending->state, $state)
            || ! Cache::add('oidc.state.'.hash('sha256', $state), true, PendingSignIn::TTL_SECONDS)) {
            return $this->failure('failed', 400)->withCookie($forget);
        }
        self::showIn($pending->language);
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            Log::info('Single sign-on was refused by the provider.', ['error' => $request->query('error')]);

            return $this->failure('failed', 400)->withCookie($forget);
        }

        try {
            [$claims, $idToken, $tokens] = $oidc->exchangeCode($code, $pending->verifier, $pending->nonce);
        } catch (ProviderUnavailable $e) {
            Log::warning('Single sign-on provider is not reachable.', ['error' => $e->getMessage()]);

            return $this->failure('unavailable', 503)->withCookie($forget);
        } catch (InvalidToken $e) {
            Log::warning('Single sign-on failed.', ['error' => $e->getMessage()]);

            return $this->failure('failed', 400)->withCookie($forget);
        }

        $role = UserRole::fromProviderRoles($claims->roles);
        if ($role === null) {
            return $this->failure('no_access', 403)->withCookie($forget);
        }
        try {
            $user = $linker->link($claims, $role);
        } catch (LinkingRefused $e) {
            Log::warning('Single sign-on could not be linked to a user.', ['reason' => $e->reason]);

            return $this->failure($e->reason, 403)->withCookie($forget);
        }
        if (! $user->is_active) {
            return $this->failure('inactive', 403)->withCookie($forget);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_ID_TOKEN, $idToken);
        SignOnSessions::begin($request->session(), $idToken);
        // The person's own tokens for calls to other suite apps and to the suite dashboard's bar (see SessionTokens),
        // only in the server-side session. Kept with every single sign-on, whichever of them is configured.
        SessionTokens::store($request->session(), $user, $tokens);
        // A bar kept before this sign-in may have an older language.
        $request->session()->forget(SuiteBar::SESSION_KEY);
        if ($pending->language !== null) {
            SuiteLanguage::take($request, $user, $pending->language);
        }
        $user->forceFill(['last_login_at' => now()])->save();

        // The session cookie is SameSite=Strict. Browsers may leave it out of a redirect that continues the provider's
        // cross-site navigation, so a page of our own moves on to the target: that is a same-site navigation.
        return response()->view('auth.oidc-continue', ['next' => $pending->next])->withCookie($forget);
    }

    /**
     * The sign-in page for a person who has to sign in to open the requested page. With single sign-on the page also
     * goes along in the address: the session cookie is SameSite=Strict, so after a link in an email or in another app
     * the browser leaves it out of the redirect, and the page kept in the session would be lost.
     */
    public static function signInUrl(Request $request): string
    {
        $path = Settings::enabled() && $request->isMethod('GET') ? self::localPath($request->getRequestUri()) : null;

        return route('login', $path === null || $path === '/' ? [] : ['next' => $path]);
    }

    /** The local path of the page the person tried to open before they were sent to the sign-in page, or null. */
    public static function intendedPath(Request $request): ?string
    {
        $intended = $request->session()->pull('url.intended');
        if (! is_string($intended)) {
            return null;
        }
        $parts = parse_url($intended);

        return self::localPath(($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));
    }

    /** A local path (a single leading slash), or null. */
    public static function localPath(mixed $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, '/') || str_starts_with($value, '//')
            || str_starts_with($value, '/\\') || strlen($value) > 2000 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        return $value;
    }

    /** The pages of the sign-in itself, also its errors, are in the language chosen in the suite. */
    private static function showIn(?string $language): void
    {
        if ($language !== null) {
            app()->setLocale($language);
        }
    }

    private function failure(string $reason, int $status): Response
    {
        return response()->view('auth.oidc-error', ['message' => __('sso.'.$reason)], $status);
    }
}
