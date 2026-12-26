<?php

namespace App\Http\Controllers;

use App\Oidc\Settings;
use App\Onboarding\PersonalData;
use App\Suite\SuiteLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function edit(Request $request): View
    {
        return view('account', ['user' => $request->user()]);
    }

    public function update(Request $request, SuiteLanguage $suite): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'locale' => ['required', Rule::in(config('app.supported_locales'))],
        ]);
        $request->user()->update($data);
        $request->session()->put('locale', $data['locale']);
        if ($request->user()->wasChanged('locale')) {
            $suite->tell($request, $data['locale']);
        }

        return back()->with('status', __('account.saved'));
    }

    public function password(Request $request): RedirectResponse
    {
        // Without password sign-in, and for users created by single sign-on, passwords are managed at the provider.
        abort_unless(Settings::localLogin() && $request->user()->hasPassword(), 404);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', Password::defaults(), 'different:current_password'],
        ]);
        $user = $request->user();
        $user->password = $data['password'];
        $user->save();

        // Ends the user's sessions on other devices; this session continues with the new password hash.
        Auth::logoutOtherDevices($data['password']);
        $request->session()->regenerate();

        return back()->with('status', __('account.password_changed'));
    }

    /** A copy of the user's own data (right of access). */
    public function export(Request $request): JsonResponse
    {
        return response()->json(PersonalData::user($request->user()), 200, [
            'Content-Disposition' => 'attachment; filename="my-data.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
