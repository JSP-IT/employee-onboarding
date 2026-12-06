<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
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
        if (User::query()->doesntExist()) {
            return redirect()->route('setup');
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $user = User::query()->where('email', Str::lower($credentials['email']))->first();
        if ($user?->locked_until?->isFuture()) {
            return back()->withErrors(['email' => __('auth.failed')])->onlyInput('email');
        }

        // Always check a hash, so that the response time does not reveal whether the account exists.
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
        if (Hash::needsRehash($user->password)) {
            $user->password = $credentials['password'];
        }
        $user->save();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $locale = app()->getLocale();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('locale', $locale);

        return redirect()->route('login')->with('status', __('auth.signed_out'));
    }
}
