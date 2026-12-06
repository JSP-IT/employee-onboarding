<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Oidc\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * First-run setup: creates the first administrator. Available only while there are no users, and not at all without
 * password sign-in (AUTH_LOCAL_LOGIN=false): then the first person with the admin role administers the application.
 */
class SetupController extends Controller
{
    public function show(): View|RedirectResponse
    {
        abort_unless(Settings::localLogin(), 404);
        if (User::query()->exists()) {
            return redirect()->route('login');
        }

        return view('auth.setup');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Settings::localLogin(), 404);
        $data = $request->validate([
            'organization_name' => ['nullable', 'string', 'max:200'],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        // The lock makes sure that two simultaneous requests cannot both create an administrator.
        $user = Cache::lock('first-run-setup', 10)->block(5, function () use ($data) {
            if (User::query()->exists()) {
                return null;
            }

            $user = User::query()->create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
                'role' => UserRole::Admin,
                'locale' => app()->getLocale(),
            ]);
            Setting::current()->update(['organization_name' => $data['organization_name'] ?? null]);

            return $user;
        });

        if ($user === null) {
            return redirect()->route('login');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('status', __('auth.setup_done'));
    }
}
