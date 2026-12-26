<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Suite\SuiteBar;
use App\Suite\SuiteLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The suite bar for the page's script (see App\Suite\SuiteBar), with the application's own session cookie:
 *
 * - GET /suite-bar gives the checked bar, or 204 when there is none (no SUITE_URL or single sign-on, no token, the
 *   dashboard refused, failed, was slow or answered something else, or nobody is signed in). Never a redirect. The
 *   language in it is taken into use for the person; the script loads the page again when it is in another one.
 * - POST /suite-bar/messages/{id}/dismiss (with the CSRF token) sends a dismissal to the dashboard and answers 204,
 *   whatever the dashboard said: the banner goes away for this page at least.
 */
class SuiteBarController extends Controller
{
    public function show(Request $request, SuiteBar $suiteBar): JsonResponse|Response
    {
        $bar = self::signedIn($request) ? $suiteBar->current($request, app()->getLocale()) : null;
        if ($bar === null) {
            return self::none();
        }
        $user = $request->user();
        if (isset($bar['language']) && $user instanceof User) {
            SuiteLanguage::take($request, $user, $bar['language']);
        }

        // The texts are the dashboard's: the script shows them as text, and the JSON escapes HTML characters as well.
        return response()->json($bar, 200, ['Cache-Control' => 'no-store'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function dismiss(Request $request, SuiteBar $suiteBar, string $id): Response
    {
        if (self::signedIn($request) && (int) $id >= 1) {
            $suiteBar->dismiss($request, (int) $id, app()->getLocale());
        }

        return self::none();
    }

    private static function signedIn(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->is_active;
    }

    private static function none(): Response
    {
        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
