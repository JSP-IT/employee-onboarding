<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Oidc\InvalidToken;
use App\Oidc\OidcClient;
use App\Oidc\ProviderUnavailable;
use App\Oidc\Settings;
use App\Oidc\SignOnSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /auth/oidc/backchannel-logout: the provider tells that a person has signed out somewhere else (OpenID Connect
 * Back-Channel Logout 1.0, JSP-IT Business Suite integration contract 1). The provider's server calls this, without
 * cookies; the signature of the token is the authorization.
 */
class BackchannelLogoutController extends Controller
{
    /** The longest accepted token. The web server reads at most as much (docker/apache.conf). */
    private const MAX_BYTES = 65536;

    public function __invoke(Request $request, OidcClient $oidc): Response
    {
        if (! Settings::enabled()) {
            return $this->error(404, 'not_found');
        }
        $token = $request->post('logout_token');
        if (! is_string($token) || $token === '' || strlen($token) > self::MAX_BYTES) {
            return $this->error(400, 'invalid_request');
        }

        try {
            [$sid, $subject] = $oidc->verifyLogoutToken($token);
        } catch (ProviderUnavailable $e) {
            Log::warning('Single sign-on provider is not reachable.', ['error' => $e->getMessage()]);

            return $this->error(503, 'unavailable');
        } catch (InvalidToken $e) {
            // The message tells the reason, never the token.
            Log::info('A sign-out notice was refused.', ['error' => $e->getMessage()]);

            return $this->error(400, 'invalid_request');
        }
        SignOnSessions::end($sid, $subject);

        return response('')->header('Cache-Control', 'no-store');
    }

    private function error(int $status, string $error): Response
    {
        return response()->json(['error' => $error], $status)->header('Cache-Control', 'no-store');
    }
}
