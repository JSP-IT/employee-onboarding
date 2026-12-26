<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Oidc\OidcClient;
use App\Oidc\Settings;
use App\Oidc\SignOnSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie as CookieFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Cookie;

class LoginController extends Controller
{
    /** Failed sign-ins in a row before the account is locked. */
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    /** Set for a minute when the sign-in page goes to single sign-on by itself: then it stays, so it cannot loop. */
    public const AUTO_COOKIE = 'employee_onboarding_sso_auto';

    /** Set when signing out at the provider, which returns to the start page: the sign-in page then says so. */
    public const SIGNED_OUT_COOKIE = 'employee_onboarding_signed_out';

    public function show(Request $request): View|RedirectResponse|Response
    {
        // Without password sign-in there is no first-run setup: the first person with the admin role administers.
        if (SetupController::state() === SetupController::FIRST) {
            return redirect()->route('setup');
        }

        // The page the person was opening, when it came in the address (see OidcController::signInUrl()). Kept in the
        // session from here on, like the page of a person whose session cookie came along.
        if (($next = OidcController::localPath($request->query('next'))) !== null) {
            $request->session()->put('url.intended', url($next));
        }

        if ($request->cookie(self::SIGNED_OUT_COOKIE) !== null) {
            $request->session()->now('status', __('auth.signed_out'));

            return response()->view('auth.login')->withCookie(self::cookie($request, self::SIGNED_OUT_COOKIE, '', -1));
        }

        // With single sign-on only, the button would be the only thing to do here: go straight to the provider, unless
        // the page has a message to show or this browser was sent there a moment ago.
        $session = $request->session();
        if (! Settings::localLogin() && $request->cookie(self::AUTO_COOKIE) === null
            && ! $session->has('status') && ! $session->has('error') && ! $session->has('errors')) {
            return redirect()->route('oidc.login', ['next' => OidcController::intendedPath($request) ?? '/'])
                ->withCookie(self::cookie($request, self::AUTO_COOKIE, '1', 1));
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Settings::localLogin(), 404);
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $user = User::query()->where('email', Str::lower($credentials['email']))->first();
        if ($user?->locked_until?->isFuture()) {
            return back()->withErrors(['email' => __('auth.failed')])->onlyInput('email');
        }

        // Always check a hash, so that the response time does not reveal whether the account exists. Users created by
        // single sign-on have no password, so no password is valid for them.
        $valid = Hash::check($credentials['password'], $user->password ?? Hash::make(Str::random(32)));
        if ($user === null || ! $valid || ! $user->is_active) {
            if ($user !== null && ! $valid) {
                $failures = $user->failed_logins + 1;
                $user->forceFill($failures >= self::MAX_FAILURES
                    ? ['failed_logins' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)]
                    : ['failed_logins' => $failures])->save();
            }

            return back()->withErrors(['email' => __('auth.failed')])->onlyInput('email');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now()]);
        if (Hash::needsRehash((string) $user->password)) {
            $user->password = $credentials['password'];
        }
        $user->save();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request, OidcClient $oidc): RedirectResponse
    {
        $locale = app()->getLocale();
        $idToken = $request->session()->get(OidcController::SESSION_ID_TOKEN);
        SignOnSessions::forget($request->session());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('locale', $locale);

        // A single sign-on session also ends at the provider, which then returns to the start page.
        if (Settings::enabled() && is_string($idToken) && $idToken !== '') {
            $url = $oidc->logoutUrl($idToken);
            if ($url !== null) {
                $redirect = redirect()->away($url);

                // The provider returns with a cross-site navigation, so the SameSite=Strict session cannot carry the
                // notice. With single sign-on only, a short-lived cookie of its own does, and keeps the sign-in page
                // from going straight back to the provider.
                return Settings::localLogin() ? $redirect : $redirect->withCookie(self::cookie($request, self::SIGNED_OUT_COOKIE, '1', 5));
            }
        }

        return redirect()->route('login')->with('status', __('auth.signed_out'));
    }

    /** An HttpOnly, SameSite=Lax cookie for the whole application, Secure like the session cookie. */
    private static function cookie(Request $request, string $name, string $value, int $minutes): Cookie
    {
        return CookieFactory::make($name, $value, $minutes, '/', null, (bool) config('session.secure') || $request->isSecure(), true, false, 'lax');
    }
}
