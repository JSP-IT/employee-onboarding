<?php

namespace App\Oidc;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The person's own access token for calls to other apps of JSP-IT Business Suite, such as booking a desk from Office
 * Booking, and for the suite bar's calls to the suite dashboard. Single sign-on keeps the tokens in the server-side
 * session, which is stored encrypted in the database; they never go to the browser or into logs, and signing out
 * discards them with the session.
 *
 * An access token that expires within 30 seconds is refreshed with the refresh token. Requests of the same session
 * refresh one at a time (a cache lock on the refresh token), and a request that waited takes the tokens the other one
 * got. Without tokens (password sign-in, a session from before this version) or when the refresh fails, the person
 * signs in again.
 */
final class SessionTokens
{
    public const SESSION_KEY = 'oidc_tokens';

    /** Seconds before its expiry that an access token is refreshed. */
    public const LEEWAY = 30;

    public function __construct(private readonly OidcClient $oidc) {}

    /** Keeps the tokens of a single sign-on for the person; null forgets earlier ones. */
    public static function store(Session $session, User $user, ?TokenSet $tokens): void
    {
        if ($tokens === null) {
            $session->forget(self::SESSION_KEY);

            return;
        }
        $session->put(self::SESSION_KEY, ['user' => $user->id, ...$tokens->toArray()]);
    }

    /** Whether the session has tokens of the signed-in person, so that calls to other apps can be tried. */
    public static function has(Request $request): bool
    {
        return self::read($request) !== null;
    }

    /** A valid access token of the signed-in person, refreshed if needed, or null when they must sign in again. */
    public function accessToken(Request $request): ?string
    {
        $tokens = self::read($request);
        if ($tokens === null) {
            return null;
        }
        if (! self::expiring($tokens)) {
            return $tokens->access;
        }
        if ($tokens->refresh === null) {
            return null;
        }

        $key = 'oidc.refresh.'.hash('sha256', $tokens->refresh);
        try {
            $fresh = Cache::lock($key.'.lock', 15)->block(10, fn () => $this->refreshed($key) ?? $this->refreshNow($tokens->refresh, $key));
        } catch (LockTimeoutException) {
            return null;
        }
        $user = $request->user();
        if (! $fresh instanceof TokenSet || ! $user instanceof User) {
            return null;
        }
        self::store($request->session(), $user, $fresh);

        return $fresh->access;
    }

    private static function read(Request $request): ?TokenSet
    {
        $value = $request->session()->get(self::SESSION_KEY);
        $user = $request->user();
        if (! is_array($value) || ! $user instanceof User || ($value['user'] ?? null) !== $user->id) {
            return null;
        }

        return TokenSet::fromArray($value);
    }

    private static function expiring(TokenSet $tokens): bool
    {
        return $tokens->expires - self::LEEWAY <= now()->getTimestamp();
    }

    /** The tokens that another request of the session got for the same refresh token a moment ago, if any. */
    private function refreshed(string $key): ?TokenSet
    {
        $cached = Cache::get($key);
        if (! is_string($cached)) {
            return null;
        }
        try {
            $tokens = TokenSet::fromArray(json_decode(Crypt::decryptString($cached), true));
        } catch (Throwable) {
            return null;
        }

        return $tokens !== null && ! self::expiring($tokens) ? $tokens : null;
    }

    private function refreshNow(string $refresh, string $key): ?TokenSet
    {
        try {
            $tokens = $this->oidc->refresh($refresh);
        } catch (ProviderUnavailable|InvalidToken $e) {
            // The message names the provider's error code or status, never a token.
            Log::info('The access token could not be refreshed.', ['error' => $e->getMessage()]);

            return null;
        }
        // Encrypted, as the cache may be a database table.
        Cache::put($key, Crypt::encryptString((string) json_encode($tokens->toArray())), 60);

        return $tokens;
    }
}
