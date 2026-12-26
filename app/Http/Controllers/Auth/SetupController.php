<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Oidc\Settings;
use App\Support\IsolatedMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * First-run setup: creates the first administrator. Available only while there are no users, and not at all without
 * password sign-in (AUTH_LOCAL_LOGIN=false): then the first person with the admin role administers the application.
 *
 * In isolated mode it opens again when no administrator can sign in with a password, because everyone has used single
 * sign-on. There is data then, so it also needs a code that only the server's log has.
 */
class SetupController extends Controller
{
    /** There are no users: the first visitor becomes the administrator. */
    public const FIRST = 'first';

    /** There are users, but no administrator with a password: the code from the log is needed. */
    public const CODE = 'code';

    /** Minutes that a code works. */
    public const CODE_MINUTES = 60;

    private const CODE_CACHE = 'setup-code';

    /** How the setup is open now, or null when it is closed. */
    public static function state(): ?string
    {
        if (! Settings::localLogin()) {
            return null;
        }
        if (User::query()->doesntExist()) {
            return self::FIRST;
        }
        $closed = ! IsolatedMode::on() || User::query()->where('role', UserRole::Admin->value)->where('is_active', true)
            ->where('demo', false)->whereNotNull('password')->where('password', '<>', '')->exists();

        return $closed ? null : self::CODE;
    }

    public function show(): View|RedirectResponse
    {
        abort_unless(Settings::localLogin(), 404);
        $state = self::state();
        if ($state === null) {
            return redirect()->route('login');
        }
        if ($state === self::CODE) {
            self::writeCode();
        }

        return view('auth.setup', ['needsCode' => $state === self::CODE]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Settings::localLogin(), 404);
        $data = $request->validate([
            'organization_name' => ['nullable', 'string', 'max:200'],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'code' => ['nullable', 'string', 'max:100'],
        ]);

        // The lock makes sure that two simultaneous requests cannot both create an administrator.
        $user = Cache::lock('first-run-setup', 10)->block(5, function () use ($data) {
            $state = self::state();
            if ($state === null) {
                return null;
            }
            if ($state === self::CODE) {
                return self::replaceAdministrator($data);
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

    /**
     * An administrator with a password for an installation that already has data. A person who has used single sign-on
     * gets the password for their own user; otherwise a new user is made.
     *
     * @param  array<string, mixed>  $data
     */
    private static function replaceAdministrator(array $data): User
    {
        $expected = Cache::get(self::CODE_CACHE);
        if (! is_string($expected) || ! hash_equals($expected, hash('sha256', trim((string) ($data['code'] ?? ''))))) {
            throw ValidationException::withMessages(['code' => __('auth.setup.wrong_code')]);
        }
        $user = User::query()->firstOrNew(['email' => Str::lower($data['email'])]);
        // An example person never signs in.
        if ($user->demo) {
            throw ValidationException::withMessages(['email' => __('auth.setup.other_email')]);
        }
        $user->forceFill([
            'name' => $data['name'], 'password' => $data['password'], 'role' => UserRole::Admin, 'is_active' => true,
            'failed_logins' => 0, 'locked_until' => null, 'locale' => $user->locale ?? app()->getLocale(),
        ])->save();
        Cache::forget(self::CODE_CACHE);
        Log::warning('An administrator got a password with the setup code.', ['user' => $user->id]);

        return $user;
    }

    /** Writes a new code to the log, at most one an hour. Only its hash is kept. */
    private static function writeCode(): void
    {
        $code = Str::random(20);
        if (Cache::add(self::CODE_CACHE, hash('sha256', $code), now()->addMinutes(self::CODE_MINUTES))) {
            Log::warning('No administrator can sign in with a password. The setup page makes one with this code, which works for '.self::CODE_MINUTES.' minutes.', ['code' => $code]);
        }
    }
}
