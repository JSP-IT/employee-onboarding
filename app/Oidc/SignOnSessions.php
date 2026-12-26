<?php

namespace App\Oidc;

use App\Http\Controllers\Auth\OidcController;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The application's sessions that came from single sign-on. Each has a row with the provider's session (`sid`) and the
 * person (`subject`), and the session is valid only as long as its row is there. The provider's sign-out notice
 * (OpenID Connect Back-Channel Logout) removes the rows. The session itself cannot be searched, as it is encrypted; this
 * way it ends with every session driver, and a request that is still running cannot bring it back.
 *
 * A session of a password sign-in has no row and is never ended here.
 */
final class SignOnSessions
{
    public const TABLE = 'sign_on_sessions';

    /** Session key of the row's id. */
    public const SESSION_KEY = 'oidc_session';

    /** The time of the last request is written at most this often, in seconds. */
    private const TOUCH_SECONDS = 300;

    /** Makes the session one of single sign-on. The ID token has been verified. */
    public static function begin(Session $session, string $idToken): void
    {
        self::forget($session);
        // Rows of sessions that have expired.
        DB::table(self::TABLE)->where('last_activity', '<', now()->getTimestamp() - 60 * (int) config('session.lifetime') - 2 * self::TOUCH_SECONDS)->delete();

        $claims = self::claims($idToken);
        $id = Str::random(40);
        DB::table(self::TABLE)->insert([
            'id' => $id,
            'sid' => self::text($claims['sid'] ?? null),
            'subject' => self::text($claims['sub'] ?? null) ?? '',
            'last_activity' => now()->getTimestamp(),
        ]);
        $session->put(self::SESSION_KEY, $id);
    }

    /** Whether the provider has ended this session. */
    public static function ended(Session $session): bool
    {
        $id = $session->get(self::SESSION_KEY);
        if (! is_string($id)) {
            // A session from before the update has no row yet, but it has its ID token.
            $idToken = $session->get(OidcController::SESSION_ID_TOKEN);
            if (is_string($idToken)) {
                self::begin($session, $idToken);
            }

            return false;
        }

        $row = DB::table(self::TABLE)->where('id', $id);
        $lastActivity = $row->value('last_activity');
        if ($lastActivity === null) {
            return true;
        }
        if ((int) $lastActivity < now()->getTimestamp() - self::TOUCH_SECONDS) {
            $row->update(['last_activity' => now()->getTimestamp()]);
        }

        return false;
    }

    /** The person signs out here. */
    public static function forget(Session $session): void
    {
        $id = $session->pull(self::SESSION_KEY);
        if (is_string($id)) {
            DB::table(self::TABLE)->where('id', $id)->delete();
        }
    }

    /** Ends the sessions of the provider's session, or without one all the sessions of the person. */
    public static function end(?string $sid, ?string $subject): void
    {
        DB::table(self::TABLE)->where($sid !== null ? ['sid' => $sid] : ['subject' => $subject])->delete();
    }

    /** @return array<mixed> */
    private static function claims(string $idToken): array
    {
        try {
            $claims = json_decode(JWT::urlsafeB64Decode(explode('.', $idToken)[1] ?? ''), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($claims) ? $claims : [];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
