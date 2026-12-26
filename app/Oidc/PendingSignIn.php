<?php

namespace App\Oidc;

use App\Suite\SuiteLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as CookieFactory;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * A sign-in that waits for the provider's callback: state, nonce, PKCE verifier, the page to return to and the language
 * chosen in the suite, if the address had one.
 *
 * The session cookie is SameSite=Strict, so the browser does not send it with the callback, which is a cross-site
 * navigation from the provider. The pending sign-in is therefore kept in a cookie of its own: short-lived (10
 * minutes), HttpOnly, SameSite=Lax and encrypted like every cookie of the application.
 */
final readonly class PendingSignIn
{
    public const TTL_SECONDS = 600;

    public function __construct(
        public string $state,
        public string $nonce,
        public string $verifier,
        public string $next,
        public int $createdAt,
        public ?string $language = null,
    ) {}

    public static function begin(string $next, ?string $language = null): self
    {
        return new self(self::randomToken(), self::randomToken(), self::randomToken().self::randomToken(), $next, now()->getTimestamp(), $language);
    }

    /** The pending sign-in of the request, if its cookie is present, well-formed and not older than 10 minutes. */
    public static function fromRequest(Request $request): ?self
    {
        $data = json_decode((string) $request->cookie(self::cookieName($request)), true);
        if (! is_array($data)) {
            return null;
        }
        foreach (['state', 'nonce', 'verifier', 'next'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                return null;
            }
        }
        if (! is_int($data['created_at'] ?? null) || $data['created_at'] < now()->getTimestamp() - self::TTL_SECONDS) {
            return null;
        }

        return new self($data['state'], $data['nonce'], $data['verifier'], $data['next'], $data['created_at'], SuiteLanguage::checked($data['language'] ?? null));
    }

    public function cookie(Request $request): Cookie
    {
        $value = (string) json_encode(['state' => $this->state, 'nonce' => $this->nonce, 'verifier' => $this->verifier, 'next' => $this->next, 'created_at' => $this->createdAt, 'language' => $this->language]);

        return CookieFactory::make(self::cookieName($request), $value, self::TTL_SECONDS / 60, '/', null, self::secure($request), true, false, 'lax');
    }

    public static function forget(Request $request): Cookie
    {
        return CookieFactory::make(self::cookieName($request), '', -2628000, '/', null, self::secure($request), true, false, 'lax');
    }

    public static function cookieName(Request $request): string
    {
        return self::secure($request) ? '__Host-oidc_pending' : 'oidc_pending';
    }

    /** A URL-safe random string with 32 bytes of entropy. */
    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function secure(Request $request): bool
    {
        return (bool) config('session.secure') || $request->isSecure();
    }
}
