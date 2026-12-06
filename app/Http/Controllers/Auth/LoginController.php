<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Oidc\OidcClient;
use App\Oidc\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** Failed sign-ins in a row before the account is locked. */
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    public function show(): View|RedirectResponse
    {
        // Without password sign-in there is no first-run setup: the first person with the admin role administers.
        if (Settings::localLogin() && User::query()->doesntExist()) {
            return redirect()->route('setup');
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
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('locale', $locale);

        // A single sign-on session also ends at the provider, which then returns to the start page.
        if (Settings::enabled() && is_string($idToken) && $idToken !== '') {
            $url = $oidc->logoutUrl($idToken);
            if ($url !== null) {
                return redirect()->away($url);
            }
        }

        return redirect()->route('login')->with('status', __('auth.signed_out'));
    }
}
