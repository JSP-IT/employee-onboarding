<?php

namespace App\Suite;

use App\Models\User;
use App\Oidc\SessionTokens;
use App\Oidc\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The person's language, the same in every app of JSP-IT Business Suite (integration contract 1, "Language"). The
 * dashboard keeps the choice. This application learns it from `lang` in the address of the single sign-on and from the
 * suite bar, and tells the dashboard when the person changes the language here.
 */
final class SuiteLanguage
{
    public const PATH = '/api/suite-bar/language';

    public function __construct(private readonly SessionTokens $tokens) {}

    /** A language of this application, or null for anything else. */
    public static function checked(mixed $value): ?string
    {
        return is_string($value) && in_array($value, config('app.supported_locales'), true) ? $value : null;
    }

    /** Takes a language into use for the person, for the pages after this one, emails and later sessions. */
    public static function take(Request $request, User $user, string $language): void
    {
        $request->session()->put('locale', $language);
        if ($user->locale !== $language) {
            $user->update(['locale' => $language]);
        }
    }

    /**
     * Whether the page may load itself again in the language of the suite bar. Not when it is the answer to a form or
     * shows something only once: a notice, errors or what the person had typed.
     */
    public static function pageMayReload(Request $request): bool
    {
        return $request->isMethod('GET') && $request->session()->get('_flash.old', []) === [];
    }

    /**
     * Tells the dashboard the language that the person chose here, with their own access token, and forgets the kept
     * suite bar, whose older language would turn it back. Waits 3 seconds at most. A failure is only logged: the
     * language has changed here anyway. Sends nothing without the suite, single sign-on or a token.
     */
    public function tell(Request $request, string $language): void
    {
        $request->session()->forget(SuiteBar::SESSION_KEY);
        if (! Settings::suiteBarEnabled() || $request->user() === null) {
            return;
        }
        $token = $this->tokens->accessToken($request);
        if ($token === null) {
            return;
        }
        try {
            $response = Http::withToken($token)->acceptJson()
                ->timeout(SuiteBar::TIMEOUT)->connectTimeout(SuiteBar::TIMEOUT)->withoutRedirecting()
                ->put(Settings::suiteInternalUrl().self::PATH, ['language' => $language]);
        } catch (Throwable $e) {
            Log::info('The suite dashboard is not reachable for the language.', ['error' => $e::class]);

            return;
        }
        if (! $response->successful()) {
            Log::info('The suite dashboard did not take the language.', ['status' => $response->status()]);
        }
    }
}
